<?php

namespace App\Http\Controllers\Distillation;

use App\Http\Controllers\Controller;
use App\Models\Distillation\StockADistiller;
use App\Models\Distillation\Expedition;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;

class StockADistillerController extends Controller
{
    /**
     * Récupérer tous les stocks agrégés du distilleur connecté
     */
    public function index(): JsonResponse
    {
        try {
            $user = Auth::user();
            
            if (!in_array($user->role, ['distilleur', 'admin'])) {
                return response()->json([
                    'success' => false,
                    'message' => 'Accès réservé aux distillateurs et administrateurs'
                ], 403);
            }

            // Construire la requête selon le rôle
            $query = StockADistiller::query();
            
            if ($user->role === 'distilleur') {
                $query->where('distilleur_id', $user->id);
            }
            
            $stocks = $query
                ->with(['distilleur.siteCollecte'])
                ->orderBy('type_matiere')
                ->get()
                ->map(function ($stock) {
                    return $this->formatStock($stock);
                });

            // Statistiques
            $stats = [
                'total' => $stocks->count(),
                'disponible' => $stocks->where('statut', 'disponible')->count(),
                'en_distillation' => $stocks->where('statut', 'en_distillation')->count(),
                'epuise' => $stocks->where('statut', 'epuise')->count(),
                'quantite_initiale_totale' => $stocks->sum('quantite_initiale'),
                'quantite_utilisee_totale' => $stocks->sum('quantite_utilisee'),
                'quantite_restante_totale' => $stocks->sum('quantite_restante')
            ];

            // Grouper par type de matière
            $statsParType = [];
            $stocks->groupBy('type_matiere')->each(function ($stocksParTypeGroup, $type) use (&$statsParType) {
                $statsParType[$type] = [
                    'total' => $stocksParTypeGroup->count(),
                    'quantite_initiale' => $stocksParTypeGroup->sum('quantite_initiale'),
                    'quantite_utilisee' => $stocksParTypeGroup->sum('quantite_utilisee'),
                    'quantite_restante' => $stocksParTypeGroup->sum('quantite_restante'),
                    'disponible' => $stocksParTypeGroup->where('statut', 'disponible')->count(),
                    'en_distillation' => $stocksParTypeGroup->where('statut', 'en_distillation')->count(),
                    'epuise' => $stocksParTypeGroup->where('statut', 'epuise')->count()
                ];
            });

            return response()->json([
                'success' => true,
                'data' => $stocks,
                'stats' => array_merge($stats, ['par_type' => $statsParType]),
                'count' => $stocks->count(),
                'user_role' => $user->role,
                'user_info' => [
                    'id' => $user->id,
                    'nom_complet' => $user->nom . ' ' . $user->prenom,
                    'role' => $user->role
                ]
            ]);

        } catch (\Exception $e) {
            Log::error('Erreur récupération stocks agrégés: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Erreur lors de la récupération des stocks',
                'error' => env('APP_DEBUG') ? $e->getMessage() : null
            ], 500);
        }
    }

    /**
     * Récupérer les expéditions d'un stock spécifique
     */
    public function getExpeditionsDuStock($id): JsonResponse
    {
        try {
            $user = Auth::user();
            
            if (!in_array($user->role, ['distilleur', 'admin'])) {
                return response()->json([
                    'success' => false,
                    'message' => 'Accès réservé aux distillateurs et administrateurs'
                ], 403);
            }

            $stock = StockADistiller::where('id', $id)
                ->when($user->role === 'distilleur', function ($query) use ($user) {
                    return $query->where('distilleur_id', $user->id);
                })
                ->first();
            
            if (!$stock) {
                return response()->json([
                    'success' => false,
                    'message' => 'Stock non trouvé ou non autorisé'
                ], 404);
            }

            // Récupérer toutes les expéditions de ce type pour ce distilleur
            $expeditions = Expedition::whereHas('ficheLivraison', function($query) use ($stock) {
                    $query->where('distilleur_id', $stock->distilleur_id);
                })
                ->where('type_matiere', $stock->type_matiere)
                ->where('statut', 'receptionne')
                ->with(['ficheLivraison.livreur', 'ficheLivraison.stockpv'])
                ->orderBy('date_reception', 'desc')
                ->get();

            // Calculer les contributions
            $totalQuantite = $expeditions->sum('quantite_recue');
            
            $expeditions->each(function ($expedition) use ($totalQuantite) {
                $expedition->pourcentage_contribution = $totalQuantite > 0 ? 
                    ($expedition->quantite_recue / $totalQuantite) * 100 : 0;
                $expedition->pourcentage_contribution_formate = number_format($expedition->pourcentage_contribution, 2) . ' %';
            });

            return response()->json([
                'success' => true,
                'stock_info' => $this->formatStock($stock),
                'expeditions' => $expeditions,
                'stats' => [
                    'total_expeditions' => $expeditions->count(),
                    'quantite_totale' => $totalQuantite,
                    'quantite_moyenne' => $expeditions->count() > 0 ? $totalQuantite / $expeditions->count() : 0
                ],
                'distilleur_info' => [
                    'id' => $user->id,
                    'nom_complet' => $user->nom . ' ' . $user->prenom
                ]
            ]);

        } catch (\Exception $e) {
            Log::error('Erreur récupération expéditions du stock: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Erreur lors de la récupération des expéditions',
                'error' => env('APP_DEBUG') ? $e->getMessage() : null
            ], 500);
        }
    }

    /**
     * Formater un stock pour l'API
     */
    private function formatStock(StockADistiller $stock): array
    {
        return [
            'id' => $stock->id,
            'distilleur_id' => $stock->distilleur_id,
            'type_matiere' => $stock->type_matiere,
            'quantite_initiale' => $stock->quantite_initiale,
            'quantite_utilisee' => $stock->quantite_utilisee,
            'quantite_restante' => $stock->quantite_restante,
            'taux_humidite_moyen' => $stock->taux_humidite_moyen,
            'taux_dessiccation_moyen' => $stock->taux_dessiccation_moyen,
            'numero_pv_reference' => $stock->numero_pv_reference,
            'statut' => $stock->statut,
            'observations' => $stock->observations,
            'created_at' => $stock->created_at,
            'updated_at' => $stock->updated_at,
            'est_disponible' => $stock->estDisponible(),
            'est_en_distillation' => $stock->estEnDistillation(),
            'est_epuise' => $stock->estEpuise(),
            'peut_distiller' => $stock->estDisponible() && $stock->quantite_restante > 0,
            'distilleur' => [
                'id' => $stock->distilleur_id,
                'nom_complet' => $stock->distilleur->nom . ' ' . $stock->distilleur->prenom,
                'site_collecte' => $stock->distilleur->siteCollecte->Nom ?? 'Non défini'
            ]
        ];
    }
}