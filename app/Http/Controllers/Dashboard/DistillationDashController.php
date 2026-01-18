<?php

namespace App\Http\Controllers\Dashboard;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use App\Models\Distillation\Distillation;
use App\Models\Distillation\Expedition;
use App\Models\Distillation\Transport;
use App\Models\Distillation\Stock;
use App\Models\Distillation\StockADistiller;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class DistillationDashController extends Controller
{
    
    /**
     * Récupérer le résumé de production (stock matière première)
     */
    public function getResumeProduction(Request $request): JsonResponse
    {
        try {
            $usineFilter = $request->query('usine', 'Toutes');
            
            // Récupérer les données de stock à distiller (matière première)
            $queryStock = StockADistiller::query();
            
            // Filtrer par usine si nécessaire
            if ($usineFilter !== 'Toutes') {
                // Récupérer les distillations de cette usine
                $distillationIds = Distillation::where('usine', $usineFilter)
                    ->whereNotNull('stock_a_distiller_id')
                    ->pluck('stock_a_distiller_id')
                    ->unique()
                    ->toArray();
                
                $queryStock->whereIn('id', $distillationIds);
            }
            
            $stocks = $queryStock->get();
            
            // Grouper par type de matière
            $stocksParType = $stocks->groupBy('type_matiere');
            
            // Mapper les types de matière première
            $typeMapping = [
                'FG' => 'feuilles',
                'CG' => 'clous',
                'GG' => 'griffes'
            ];
            
            $resume = [];
            foreach ($typeMapping as $code => $nom) {
                $stocksDuType = $stocksParType[$code] ?? collect();
                
                $resume[$nom] = [
                    'stock_restant' => $stocksDuType->sum('quantite_restante'),
                    'quantite_initiale' => $stocksDuType->sum('quantite_initiale'),
                    'quantite_utilisee' => $stocksDuType->sum('quantite_utilisee'),
                    'pourcentage_total' => 0
                ];
            }
            
            // Calculer le stock total de matière première
            $stockTotal = array_sum(array_column($resume, 'stock_restant'));
            
            // Calculer les pourcentages
            if ($stockTotal > 0) {
                foreach ($resume as $type => &$stats) {
                    $stats['pourcentage_total'] = number_format(($stats['stock_restant'] / $stockTotal) * 100, 1);
                }
            }
            
            // Calculer le stock total d'huile essentielle
            $stockHe = $this->calculerStockHeTotal($usineFilter);
            
            return response()->json([
                'success' => true,
                'data' => [
                    'resume' => $resume,
                    'totaux' => [
                        'total_stock_huile_essentielle' => $stockHe,
                        'total_stock_matiere_premiere' => $stockTotal,
                        'usine_selectionnee' => $usineFilter
                    ]
                ]
            ]);
            
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Erreur lors du calcul du résumé de production',
                'error' => env('APP_DEBUG') ? $e->getMessage() : null
            ], 500);
        }
    }
    
    /**
     * Récupérer la liste des usines disponibles
     */
    public function getUsinesDisponibles(): JsonResponse
    {
        try {
            $usines = Distillation::select('usine')
                ->whereNotNull('usine')
                ->where('usine', '!=', '')
                ->distinct()
                ->orderBy('usine')
                ->pluck('usine')
                ->toArray();
            
            // Ajouter "Toutes" comme première option
            array_unshift($usines, 'Toutes');
            
            return response()->json([
                'success' => true,
                'data' => $usines
            ]);
            
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Erreur lors de la récupération des usines',
                'error' => env('APP_DEBUG') ? $e->getMessage() : null
            ], 500);
        }
    }
    
    
    
  /**
 * Calculer le rendement moyen par type d'HE
 */
