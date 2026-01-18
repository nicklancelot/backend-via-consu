<?php

namespace App\Http\Controllers\Distillation;

use App\Http\Controllers\Controller;
use App\Models\Distillation\Distillation;
use App\Models\Distillation\StockADistiller;
use App\Models\Distillation\Stock;
use App\Models\SoldeUser;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Carbon\Carbon;

class DistillationController extends Controller
{
    /**
     * Récupérer toutes les distillations
     */
    public function getListeDistillations(): JsonResponse
    {
        try {
            $user = Auth::user();
            
            if (!in_array($user->role, ['distilleur', 'admin'])) {
                return response()->json([
                    'success' => false,
                    'message' => 'Accès réservé aux distillateurs et administrateurs'
                ], 403);
            }
            
            $query = Distillation::query();
            
            if ($user->role === 'distilleur') {
                $query->where('created_by', $user->id);
            }
            
            $distillations = $query->orderBy('created_at', 'desc')->get();
            
            $distillationsFormatees = $distillations->map(function ($distillation) {
                return $this->formatDistillation($distillation);
            });
            
            $stats = [
                'total' => $distillations->count(),
                'en_cours' => $distillations->where('statut', 'en_cours')->count(),
                'termines' => $distillations->where('statut', 'termine')->count(),
                'payes' => $distillations->where('statut', 'paye')->count()
            ];
            
            return response()->json([
                'success' => true,
                'message' => 'Liste des distillations récupérée',
                'data' => $distillationsFormatees,
                'stats' => $stats
            ]);
            
        } catch (\Exception $e) {
            Log::error('Erreur récupération liste distillations: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Erreur lors de la récupération des distillations'
            ], 500);
        }
    }
    
    /**
     * Ajouter une nouvelle distillation
     */
    public function ajouterDistillation(Request $request): JsonResponse
    {
        try {
            $user = Auth::user();
            
            if ($user->role !== 'distilleur') {
                return response()->json([
                    'success' => false,
                    'message' => 'Accès réservé aux distillateurs'
                ], 403);
            }
        
            // Validation simple
            $validator = Validator::make($request->all(), [
                'stock_id' => 'required|exists:stock_a_distillers,id',
                'quantite_a_distiller' => 'required|numeric|min:0.1',
                'id_ambalic' => 'required|string|max:50',
                'date_debut' => 'required|date_format:Y-m-d H:i:s', // Format date et heure
                'usine' => 'required|string|max:100',
                'duree_estimee_jours' => 'nullable|integer|min:1', // Durée estimée en jours
                'prix_unitaire' => 'nullable|numeric|min:0' // AJOUT: prix unitaire sans déduction
            ]);
            
            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Erreur de validation',
                    'errors' => $validator->errors()
                ], 422);
            }
            
            // Vérifier le stock
            $stock = StockADistiller::where('id', $request->stock_id)
                ->where('distilleur_id', $user->id)
                ->first();
            
            if (!$stock) {
                return response()->json([
                    'success' => false,
                    'message' => 'Stock non trouvé ou non autorisé'
                ], 404);
            }
            
            if ($stock->quantite_restante <= 0) {
                return response()->json([
                    'success' => false,
                    'message' => 'Stock épuisé'
                ], 400);
            }
            
            if ($request->quantite_a_distiller > $stock->quantite_restante) {
                return response()->json([
                    'success' => false,
                    'message' => 'Quantité insuffisante dans le stock'
                ], 400);
            }
            
            DB::beginTransaction();
            
            try {
                // Mettre à jour le stock
                $stock->quantite_utilisee += $request->quantite_a_distiller;
                $stock->quantite_restante -= $request->quantite_a_distiller;
                
                if ($stock->quantite_restante <= 0) {
                    $stock->statut = 'epuise';
                } else {
                    $stock->statut = 'disponible';
                }
                
                $stock->save();
                
                // Créer la distillation
                $distillation = Distillation::create([
                    'stock_a_distiller_id' => $stock->id,
                    'type_matiere_premiere' => $stock->type_matiere,
                    'numero_pv' => $stock->numero_pv_reference ?? 'PV-DIST-' . now()->format('Ymd'),
                    'quantite_recue' => $stock->quantite_initiale,
                    'poids_distiller' => $request->quantite_a_distiller,
                    'statut' => 'en_cours',
                    'id_ambalic' => $request->id_ambalic,
                    'date_debut' => $request->date_debut,
                    'usine' => $request->usine,
                    'duree_distillation' => $request->duree_estimee_jours,
                    'prix_unitaire' => $request->prix_unitaire, // AJOUT: prix unitaire sans calcul
                    'created_by' => $user->id
                ]);
                
                DB::commit();
                
                return response()->json([
                    'success' => true,
                    'message' => 'Distillation ajoutée avec succès',
                    'data' => $this->formatDistillation($distillation)
                ]);
                
            } catch (\Exception $e) {
                DB::rollBack();
                throw $e;
            }
            
        } catch (\Exception $e) {
            Log::error('Erreur ajout distillation: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Erreur lors de l\'ajout de la distillation'
            ], 500);
        }
    }
    
    /**
     * Terminer une distillation
     */
    public function terminerDistillation(Request $request, $id): JsonResponse
    {
        try {
            $user = Auth::user();
            
            if ($user->role !== 'distilleur') {
                return response()->json([
                    'success' => false,
                    'message' => 'Accès réservé aux distillateurs'
                ], 403);
            }
            
            // Validation simple
            $validator = Validator::make($request->all(), [
                'quantite_traitee' => 'required|numeric|min:0.1',
                'date_fin' => 'required|date_format:Y-m-d H:i:s', // Format date et heure
                'type_he' => 'required|string|max:50',
                'quantite_resultat' => 'required|numeric|min:0.1',
                'reference' => 'nullable|string|max:100',
                'matiere' => 'nullable|string|max:100',
                'site' => 'nullable|string|max:100',
                'nom_distillateur' => 'required|string|max:100',
                'observations' => 'nullable|string'
            ]);
            
            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Erreur de validation',
                    'errors' => $validator->errors()
                ], 422);
            }
            
            // Vérifier la distillation
            $distillation = Distillation::where('id', $id)
                ->where('created_by', $user->id)
                ->first();
            
            if (!$distillation) {
                return response()->json([
                    'success' => false,
                    'message' => 'Distillation non trouvée ou non autorisée'
                ], 404);
            }
            
            if ($distillation->statut !== 'en_cours') {
                return response()->json([
                    'success' => false,
                    'message' => 'Seules les distillations en cours peuvent être terminées'
                ], 400);
            }
            
            if ($request->quantite_traitee > $distillation->poids_distiller) {
                return response()->json([
                    'success' => false,
                    'message' => 'La quantité traitée ne peut pas dépasser la quantité utilisée'
                ], 400);
            }
            
            DB::beginTransaction();
            
            try {
                // Gérer la quantité non utilisée
                if ($request->quantite_traitee < $distillation->poids_distiller) {
                    $quantiteNonUtilisee = $distillation->poids_distiller - $request->quantite_traitee;
                    
                    if ($distillation->stock_a_distiller_id) {
                        $stock = StockADistiller::where('id', $distillation->stock_a_distiller_id)
                            ->where('distilleur_id', $user->id)
                            ->first();
                        
                        if ($stock) {
                            $stock->quantite_utilisee -= $quantiteNonUtilisee;
                            $stock->quantite_restante += $quantiteNonUtilisee;
                            $stock->save();
                        }
                    }
                }
                
                // Mettre à jour la distillation
                $distillation->update([
                    'statut' => 'termine',
                    'quantite_traitee' => $request->quantite_traitee,
                    'date_fin' => $request->date_fin,
                    'type_he' => $request->type_he,
                    'quantite_resultat' => $request->quantite_resultat,
                    'reference' => $request->reference ?? null,
                    'matiere' => $request->matiere ?? null,
                    'site' => $request->site ?? null,
                    'nom_distillateur' => $request->nom_distillateur,
                    'observations' => $request->observations ?? 'Distillation terminée'
                ]);
                
                // Calculer et sauvegarder la durée automatiquement
                $distillation->calculerDuree();
                $distillation->save();
                
                DB::commit();
                
                return response()->json([
                    'success' => true,
                    'message' => 'Distillation terminée avec succès',
                    'data' => $this->formatDistillation($distillation)
                ]);
                
            } catch (\Exception $e) {
                DB::rollBack();
                throw $e;
            }
            
        } catch (\Exception $e) {
            Log::error('Erreur terminaison distillation: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Erreur lors de la terminaison de la distillation'
            ], 500);
        }
    }
    
    /**
     * Enregistrer les coûts (paye)
     */
     public function enregistrerCouts(Request $request, $id): JsonResponse
    {
        try {
            $user = Auth::user();
            
            if ($user->role !== 'distilleur') {
                return response()->json([
                    'success' => false,
                    'message' => 'Accès réservé aux distillateurs'
                ], 403);
            }
        
            // MODIFICATION: SUPPRIMÉ prix_unitaire de la validation
            $validator = Validator::make($request->all(), [
                // SUPPRIMÉ: 'prix_unitaire' => 'required|numeric|min:0',
                
                // Bois de chauffage
                'quantite_bois_chauffage' => 'required|numeric|min:0',
                'prix_bois_chauffage' => 'required|numeric|min:0',
                
                // Carburant
                'quantite_carburant' => 'required|numeric|min:0',
                'prix_carburant' => 'required|numeric|min:0',
                
                // Main d'œuvre simplifiée
                'nombre_ouvriers' => 'required|integer|min:1',
                'prix_main_oeuvre' => 'required|numeric|min:0', // Prix PAR ouvrier
            ]);
            
            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Erreur de validation',
                    'errors' => $validator->errors()
                ], 422);
            }
            
            // Vérifier la distillation
            $distillation = Distillation::where('id', $id)
                ->where('created_by', $user->id)
                ->first();
            
            if (!$distillation) {
                return response()->json([
                    'success' => false,
                    'message' => 'Distillation non trouvée ou non autorisée'
                ], 404);
            }
            
            if ($distillation->statut !== 'termine') {
                return response()->json([
                    'success' => false,
                    'message' => 'Seules les distillations terminées peuvent être payées'
                ], 400);
            }
            
            // Vérifier le solde
            $soldeUser = SoldeUser::where('utilisateur_id', $user->id)->first();
            
            if (!$soldeUser) {
                return response()->json([
                    'success' => false,
                    'message' => 'Aucun compte solde trouvé'
                ], 400);
            }
            
            // MODIFICATION: SUPPRIMÉ le calcul de coutMatierePremiere
            // $coutMatierePremiere = $distillation->poids_distiller * $request->prix_unitaire;
            $coutBoisChauffage = $request->quantite_bois_chauffage * $request->prix_bois_chauffage;
            $coutCarburant = $request->quantite_carburant * $request->prix_carburant;
            $coutMainOeuvre = $request->nombre_ouvriers * $request->prix_main_oeuvre; // NOUVEAU CALCUL
            
            $coutTotal = $coutBoisChauffage + $coutCarburant + $coutMainOeuvre;
            
            if ($soldeUser->solde < $coutTotal) {
                return response()->json([
                    'success' => false,
                    'message' => 'Solde insuffisant'
                ], 400);
            }
            
            DB::beginTransaction();
            
            try {
                // Débiter le solde
                $soldeUser->solde -= $coutTotal;
                $soldeUser->save();

                $distillation->update([
                    'statut' => 'paye',
                    'quantite_bois_chauffage' => $request->quantite_bois_chauffage,
                    'prix_bois_chauffage' => $request->prix_bois_chauffage,
                    'quantite_carburant' => $request->quantite_carburant,
                    'prix_carburant' => $request->prix_carburant,
                    'nombre_ouvriers' => $request->nombre_ouvriers,
                    'prix_main_oeuvre' => $coutMainOeuvre, 
                    'observations' => 'Coûts enregistrés et paiement effectué'
                ]);
                
                DB::commit();
                
                return response()->json([
                    'success' => true,
                    'message' => 'Coûts enregistrés et distillation payée avec succès',
                    'data' => $this->formatDistillation($distillation),
                    'solde_info' => [
                        'ancien_solde' => $soldeUser->solde + $coutTotal,
                        'nouveau_solde' => $soldeUser->solde
                    ],
                    'couts' => [
                        'bois_chauffage' => $coutBoisChauffage,
                        'carburant' => $coutCarburant,
                        'main_oeuvre' => [
                            'nombre_ouvriers' => $request->nombre_ouvriers,
                            'prix_par_ouvrier' => $request->prix_main_oeuvre,
                            'total' => $coutMainOeuvre
                        ],
                        'total_operationnel' => $coutTotal,
                        // SUPPRIMÉ: 'matiere_premiere' => $coutMatierePremiere,
                        'cout_total' => $coutTotal // SUPPRIMÉ: + $coutMatierePremiere
                    ]
                ]);
                
            } catch (\Exception $e) {
                DB::rollBack();
                throw $e;
            }
            
        } catch (\Exception $e) {
            Log::error('Erreur enregistrement coûts: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Erreur lors de l\'enregistrement des coûts'
            ], 500);
        }
    }
    
    /**
     * Récupérer les détails d'une distillation
     */
    public function show($id): JsonResponse
    {
        try {
            $user = Auth::user();
            
            if (!in_array($user->role, ['distilleur', 'admin'])) {
                return response()->json([
                    'success' => false,
                    'message' => 'Accès réservé aux distillateurs et administrateurs'
                ], 403);
            }
            
            $query = Distillation::where('id', $id);
            
            if ($user->role === 'distilleur') {
                $query->where('created_by', $user->id);
            }
            
            $distillation = $query->first();
            
            if (!$distillation) {
                return response()->json([
                    'success' => false,
                    'message' => 'Distillation non trouvée ou non autorisée'
                ], 404);
            }
            
            return response()->json([
                'success' => true,
                'data' => $this->formatDistillation($distillation, true)
            ]);
            
        } catch (\Exception $e) {
            Log::error('Erreur récupération distillation: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Erreur lors de la récupération de la distillation'
            ], 500);
        }
    }
    
    /**
     * Récupérer les stocks disponibles
     */
    public function getStocksDisponibles(): JsonResponse
    {
        try {
            $user = Auth::user();
            
            if ($user->role !== 'distilleur') {
                return response()->json([
                    'success' => false,
                    'message' => 'Accès réservé aux distillateurs'
                ], 403);
            }
            
            $stocks = StockADistiller::where('distilleur_id', $user->id)
                ->stockDisponible()
                ->orderBy('type_matiere')
                ->get()
                ->map(function ($stock) {
                    return [
                        'id' => $stock->id,
                        'type_matiere' => $stock->type_matiere,
                        'quantite_restante' => (float) $stock->quantite_restante,
                        'numero_pv_reference' => $stock->numero_pv_reference,
                        'taux_humidite_moyen' => $stock->taux_humidite_moyen,
                        'taux_dessiccation_moyen' => $stock->taux_dessiccation_moyen
                    ];
                });
            
            return response()->json([
                'success' => true,
                'data' => $stocks,
                'count' => $stocks->count()
            ]);
            
        } catch (\Exception $e) {
            Log::error('Erreur récupération stocks disponibles: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Erreur lors de la récupération des stocks'
            ], 500);
        }
    }

    /**
     * Récupérer les distillations par statut
     */
    public function getDistillationsParStatut($statut): JsonResponse
    {
        try {
            $user = Auth::user();
            
            if (!in_array($user->role, ['distilleur', 'admin'])) {
                return response()->json([
                    'success' => false,
                    'message' => 'Accès réservé aux distillateurs et administrateurs'
                ], 403);
            
            }
            
            // Valider le statut
            $statutsValides = ['en_attente', 'en_cours', 'termine', 'paye'];
            if (!in_array($statut, $statutsValides)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Statut non valide'
                ], 400);
            }
            
            $query = Distillation::where('statut', $statut);
            
            if ($user->role === 'distilleur') {
                $query->where('created_by', $user->id);
            }
            
            $distillations = $query->orderBy('created_at', 'desc')->get();
            
            $distillationsFormatees = $distillations->map(function ($distillation) {
                return $this->formatDistillation($distillation);
            });
            
            return response()->json([
                'success' => true,
                'message' => 'Distillations ' . $statut . ' récupérées',
                'data' => $distillationsFormatees,
                'count' => $distillations->count()
            ]);
            
        } catch (\Exception $e) {
            Log::error('Erreur récupération distillations par statut: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Erreur lors de la récupération des distillations'
            ], 500);
        }
    }

    /**
     * Mettre à jour une distillation
     */
    public function updateDistillation(Request $request, $id): JsonResponse
    {
        try {
            $user = Auth::user();
            
            if ($user->role !== 'distilleur') {
                return response()->json([
                    'success' => false,
                    'message' => 'Accès réservé aux distillateurs'
                ], 403);
            }
            
            // Vérifier la distillation
            $distillation = Distillation::where('id', $id)
                ->where('created_by', $user->id)
                ->first();
            
            if (!$distillation) {
                return response()->json([
                    'success' => false,
                    'message' => 'Distillation non trouvée ou non autorisée'
                ], 404);
            }
            
            // Validation selon le statut
            $rules = [];
            
            if ($distillation->estEnCours()) {
                $rules = [
                    'date_debut' => 'nullable|date_format:Y-m-d H:i:s',
                    'usine' => 'nullable|string|max:100',
                    'observations' => 'nullable|string'
                ];
            } elseif ($distillation->estTerminee() || $distillation->estPayee()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Les distillations terminées ou payées ne peuvent pas être modifiées'
                ], 400);
            }
            
            $validator = Validator::make($request->all(), $rules);
            
            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Erreur de validation',
                    'errors' => $validator->errors()
                ], 422);
            }
            
            // Mettre à jour
            $distillation->update($request->only(array_keys($rules)));
            
            return response()->json([
                'success' => true,
                'message' => 'Distillation mise à jour avec succès',
                'data' => $this->formatDistillation($distillation)
            ]);
            
        } catch (\Exception $e) {
            Log::error('Erreur mise à jour distillation: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Erreur lors de la mise à jour de la distillation'
            ], 500);
        }
    }

    /**
     * Formater une distillation pour l'API
     */
    private function formatDistillation(Distillation $distillation, $details = false): array
    {
        $data = [
            'id' => $distillation->id,
            'type_matiere_premiere' => $distillation->type_matiere_premiere,
            'quantite_utilisee' => (float) $distillation->quantite_utilisee,
            'statut' => $distillation->statut,
            'id_ambalic' => $distillation->id_ambalic,
            'date_debut' => $distillation->date_debut ? $distillation->date_debut->format('Y-m-d H:i:s') : null,
            'date_fin' => $distillation->date_fin ? $distillation->date_fin->format('Y-m-d H:i:s') : null,
            'usine' => $distillation->usine,
            'quantite_traitee' => (float) $distillation->quantite_traitee,
            'type_he' => $distillation->type_he,
            'quantite_resultat' => (float) $distillation->quantite_resultat,
            'reference' => $distillation->reference,
            'matiere' => $distillation->matiere,
            'site' => $distillation->site,
            'nom_distillateur' => $distillation->nom_distillateur, // Nouveau champ
            'responsable_id' => $distillation->responsable_id, // ID du responsable
            'nom_responsable' => $distillation->nom_responsable, // Nom complet du responsable
            'created_at' => $distillation->created_at->format('Y-m-d H:i:s'),
            'peut_terminer' => $distillation->estEnCours(),
            'peut_payer' => $distillation->estTerminee(),
            'duree_formattee' => $distillation->duree_reelle_formatee,
            'duree_calculee_heures' => $distillation->duree_calculee_heures,
            'duree_calculee_jours' => $distillation->duree_calculee_jours,
            'duree_estimee_jours' => $distillation->duree_distillation,
            'difference_duree_formatee' => $distillation->difference_duree_formatee,
            'rendement_formate' => $distillation->rendement_formatee,
            'rendement_pourcentage' => $distillation->rendement
        ];
        
        if ($distillation->stock_a_distiller_id) {
            $data['stock_id'] = $distillation->stock_a_distiller_id;
        }
        
        // Ajouter les coûts si payé ou si détails demandés
        if ($distillation->estPayee() || $details) {
            $data['prix_unitaire'] = $distillation->prix_unitaire;
            $data['prix_total_matiere'] = $distillation->prix_total;
            
            $data['couts'] = [
                'bois_chauffage' => [
                    'quantite' => $distillation->quantite_bois_chauffage,
                    'prix_unitaire' => $distillation->prix_bois_chauffage,
                    'total' => $distillation->cout_bois_chauffage
                ],
                'carburant' => [
                    'quantite' => $distillation->quantite_carburant,
                    'prix_unitaire' => $distillation->prix_carburant,
                    'total' => $distillation->cout_carburant
                ],
                'main_oeuvre' => [
                    'nombre_ouvriers' => $distillation->nombre_ouvriers,
                    'heures_par_ouvrier' => $distillation->heures_travail_par_ouvrier,
                    'heures_totales' => $distillation->heures_travail_totales,
                    'total' => $distillation->cout_main_oeuvre,
                    'cout_horaire_moyen' => $distillation->cout_horaire_moyen_formatee,
                    'cout_par_heure_travail' => $distillation->cout_par_heure_travail_formatee
                ],
                'total_operationnel' => $distillation->cout_total_distillation,
                'cout_total_matiere' => $distillation->prix_total,
                'cout_total' => $distillation->cout_total_distillation + ($distillation->prix_total ?? 0)
            ];
            
            // Calculer le rendement financier
            if ($distillation->quantite_resultat > 0) {
                $data['couts']['cout_par_litre'] = $distillation->cout_par_produit_formatee;
            }
        }
        
        // Ajouter des informations sur le stock produit fini
        if ($details) {
            if ($distillation->stock) {
                $data['stock_produit_fini'] = [
                    'id' => $distillation->stock->id,
                    'quantite_disponible' => $distillation->stock->quantite_disponible,
                    'quantite_reservee' => $distillation->stock->quantite_reservee,
                    'quantite_sortie' => $distillation->stock->quantite_sortie,
                    'statut' => $distillation->stock->statut,
                    'pourcentage_utilise' => $distillation->stock->pourcentage_utilise
                ];
            }
            
            // Ajouter des informations sur le stock source
            if ($distillation->stockADistiller) {
                $data['stock_source'] = [
                    'id' => $distillation->stockADistiller->id,
                    'type_matiere' => $distillation->stockADistiller->type_matiere,
                    'quantite_restante' => $distillation->stockADistiller->quantite_restante,
                    'pourcentage_utilise' => $distillation->pourcentage_utilise_stock
                ];
            }
            
            // Ajouter des statistiques
            $data['statistiques'] = [
                'heures_travail_totales' => $distillation->heures_travail_totales_formatee,
                'cout_total_distillation' => $distillation->cout_total_distillation_formatee
            ];
        }
        
        return $data;
    }

    /**
     * Récupérer les statistiques des distillations
     */
    public function getStatistiques(): JsonResponse
    {
        try {
            $user = Auth::user();
            
            if (!in_array($user->role, ['distilleur', 'admin'])) {
                return response()->json([
                    'success' => false,
                    'message' => 'Accès réservé aux distillateurs et administrateurs'
                ], 403);
            }
            
            $query = Distillation::query();
            
            if ($user->role === 'distilleur') {
                $query->where('created_by', $user->id);
            }
            
            $distillations = $query->get();
            $distillationsTerminees = $distillations->whereIn('statut', ['termine', 'paye']);
            
            $statistiques = [
                'total_distillations' => $distillations->count(),
                'en_cours' => $distillations->where('statut', 'en_cours')->count(),
                'terminees' => $distillations->where('statut', 'termine')->count(),
                'payees' => $distillations->where('statut', 'paye')->count(),
                
                // Quantités
                'quantite_totale_traitee' => $distillationsTerminees->sum('quantite_traitee'),
                'quantite_totale_resultat' => $distillationsTerminees->sum('quantite_resultat'),
                'rendement_moyen' => $distillationsTerminees->avg('rendement') ?? 0,
                
                // Durées
                'duree_moyenne_heures' => $distillationsTerminees->avg('duree_calculee_heures') ?? 0,
                'duree_moyenne_jours' => $distillationsTerminees->avg('duree_calculee_jours') ?? 0,
                
                // Types d'HE produits
                'types_he' => $distillationsTerminees->groupBy('type_he')->map(function ($group) {
                    return [
                        'count' => $group->count(),
                        'quantite_totale' => $group->sum('quantite_resultat')
                    ];
                })
            ];
            
            // Ajouter les coûts si admin ou si l'utilisateur a des distillations payées
            if ($user->role === 'admin' || $distillations->where('statut', 'paye')->count() > 0) {
                $distillationsPayees = $distillations->where('statut', 'paye');
                
                $statistiques['couts'] = [
                    'total_matiere_premiere' => $distillationsPayees->sum('prix_total'),
                    'total_bois_chauffage' => $distillationsPayees->sum('cout_bois_chauffage'),
                    'total_carburant' => $distillationsPayees->sum('cout_carburant'),
                    'total_main_oeuvre' => $distillationsPayees->sum('cout_main_oeuvre'),
                    'total_operationnel' => $distillationsPayees->sum('cout_total_distillation'),
                    'cout_total' => $distillationsPayees->sum('prix_total') + $distillationsPayees->sum('cout_total_distillation'),
                    'cout_moyen_par_litre' => $distillationsPayees->avg('cout_par_produit') ?? 0
                ];
            }
            
            return response()->json([
                'success' => true,
                'message' => 'Statistiques récupérées',
                'data' => $statistiques
            ]);
            
        } catch (\Exception $e) {
            Log::error('Erreur récupération statistiques: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Erreur lors de la récupération des statistiques'
            ], 500);
        }
    }

    /**
     * Annuler une distillation
     */
    public function annulerDistillation($id): JsonResponse
    {
        try {
            $user = Auth::user();
            
            if ($user->role !== 'distilleur') {
                return response()->json([
                    'success' => false,
                    'message' => 'Accès réservé aux distillateurs'
                ], 403);
            }
            
            // Vérifier la distillation
            $distillation = Distillation::where('id', $id)
                ->where('created_by', $user->id)
                ->first();
            
            if (!$distillation) {
                return response()->json([
                    'success' => false,
                    'message' => 'Distillation non trouvée ou non autorisée'
                ], 404);
            }
            
            if (!$distillation->estEnCours() && !$distillation->estEnAttente()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Seules les distillations en attente ou en cours peuvent être annulées'
                ], 400);
            }
            
            DB::beginTransaction();
            
            try {
                // Restituer la quantité au stock source si applicable
                if ($distillation->stock_a_distiller_id && $distillation->poids_distiller > 0) {
                    $stock = StockADistiller::where('id', $distillation->stock_a_distiller_id)
                        ->where('distilleur_id', $user->id)
                        ->first();
                    
                    if ($stock) {
                        $stock->quantite_utilisee -= $distillation->poids_distiller;
                        $stock->quantite_restante += $distillation->poids_distiller;
                        $stock->statut = 'disponible';
                        $stock->save();
                    }
                }
                
                // Supprimer la distillation
                $distillation->delete();
                
                DB::commit();
                
                return response()->json([
                    'success' => true,
                    'message' => 'Distillation annulée avec succès'
                ]);
                
            } catch (\Exception $e) {
                DB::rollBack();
                throw $e;
            }
            
        } catch (\Exception $e) {
            Log::error('Erreur annulation distillation: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Erreur lors de l\'annulation de la distillation'
            ], 500);
        }
    }
}