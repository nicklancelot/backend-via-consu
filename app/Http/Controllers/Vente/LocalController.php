<?php

namespace App\Http\Controllers\Vente;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreLocalRequest;
use App\Http\Requests\UpdateLocalRequest;
use App\Models\Vente\Local;
use App\Models\Vente\Client;
use App\Models\Vente\Reception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use App\Services\StockService;
use App\Models\SoldeUser;

class LocalController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        $user = Auth::user();
        if (!$user || !in_array($user->role, ['admin', 'vendeur'])) {
            return response()->json(['message' => 'Accès non autorisé'], 403);
        }

        if ($user->role === 'admin') {
            $locals = Local::with('client')->get();
        } else {
            $locals = Local::with('client')->where('utilisateur_id', $user->id)->get();
        }

        return response()->json($locals);
    }

    /**
     * Clôturer un local et appliquer/retirer le rendement au solde utilisateur.
     * Endpoint attendu : POST /locals/{local}/cloturer
     */
    public function cloturer(Request $request, Local $local)
    {
        try {
            $user = Auth::user();
            if (!$user || !in_array($user->role, ['admin', 'vendeur'])) {
                return response()->json(['message' => 'Accès non autorisé'], 403);
            }

            if ($user->role === 'vendeur' && $local->utilisateur_id != $user->id) {
                return response()->json(['message' => 'Accès non autorisé'], 403);
            }

            // Determine requested state: default to true (close and apply rendement)
            $apply = $request->boolean('cloturer', true);

            DB::beginTransaction();

            try {
                $table = $local->getTable();

                if (Schema::hasColumn($table, 'cloturer')) {
                    // Use 'cloturer' boolean column
                    if ($apply) {
                        if (!($local->cloturer ?? false)) {
                            $local->cloturer = true;
                            $local->save();
                            // Appliquer rendement
                            $this->updateUserSoldeForLocal($local);
                        }
                    } else {
                        if ($local->cloturer ?? false) {
                            $local->cloturer = false;
                            $local->save();
                            // Retirer rendement
                            $this->restoreUserSoldeForDeletion($local);
                        }
                    }

                    DB::commit();
                    return response()->json(['success' => true, 'data' => $local->fresh()->load('client')]);
                } elseif (Schema::hasColumn($table, 'rendement_applique')) {
                    // Use legacy 'rendement_applique' boolean column
                    if ($apply) {
                        if (!($local->rendement_applique ?? false)) {
                            $local->rendement_applique = true;
                            $local->save();
                            $this->updateUserSoldeForLocal($local);
                        }
                    } else {
                        if ($local->rendement_applique ?? false) {
                            $local->rendement_applique = false;
                            $local->save();
                            $this->restoreUserSoldeForDeletion($local);
                        }
                    }

                    DB::commit();
                    return response()->json(['success' => true, 'data' => $local->fresh()->load('client')]);
                } else {
                    Log::warning('Colonne rendement_applique / cloturer absente sur table locals; impossible de contrôler application rendement.', ['local_id' => $local->id]);
                    DB::rollBack();
                    return response()->json(['success' => false, 'message' => 'Colonne de clôture absente en base; impossible d appliquer/retirer le rendement.'], 500);
                }
            } catch (\Exception $e) {
                DB::rollBack();
                throw $e;
            }
        } catch (\Throwable $e) {
            Log::error('Erreur lors de la clôture du local: ' . $e->getMessage(), [
                'exception' => $e,
                'user_id' => Auth::id(),
                'local_id' => $local->id ?? null,
            ]);

            $payload = ['success' => false, 'message' => 'Erreur serveur lors de la clôture du local'];
            if (config('app.debug')) {
                $payload['details'] = $e->getMessage();
            }

            return response()->json($payload, 500);
        }
    }

    /**
     * Ajoute le rendement du local au solde de l'utilisateur (vendeur)
     */
    private function updateUserSoldeForLocal(Local $local): void
    {
        $userId = $local->utilisateur_id;
        if (!$userId) {
            return;
        }

        $soldeUser = SoldeUser::firstOrCreate(
            ['utilisateur_id' => $userId],
            ['solde' => 0]
        );

        $nouveauSolde = $soldeUser->solde;
        $rendement = isset($local->rendement) && is_numeric($local->rendement) ? (float) $local->rendement : 0.0;
        $nouveauSolde += $rendement;

        $soldeUser->solde = $nouveauSolde;
        $soldeUser->save();

        Log::info('Solde mis à jour pour local création', [
            'user_id' => $userId,
            'ajout' => $rendement,
            'nouveau_solde' => $nouveauSolde,
            'local_id' => $local->id,
        ]);
    }

    /**
     * Ajuste le solde du vendeur lors de la mise à jour d'un local
     * en appliquant la différence entre le nouveau et l'ancien rendement.
     */
    private function adjustUserSoldeForUpdate(Local $local, float $ancienRendement): void
    {
        $userId = $local->utilisateur_id;
        if (!$userId) {
            return;
        }

        $soldeUser = SoldeUser::where('utilisateur_id', $userId)->first();
        if (!$soldeUser) {
            $soldeUser = SoldeUser::create([
                'utilisateur_id' => $userId,
                'solde' => 0
            ]);
        }

        $nouveauRendement = isset($local->rendement) && is_numeric($local->rendement) ? (float)$local->rendement : 0.0;
        $delta = $nouveauRendement - $ancienRendement;

        $soldeUser->solde = $soldeUser->solde + $delta;
        $soldeUser->save();

        Log::info('Solde ajusté pour local mise à jour', [
            'user_id' => $userId,
            'ancien_rendement' => $ancienRendement,
            'nouveau_rendement' => $nouveauRendement,
            'delta' => $delta,
            'nouveau_solde' => $soldeUser->solde,
            'local_id' => $local->id,
        ]);
    }

    /**
     * Restaurer (retirer) du solde du vendeur le rendement précédemment ajouté
     * lors de la suppression d'un local.
     */
    private function restoreUserSoldeForDeletion(Local $local): void
    {
        $userId = $local->utilisateur_id;
        if (!$userId) {
            return;
        }

        $soldeUser = SoldeUser::where('utilisateur_id', $userId)->first();
        if (!$soldeUser) {
            // rien à restaurer
            return;
        }

        $rendement = isset($local->rendement) && is_numeric($local->rendement) ? (float)$local->rendement : 0.0;

        $soldeUser->solde = $soldeUser->solde - $rendement;
        $soldeUser->save();

        Log::info('Solde restauré pour suppression local', [
            'user_id' => $userId,
            'retire' => $rendement,
            'nouveau_solde' => $soldeUser->solde,
            'local_id' => $local->id,
        ]);
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create()
    {
        return response()->json(['message' => 'Non implémenté'], 404);
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(StoreLocalRequest $request)
    {
        $user = Auth::user();
        if (!$user || !in_array($user->role, ['admin', 'vendeur'])) {
            return response()->json(['message' => 'Accès non autorisé'], 403);
        }

        $validated = $request->validated();

        if (!empty($validated['client_id'])) {
            $client = Client::find($validated['client_id']);
            if (!$client) {
                return response()->json(['message' => 'Client introuvable'], 422);
            }
            if ($user->role === 'vendeur' && $client->utilisateur_id != $user->id) {
                return response()->json(['message' => 'Vous ne pouvez utiliser que vos propres clients'], 403);
            }
        }

        $paths = [];
        foreach (['testQualite', 'livraisonClient', 'agreageClient', 'recouvrement', 'pieceJustificative'] as $field) {
            if ($request->hasFile($field)) {
                $paths[$this->mapFieldToPath($field)] = $request->file($field)->store('locals', 'public');
            }
        }

        $data = array_merge($validated, $paths);
        $data['utilisateur_id'] = $user->id;

    // Calculer prix_total et rendement si possible
    $prixUnitaire = isset($data['prix_unitaire']) && is_numeric($data['prix_unitaire']) ? (float) $data['prix_unitaire'] : 0.0;
    $poidsBL = isset($data['poids_bon_livraison']) && is_numeric($data['poids_bon_livraison']) ? (float) $data['poids_bon_livraison'] : 0.0;
    $fraisLivraison = isset($data['frais_livraison']) && is_numeric($data['frais_livraison']) ? (float) $data['frais_livraison'] : 0.0;

    $data['prix_total'] = $prixUnitaire * $poidsBL;
    $data['rendement'] = $data['prix_total'] - $fraisLivraison;

        DB::beginTransaction();
        try {
            $local = Local::create($data);

            // numero_contrat must be entered manually by the user. Do not auto-fill it with the id.

            // Après création, décrémenter les réceptions HE correspondantes si applicable
            try {
                $stockService = new StockService();
                $prod = $local->produit_bon_livraison ?? $local->produit ?? null;
                $poids = is_numeric($local->poids_bon_livraison) ? (float) $local->poids_bon_livraison : 0;
                if ($prod && $poids > 0) {
                    $stockService->decrementForProduct($prod, $poids);
                }

                // NOTE: Ne pas appliquer automatiquement le rendement au solde utilisateur ici.
                // L'application du rendement doit être effectuée via l'endpoint `cloturer`.
            } catch (\App\Exceptions\StockInsufficientException $e) {
                DB::rollBack();
                return response()->json(['success' => false, 'message' => 'Stock insuffisant', 'details' => $e->getMessage()], 400);
            } catch (\Throwable $e) {
                // Logger l'erreur mais ne pas empêcher la création
                Log::error('Erreur lors de la soustraction HE pour local: ' . $e->getMessage(), [
                    'local_id' => $local->id,
                    'produit' => $local->produit_bon_livraison ?? $local->produit,
                    'poids' => $local->poids_bon_livraison ?? null,
                ]);
            }

            DB::commit();

            return response()->json($local->load('client'), 201);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Erreur création local: ' . $e->getMessage(), [
                'exception' => $e,
                'user_id' => Auth::id(),
            ]);

            return response()->json(['message' => 'Erreur serveur lors de la création du local'], 500);
        }
    }

    /**
     * Display the specified resource.
     */
    public function show(Local $local)
    {
        $user = Auth::user();
        if (!$user || !in_array($user->role, ['admin', 'vendeur'])) {
            return response()->json(['message' => 'Accès non autorisé'], 403);
        }

        if ($user->role === 'admin' || $local->utilisateur_id == $user->id) {
            return response()->json($local->load('client'));
        }

        return response()->json(['message' => 'Accès non autorisé'], 403);
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(Local $local)
    {
        return response()->json(['message' => 'Non implémenté'], 404);
    }

    /**
     * Télécharger un fichier associé au local (ex: testQualite, livraisonClient, ...)
     */
    public function download(Local $local, $field)
    {
        $user = Auth::user();
        if (!$user || !in_array($user->role, ['admin', 'vendeur'])) {
            return response()->json(['message' => 'Accès non autorisé'], 403);
        }

        if ($user->role !== 'admin' && $local->utilisateur_id != $user->id) {
            return response()->json(['message' => 'Accès non autorisé'], 403);
        }

        $allowed = ['testQualite', 'livraisonClient', 'agreageClient', 'recouvrement', 'pieceJustificative'];
        if (!in_array($field, $allowed)) {
            return response()->json(['message' => 'Champ de fichier invalide'], 404);
        }

        $column = $this->mapFieldToPath($field);
        $path = $local->{$column} ?? null;

        if (empty($path)) {
            return response()->json(['message' => 'Fichier non trouvé pour ce local'], 404);
        }

        if (!Storage::disk('public')->exists($path)) {
            return response()->json(['message' => 'Fichier introuvable sur le disque'], 404);
        }

        return Storage::disk('public')->download($path);
    }

    /**
     * Upload / remplacer un fichier associé à un local.
     * Reçoit multipart/form-data avec le fichier sous la clé $field (ex: 'testQualite').
     */
    public function uploadFile(Request $request, Local $local, $field)
    {
        try {
            $user = Auth::user();
            if (!$user || !in_array($user->role, ['admin', 'vendeur'])) {
                return response()->json(['message' => 'Accès non autorisé'], 403);
            }

            if ($user->role !== 'admin' && $local->utilisateur_id != $user->id) {
                return response()->json(['message' => 'Accès non autorisé'], 403);
            }

            $allowed = ['testQualite', 'livraisonClient', 'agreageClient', 'recouvrement', 'pieceJustificative'];
            if (!in_array($field, $allowed)) {
                return response()->json(['message' => 'Champ de fichier invalide'], 404);
            }

            if (!$request->hasFile($field)) {
                return response()->json(['message' => 'Aucun fichier envoyé pour la clé ' . $field], 422);
            }

            $column = $this->mapFieldToPath($field);

            $file = $request->file($field);
            $newPath = $file->store('locals', 'public');

            // Supprimer ancien si présent
            $oldPath = $local->{$column} ?? null;
            if (!empty($oldPath) && Storage::disk('public')->exists($oldPath)) {
                try {
                    Storage::disk('public')->delete($oldPath);
                } catch (\Throwable $e) {
                    Log::warning('Impossible de supprimer l ancien fichier local', ['old' => $oldPath, 'error' => $e->getMessage()]);
                }
            }

            $local->{$column} = $newPath;
            $local->save();

            $publicUrl = asset('storage/' . $newPath);

            return response()->json(['success' => true, 'data' => ['path' => $newPath, 'url' => $publicUrl]]);
        } catch (\Throwable $e) {
            Log::error('Erreur upload fichier local: ' . $e->getMessage(), ['local_id' => $local->id ?? null, 'field' => $field]);
            $payload = ['success' => false, 'message' => 'Erreur serveur lors de l upload du fichier'];
            if (config('app.debug')) {
                $payload['details'] = $e->getMessage();
            }
            return response()->json($payload, 500);
        }
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(UpdateLocalRequest $request, Local $local)
    {
        $user = Auth::user();
        if (!$user || !in_array($user->role, ['admin', 'vendeur'])) {
            return response()->json(['message' => 'Accès non autorisé'], 403);
        }

        if ($user->role === 'vendeur' && $local->utilisateur_id != $user->id) {
            return response()->json(['message' => 'Accès non autorisé'], 403);
        }

        $validated = $request->validated();

        if (!empty($validated['client_id'])) {
            $client = Client::find($validated['client_id']);
            if (!$client) {
                return response()->json(['message' => 'Client introuvable'], 422);
            }
            if ($user->role === 'vendeur' && $client->utilisateur_id != $user->id) {
                return response()->json(['message' => 'Vous ne pouvez utiliser que vos propres clients'], 403);
            }
        }

        $paths = [];
        foreach (['testQualite', 'livraisonClient', 'agreageClient', 'recouvrement', 'pieceJustificative'] as $field) {
            if ($request->hasFile($field)) {
                $paths[$this->mapFieldToPath($field)] = $request->file($field)->store('locals', 'public');
            }
        }

    // Stocker ancien produit/poids pour ajustement du stock
    $ancienProduit = $local->produit_bon_livraison ?? $local->produit ?? null;
    $ancienPoids = $local->poids_bon_livraison ?? null;

    // Stocker ancien rendement pour ajustement du solde vendeur
    $ancienPrixTotal = $local->prix_total ?? ((isset($local->prix_unitaire) && is_numeric($local->prix_unitaire) && is_numeric($local->poids_bon_livraison)) ? ((float)$local->prix_unitaire * (float)$local->poids_bon_livraison) : 0.0);
    $ancienFrais = $local->frais_livraison ?? 0.0;
    $ancienRendement = $ancienPrixTotal - $ancienFrais;

        DB::beginTransaction();
        try {
            // Calculer et inclure prix_total / rendement
            $prixUnitaire = isset($validated['prix_unitaire']) && is_numeric($validated['prix_unitaire']) ? (float) $validated['prix_unitaire'] : ($local->prix_unitaire ?? 0.0);
            $poidsBL = isset($validated['poids_bon_livraison']) && is_numeric($validated['poids_bon_livraison']) ? (float) $validated['poids_bon_livraison'] : (is_numeric($local->poids_bon_livraison) ? (float)$local->poids_bon_livraison : 0.0);
            $fraisLivraison = isset($validated['frais_livraison']) && is_numeric($validated['frais_livraison']) ? (float) $validated['frais_livraison'] : ($local->frais_livraison ?? 0.0);

            $validated['prix_total'] = $prixUnitaire * $poidsBL;
            $validated['rendement'] = $validated['prix_total'] - $fraisLivraison;

            $local->update(array_merge($validated, $paths));

            // Ajuster le stock HE si besoin
                try {
                    $stockService = new StockService();
                    $nouveauProduit = $local->produit_bon_livraison ?? $local->produit ?? null;
                    $nouveauPoids = is_numeric($local->poids_bon_livraison) ? (float) $local->poids_bon_livraison : 0;

                    if ($ancienProduit === $nouveauProduit) {
                        $diff = $nouveauPoids - (float) $ancienPoids;
                        if ($diff > 0) {
                            $stockService->decrementForProduct($nouveauProduit, $diff);
                        } elseif ($diff < 0) {
                            $stockService->restoreForProduct($nouveauProduit, abs($diff));
                        }
                    } else {
                        if (!empty($ancienProduit) && is_numeric($ancienPoids) && $ancienPoids > 0) {
                            $stockService->restoreForProduct($ancienProduit, (float) $ancienPoids);
                        }
                        if (!empty($nouveauProduit) && $nouveauPoids > 0) {
                            $stockService->decrementForProduct($nouveauProduit, $nouveauPoids);
                        }
                    }
                } catch (\App\Exceptions\StockInsufficientException $e) {
                    DB::rollBack();
                    return response()->json(['success' => false, 'message' => 'Stock insuffisant', 'details' => $e->getMessage()], 400);
                } catch (\Throwable $e) {
                    Log::error('Erreur ajustement stock pour local mise à jour: ' . $e->getMessage(), [
                        'local_id' => $local->id,
                    ]);
                }

                // Ajuster le solde vendeur en fonction du changement de rendement seulement
                // si le rendement a été précédemment appliqué (via endpoint `cloturer`).
                try {
                    $applique = false;
                    $table = $local->getTable();
                    if (Schema::hasColumn($table, 'cloturer')) {
                        $applique = (bool) ($local->cloturer ?? false);
                    } elseif (Schema::hasColumn($table, 'rendement_applique')) {
                        $applique = (bool) ($local->rendement_applique ?? false);
                    }

                    if ($applique) {
                        $this->adjustUserSoldeForUpdate($local, $ancienRendement);
                    } else {
                        Log::info('Rendement non appliqué, saut ajustement solde pour local mise à jour', ['local_id' => $local->id]);
                    }
                } catch (\Throwable $e) {
                    DB::rollBack();
                    Log::error('Erreur ajustement solde vendeur pour local mise à jour: ' . $e->getMessage(), ['local_id' => $local->id]);
                    return response()->json(['success' => false, 'message' => 'Erreur interne lors de l\'ajustement du solde vendeur'], 500);
                }

            DB::commit();

            return response()->json($local->load('client'));
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Erreur mise à jour local: ' . $e->getMessage(), [
                'exception' => $e,
                'user_id' => Auth::id(),
                'local_id' => $local->id,
            ]);

            return response()->json(['message' => 'Erreur serveur lors de la mise à jour du local'], 500);
        }
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(Local $local)
    {
        $user = Auth::user();
        if (!$user || !in_array($user->role, ['admin', 'vendeur'])) {
            return response()->json(['message' => 'Accès non autorisé'], 403);
        }

        if ($user->role === 'vendeur' && $local->utilisateur_id != $user->id) {
            return response()->json(['message' => 'Accès non autorisé'], 403);
        }

        DB::beginTransaction();
        try {
            // Restaurer le stock HE associé au local supprimé
            try {
                $stockService = new StockService();
                $prod = $local->produit_bon_livraison ?? $local->produit ?? null;
                $poids = is_numeric($local->poids_bon_livraison) ? (float) $local->poids_bon_livraison : 0;
                if ($prod && $poids > 0) {
                    $stockService->restoreForProduct($prod, $poids);
                }
            } catch (\Throwable $e) {
                Log::error('Erreur restauration stock lors de suppression local: ' . $e->getMessage(), ['local_id' => $local->id]);
            }

            // Restaurer/retirer le solde vendeur lié à ce local seulement si le rendement a
            // été appliqué précédemment via l'endpoint `cloturer`.
            try {
                $applique = false;
                $table = $local->getTable();
                if (Schema::hasColumn($table, 'cloturer')) {
                    $applique = (bool) ($local->cloturer ?? false);
                } elseif (Schema::hasColumn($table, 'rendement_applique')) {
                    $applique = (bool) ($local->rendement_applique ?? false);
                }

                if ($applique) {
                    $this->restoreUserSoldeForDeletion($local);
                } else {
                    Log::info('Rendement non appliqué, saut restauration solde pour suppression local', ['local_id' => $local->id]);
                }
            } catch (\Throwable $e) {
                DB::rollBack();
                Log::error('Erreur restauration solde lors de suppression local: ' . $e->getMessage(), ['local_id' => $local->id]);
                return response()->json(['message' => 'Erreur interne lors de la restauration du solde vendeur'], 500);
            }

            $local->delete();

            DB::commit();

            return response()->noContent();
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Erreur suppression local: ' . $e->getMessage(), ['local_id' => $local->id]);
            return response()->json(['message' => 'Erreur serveur lors de la suppression du local'], 500);
        }
    }

    private function mapFieldToPath(string $field): string
    {
        return match ($field) {
            'testQualite' => 'test_qualite_path',
            'livraisonClient' => 'livraison_client_path',
            'agreageClient' => 'agreage_client_path',
            'recouvrement' => 'recouvrement_path',
            'pieceJustificative' => 'piece_justificative_path',
            default => $field . '_path',
        };
    }

    /**
     * Soustrait la quantité HE reçue lors de la création d'un Local.
     *
     * Fonction similaire à subtractHeFromReception dans ExportationController mais
     * adaptée aux champs `produit_bon_livraison` et `poids_bon_livraison` du modèle Local.
     */
    private function subtractHeFromReceptionForLocal(Local $local)
    {
        $produit = $local->produit_bon_livraison ?? $local->produit ?? null;
        $poids = $local->poids_bon_livraison ?? null;

        if (empty($produit) || empty($poids) || !is_numeric($poids)) {
            return;
        }

        // Ne traiter que les produits HE
        if (stripos($produit, 'HE') === false) {
            return;
        }

        $remaining = (float) $poids;

        Log::debug('subtractHeFromReceptionForLocal start', ['local_id' => $local->id, 'produit' => $produit, 'poids' => $poids]);

        $searchPattern = '%'.strtolower(str_replace(['_', '-'], ' ', trim($produit))).'%';
        Log::debug('receptions search pattern for local', ['pattern' => $searchPattern]);

        $receptions = Reception::whereRaw('LOWER(REPLACE(REPLACE(type_produit, "_", " "), "-", " ")) LIKE ?', [$searchPattern])
            ->where('quantite_recue', '>', 0)
            ->orderBy('id')
            ->get();

        Log::debug('receptions found for product (local)', ['count' => $receptions->count()]);

        foreach ($receptions as $reception) {
            if ($remaining <= 0) {
                break;
            }

            $available = (float) $reception->quantite_recue;
            if ($available <= 0) {
                continue;
            }

            if ($available >= $remaining) {
                $reception->quantite_recue = $available - $remaining;
                $reception->save();

                Log::debug('reception partially consumed (local)', ['reception_id' => $reception->id, 'before' => $available, 'after' => $reception->quantite_recue, 'debited' => $remaining]);

                $remaining = 0;
            } else {
                $reception->quantite_recue = 0;
                $reception->save();

                Log::debug('reception fully consumed (local)', ['reception_id' => $reception->id, 'before' => $available, 'debited' => $available]);

                $remaining -= $available;
            }
        }

        if ($remaining > 0) {
            Log::warning('Local HE: quantité demandée supérieure au stock HE disponible', [
                'local_id' => $local->id,
                'produit' => $produit,
                'poids_demande' => $poids,
                'reste_non_debite' => $remaining,
            ]);
        } else {
            Log::info('Quantité HE soustraite des réceptions pour local', [
                'local_id' => $local->id,
                'produit' => $produit,
                'poids' => $poids,
            ]);
        }
    }
}