public function getRendementMoyen(Request $request): JsonResponse
{
    try {
        $usineFilter = $request->query('usine', 'Toutes');
        
        // Inclure toutes les distillations qui ont des résultats, pas seulement 'termine'
        $query = Distillation::whereIn('statut', ['termine', 'paye'])
            ->whereNotNull('quantite_traitee')
            ->whereNotNull('quantite_resultat')
            ->where('quantite_traitee', '>', 0);
            
        if ($usineFilter !== 'Toutes') {
            $query->where('usine', $usineFilter);
        }
        
        $distillations = $query->get();
        
        // Si aucune distillation avec résultats
        if ($distillations->isEmpty()) {
            return response()->json([
                'success' => true,
                'data' => [
                    'rendements' => [],
                    'types_existants' => [],
                    'usine_selectionnee' => $usineFilter,
                    'total_distillations' => 0,
                    'message' => 'Aucune distillation avec résultats calculables',
                    'statistiques_globales' => [
                        'total_distillations_toutes' => Distillation::count(),
                        'par_statut' => Distillation::groupBy('statut')->select('statut', DB::raw('COUNT(*) as count'))->get()
                    ]
                ]
            ]);
        }
        
        // D'abord, découvrir quels types d'HE existent réellement
        $typesExistants = $distillations->pluck('type_he')
            ->unique()
            ->filter()
            ->values();
        
        // Initialiser les rendements avec les types réels
        $rendements = [];
        foreach ($typesExistants as $type) {
            $rendements[$type] = ['total' => 0, 'count' => 0, 'moyen' => 0];
        }
        
        foreach ($distillations as $distillation) {
            $type = $distillation->type_he;
            
            if ($type && isset($rendements[$type])) {
                $rendement = ($distillation->quantite_resultat / $distillation->quantite_traitee) * 100;
                $rendements[$type]['total'] += $rendement;
                $rendements[$type]['count']++;
            }
        }
        
        // Calculer les moyennes
        foreach ($rendements as $type => &$data) {
            if ($data['count'] > 0) {
                $data['moyen'] = number_format($data['total'] / $data['count'], 2);
            }
        }
        
        return response()->json([
            'success' => true,
            'data' => [
                'rendements' => $rendements,
                'types_existants' => $typesExistants,
                'usine_selectionnee' => $usineFilter,
                'total_distillations' => $distillations->count(),
                'statistiques' => [
                    'quantite_totale_traitee' => $distillations->sum('quantite_traitee'),
                    'quantite_totale_resultat' => $distillations->sum('quantite_resultat'),
                    'rendement_global' => $distillations->sum('quantite_traitee') > 0 
                        ? number_format(($distillations->sum('quantite_resultat') / $distillations->sum('quantite_traitee')) * 100, 2)
                        : 0
                ]
            ]
        ]);
        
    } catch (\Exception $e) {
        return response()->json([
            'success' => false,
            'message' => 'Erreur lors du calcul des rendements',
            'error' => env('APP_DEBUG') ? $e->getMessage() : null
        ], 500);
    }
}  
    /**
     * Calculer le stock total d'huile essentielle
     */
    private function calculerStockHeTotal($usineFilter): float
    {
        // Récupérer les stocks de produit fini
        $query = Stock::query();
        
        // Filtrer par usine si nécessaire
        if ($usineFilter !== 'Toutes') {
            // Récupérer les distillations de cette usine
            $distillationIds = Distillation::where('usine', $usineFilter)
                ->pluck('id')
                ->toArray();
            
            $query->whereIn('distillation_id', $distillationIds);
        }
        
        // Somme de la quantité disponible dans les stocks
        return (float) $query->sum('quantite_disponible');
    }
    
    /**
     * Récupérer les tendances de production sur les 7 derniers jours
     */
    public function getTendancesProduction(Request $request): JsonResponse
    {
        try {
            $usineFilter = $request->query('usine', 'Toutes');
            $jours = 7;
            
            $tendances = [];
            $dates = [];
            
            for ($i = $jours - 1; $i >= 0; $i--) {
                $date = Carbon::now()->subDays($i)->format('Y-m-d');
                $dates[] = Carbon::parse($date)->format('d/m');
                
                $query = Distillation::where('statut', 'termine')
                    ->whereDate('date_fin', $date);
                    
                if ($usineFilter !== 'Toutes') {
                    $query->where('usine', $usineFilter);
                }
                
                $production = $query->sum('quantite_resultat');
                $tendances[] = $production;
            }
            
            return response()->json([
                'success' => true,
                'data' => [
                    'labels' => $dates,
                    'donnees' => $tendances,
                    'periode' => '7 derniers jours',
                    'usine_selectionnee' => $usineFilter
                ]
            ]);
            
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Erreur lors de la récupération des tendances',
                'error' => env('APP_DEBUG') ? $e->getMessage() : null
            ], 500);
        }
    }
}