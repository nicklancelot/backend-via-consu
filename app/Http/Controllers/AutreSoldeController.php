<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Http\Requests\StoreAutreSoldeRequest;
use App\Models\AutreSolde;
use App\Models\SoldeUser;
use App\Models\Utilisateur;
use Illuminate\Support\Facades\DB;

class AutreSoldeController extends Controller
{
    /**
     * Effectue un retrait sur le solde d'un utilisateur.
     */
    public function store(StoreAutreSoldeRequest $request)
    {
        $authUser = $request->user();

        // Autoriser seulement admin, vendeur, collecteur
        $allowedRoles = ['admin', 'vendeur', 'collecteur'];
        if (!in_array($authUser->role, $allowedRoles)) {
            return response()->json(['message' => 'Action non autorisée.'], 403);
        }

        $utilisateur = Utilisateur::find($request->input('utilisateur_id'));
        if (!$utilisateur) {
            return response()->json(['message' => "Utilisateur introuvable."], 404);
        }

        // Ce retrait ne s'applique qu'aux utilisateurs de type 'collecteur' ou 'vendeur'
        $allowedTargetRoles = ['collecteur', 'vendeur'];
        if (!in_array($utilisateur->role, $allowedTargetRoles)) {
            return response()->json(['message' => "Le retrait ne peut être effectué que pour les collecteurs ou vendeurs."], 422);
        }

        $solde = SoldeUser::where('utilisateur_id', $utilisateur->id)->first();
        if (!$solde) {
            return response()->json(['message' => "Solde de l'utilisateur introuvable."], 422);
        }

        $montant = (float) $request->input('montant');

        DB::beginTransaction();
        try {
            // Débiter le solde (la méthode debiter lance une exception si solde insuffisant)
            $solde->debiter($montant);

            $autre = AutreSolde::create([
                'utilisateur_id' => $utilisateur->id,
                'montant' => $montant,
                'type_transaction' => $request->input('type_transaction'),
                'reference' => $request->input('reference'),
                'raison' => $request->input('raison'),
                'created_by' => $authUser->id,
            ]);

            DB::commit();

            // Recharger le solde pour renvoyer la valeur à jour
            $solde->refresh();

            return response()->json([
                'message' => 'Retrait effectué avec succès. Le solde de l\'utilisateur a été débité.',
                'data' => $autre,
                'solde_utilisateur' => [
                    'utilisateur_id' => $utilisateur->id,
                    'solde' => $solde->solde,
                    'solde_formate' => $solde->solde_formate ?? null,
                ],
            ], 201);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }
    public function index(Request $request)
    {
        $authUser = $request->user();
        $utilisateurId = $request->query('utilisateur_id');

        if ($utilisateurId) {
            // Si le demandeur n'est pas admin/vendeur et demande l'historique d'un autre utilisateur -> interdit
            if (!in_array($authUser->role, ['admin', 'vendeur']) && $utilisateurId != $authUser->id) {
                return response()->json(['message' => 'Action non autorisée.'], 403);
            }
            $query = AutreSolde::where('utilisateur_id', $utilisateurId);
        } else {
            if (in_array($authUser->role, ['admin', 'vendeur'])) {
                $query = AutreSolde::query();
            } else {
                $query = AutreSolde::where('utilisateur_id', $authUser->id);
            }
        }

        $perPage = (int) $request->query('per_page', 15);
        $result = $query->with(['utilisateur', 'createdBy'])->orderBy('created_at', 'desc')->paginate($perPage);

        return response()->json($result);
    }

}
