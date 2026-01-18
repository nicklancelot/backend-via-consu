<?php

namespace App\Http\Controllers\Distillation;

use App\Http\Controllers\Controller;
use App\Models\Distillation\Distillation;
use App\Models\Distillation\Stock;
use App\Models\Distillation\Transport;
use App\Models\Livreur;
use App\Models\SoldeUser;
use App\Models\Utilisateur;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\DB;

class TransportController extends Controller
{
    /**
     * Récupérer les vendeurs disponibles
     */
    public function getVendeursDisponibles(): JsonResponse
    {
        try {
            $vendeurs = Utilisateur::where('role', 'vendeur')
                ->with('localisation')
                ->get()
                ->map(function ($vendeur) {
                    return [
                        'id' => $vendeur->id,
                        'nom_complet' => $vendeur->nom . ' ' . $vendeur->prenom,
                        'nom' => $vendeur->nom,
                        'prenom' => $vendeur->prenom,
                        'numero' => $vendeur->numero,
                        'localisation' => $vendeur->localisation->Nom ?? 'Non défini',
                        'localisation_id' => $vendeur->localisation_id
                    ];
                });
            
            return response()->json([
                'success' => true,
                'data' => $vendeurs
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Erreur lors de la récupération des vendeurs',
                'error' => env('APP_DEBUG') ? $e->getMessage() : null
            ], 500);
        }
    }

    /**
     * Récupérer les livreurs disponibles
     */
    public function getLivreursDisponibles(): JsonResponse
    {
        try {
            $livreurs = Livreur::all()
                ->map(function ($livreur) {
                    return [
                        'id' => $livreur->id,
                        'nom_complet' => $livreur->nom . ' ' . $livreur->prenom,
                        'nom' => $livreur->nom,
                        'prenom' => $livreur->prenom,
                        'numero_vehicule' => $livreur->numero_vehicule,
                        'zone_livraison' => $livreur->zone_livraison,
                        'telephone' => $livreur->telephone
                    ];
                });
            
            return response()->json([
                'success' => true,
                'data' => $livreurs
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Erreur lors de la récupération des livreurs',
                'error' => env('APP_DEBUG') ? $e->getMessage() : null
            ], 500);
        }
    }

   public function creerTransport(Request $request): JsonResponse
{
    try {
        $user = Auth::user();
        
        if (!in_array($user->role, ['distilleur', 'admin'])) {
            return response()->json([
                'success' => false,
                'message' => 'Accès réservé aux distillateurs et administrateurs'
            ], 403);
        }

        $validator = Validator::make($request->all(), [
            'type_produit' => 'required|string|max:50',
            'vendeur_id' => 'required|exists:utilisateurs,id',
            'livreur_id' => 'required|exists:livreurs,id',
            'date_transport' => 'required|date',
            'site_destination' => 'required|string|max:100',
            'quantite_a_livrer' => 'required|numeric|min:0.1',
            'frais_transport' => 'nullable|numeric|min:0', 
            'type_transport' => 'nullable|string|max:50', 
            'ristourne_regionale' => 'nullable|numeric|min:0',
            'ristourne_communale' => 'nullable|numeric|min:0',
            'observations' => 'nullable|string'
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Erreur de validation',
                'errors' => $validator->errors()
            ], 422);
        }

        // Vérifier le solde avant la transaction
        $montantTotal = ($request->frais_transport ?? 0) 
                      + ($request->ristourne_regionale ?? 0) 
                      + ($request->ristourne_communale ?? 0);
        
        if ($montantTotal > 0) {
            $soldeUser = SoldeUser::where('utilisateur_id', $user->id)->first();
            
            if (!$soldeUser) {
                return response()->json([
                    'success' => false,
                    'message' => 'Compte solde introuvable'
                ], 400);
            }
            
            if ($soldeUser->solde < $montantTotal) {
                return response()->json([
                    'success' => false,
                    'message' => 'Solde insuffisant pour couvrir les frais de transport et ristournes',
                    'details' => [
                        'solde_disponible' => $soldeUser->solde,
                        'montant_requis' => $montantTotal,
                        'detail_frais' => [
                            'frais_transport' => $request->frais_transport ?? 0,
                            'ristourne_regionale' => $request->ristourne_regionale ?? 0,
                            'ristourne_communale' => $request->ristourne_communale ?? 0
                        ]
                    ]
                ], 400);
            }
        }

        DB::beginTransaction();

        try {
            // Récupérer TOUS les stocks du même type
            $stocks = Stock::where('distilleur_id', $user->id)
                ->where('type_produit', $request->type_produit)
                ->where('quantite_disponible', '>', 0)
                ->where('statut', 'disponible')
                ->lockForUpdate()
                ->orderBy('date_entree', 'asc') // FIFO: premier entré, premier sorti
                ->get();
            
            if ($stocks->isEmpty()) {
                DB::rollBack();
                return response()->json([
                    'success' => false,
                    'message' => 'Aucun stock disponible pour le type de produit: ' . $request->type_produit
                ], 404);
            }

            // Calculer la quantité totale disponible
            $quantiteTotaleDisponible = $stocks->sum('quantite_disponible');
            
            // Vérifier que la quantité demandée est disponible
            if ($quantiteTotaleDisponible < $request->quantite_a_livrer) {
                DB::rollBack();
                return response()->json([
                    'success' => false,
                    'message' => 'Quantité insuffisante dans les stocks',
                    'details' => [
                        'quantite_demandee' => $request->quantite_a_livrer,
                        'quantite_totale_disponible' => $quantiteTotaleDisponible,
                        'nombre_lots_disponibles' => $stocks->count(),
                        'type_produit' => $request->type_produit
                    ]
                ], 400);
            }

            // Vérifier que le vendeur est bien un vendeur
            $vendeur = Utilisateur::where('id', $request->vendeur_id)
                ->where('role', 'vendeur')
                ->first();
            
            if (!$vendeur) {
                DB::rollBack();
                return response()->json([
                    'success' => false,
                    'message' => 'L\'utilisateur avec ID ' . $request->vendeur_id . ' doit être un vendeur'
                ], 400);
            }

            // Récupérer les informations d'un lot pour référence
            $premierLot = $stocks->first();
            
            // Répartir la quantité sur les différents lots (FIFO)
            $quantiteRestanteALivrer = $request->quantite_a_livrer;
            $lotsUtilises = [];
            
            foreach ($stocks as $stock) {
                if ($quantiteRestanteALivrer <= 0) break;
                
                $quantiteAPrendre = min($stock->quantite_disponible, $quantiteRestanteALivrer);
                
                // Sortir la quantité du stock
                if (!$stock->sortirQuantite($quantiteAPrendre)) {
                    DB::rollBack();
                    return response()->json([
                        'success' => false,
                        'message' => 'Erreur lors de la sortie de la quantité du stock ID: ' . $stock->id
                    ], 500);
                }
                
                $lotsUtilises[] = [
                    'stock_id' => $stock->id,
                    'quantite_pris' => $quantiteAPrendre,
                    'quantite_restante' => $stock->quantite_disponible
                ];
                
                $quantiteRestanteALivrer -= $quantiteAPrendre;
            }

            // Créer le transport
            $transport = Transport::create([
                'stock_id' => $premierLot->id,
                'vendeur_id' => $vendeur->id,
                'livreur_id' => $request->livreur_id,
                'date_transport' => $request->date_transport,
                'date_livraison' => $request->date_transport,
                'lieu_depart' => $premierLot->site_production,
                'site_destination' => $request->site_destination,
                'type_matiere' => $request->type_produit,
                'quantite_a_livrer' => $request->quantite_a_livrer,
                'frais_transport' => $request->frais_transport ?? 0, 
                'type_transport' => $request->type_transport ?? null, 
                'ristourne_regionale' => $request->ristourne_regionale ?? 0,
                'ristourne_communale' => $request->ristourne_communale ?? 0,
                'observations' => $request->observations ?? null,
                'statut' => 'livre',
                'created_by' => $user->id
            ]);

            // Déduire du solde utilisateur
            if ($montantTotal > 0) {
                $soldeAvant = $soldeUser->solde;
                $soldeUser->solde -= $montantTotal;
                $soldeUser->save();
                
                // Journaliser
                Log::info('Frais transport déduits du solde lors de la création - Transport ID: ' . $transport->id . 
                         ', Utilisateur ID: ' . $user->id . 
                         ', Montant: ' . $montantTotal . 
                         ', Solde avant: ' . $soldeAvant . 
                         ', Solde après: ' . $soldeUser->solde);
                
                // Mettre à jour les observations
                $transport->observations .= " | Frais déduits du solde: " . number_format($montantTotal, 2) . " MGA" .
                                         " (Transport: " . ($request->frais_transport ?? 0) . 
                                         ", Rist. régionale: " . ($request->ristourne_regionale ?? 0) . 
                                         ", Rist. communale: " . ($request->ristourne_communale ?? 0) . ")";
                $transport->save();
            }

            // Ajouter des informations sur la répartition dans les observations
            if (count($lotsUtilises) > 1) {
                $transport->observations .= " (Réparti sur " . count($lotsUtilises) . " lots)";
                $transport->save();
            }

            DB::commit();

            // Charger les relations
            $transport->load(['livreur', 'vendeur', 'stock']);

            return response()->json([
                'success' => true,
                'message' => 'Transport créé et marqué comme livré avec succès',
                'data' => [
                    'transport' => $transport,
                    'quantite_livree' => $request->quantite_a_livrer,
                    'type_produit' => $request->type_produit,
                    'frais_decomptes' => $montantTotal > 0 ? [
                        'total_debite' => $montantTotal,
                        'detail' => [
                            'frais_transport' => $request->frais_transport ?? 0,
                            'ristourne_regionale' => $request->ristourne_regionale ?? 0,
                            'ristourne_communale' => $request->ristourne_communale ?? 0
                        ],
                        'solde_utilisateur' => [
                            'avant' => $soldeAvant,
                            'apres' => $soldeUser->solde,
                            'difference' => -$montantTotal
                        ]
                    ] : null,
                    'repartition_stock' => [
                        'nombre_lots_utilises' => count($lotsUtilises),
                        'lots' => $lotsUtilises
                    ]
                ],
                'distilleur_info' => [
                    'id' => $user->id,
                    'nom_complet' => $user->nom . ' ' . $user->prenom,
                    'site_collecte' => $user->siteCollecte->Nom ?? 'Non défini'
                ]
            ]);

        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Erreur lors de la création du transport (transaction): ' . $e->getMessage());
            throw $e;
        }

    } catch (\Exception $e) {
        Log::error('Erreur création transport: ' . $e->getMessage());
        return response()->json([
            'success' => false,
            'message' => 'Erreur lors de la création du transport',
            'error' => env('APP_DEBUG') ? $e->getMessage() : null
        ], 500);
    }
} 
    public function getMesTransports(): JsonResponse
    {
        try {
            $user = Auth::user();
            
            if (!in_array($user->role, ['distilleur', 'admin'])) {
                return response()->json([
                    'success' => false,
                    'message' => 'Accès réservé aux distillateurs et administrateurs'
                ], 403);
            }

            $transports = Transport::whereHas('stock', function($query) use ($user) {
                    $query->where('distilleur_id', $user->id);
                })
                ->with(['livreur', 'vendeur'])
                ->orderBy('created_at', 'desc')
                ->get();

            // Calculer les statistiques
            $stats = [
                'total' => $transports->count(),
                'en_cours' => $transports->where('statut', 'en_cours')->count(),
                'livre' => $transports->where('statut', 'livre')->count(),
                'quantite_livree_totale' => $transports->sum('quantite_a_livrer'),
                'quantite_livree_livre' => $transports->where('statut', 'livre')->sum('quantite_a_livrer')
            ];

            return response()->json([
                'success' => true,
                'data' => $transports,
                'stats' => $stats,
                'distilleur_info' => [
                    'id' => $user->id,
                    'nom_complet' => $user->nom . ' ' . $user->prenom,
                    'site_collecte' => $user->siteCollecte->Nom ?? 'Non défini'
                ]
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Erreur lors de la récupération des transports',
                'error' => env('APP_DEBUG') ? $e->getMessage() : null
            ], 500);
        }
    }
    
    public function getStocksDisponiblesPourTransport(): JsonResponse
    {
        try {
            $user = Auth::user();
            
            if (!in_array($user->role, ['distilleur', 'admin'])) {
                return response()->json([
                    'success' => false,
                    'message' => 'Accès réservé aux distillateurs et administrateurs'
                ], 403);
            }

            // Récupérer et regrouper par type de produit - VERSION SIMPLIFIÉE
            $stocksRegroupes = Stock::where('distilleur_id', $user->id)
                ->where('quantite_disponible', '>', 0)
                ->where('statut', 'disponible')
                ->selectRaw('type_produit, SUM(quantite_disponible) as quantite_totale, COUNT(*) as nombre_lots')
                ->groupBy('type_produit')
                ->get()
                ->map(function ($item) {
                    return [
                        'type_produit' => $item->type_produit,
                        'quantite_totale_disponible' => (float) $item->quantite_totale,
                        'nombre_lots' => $item->nombre_lots,
                        'peut_creer_transport' => $item->quantite_totale > 0
                    ];
                })
                ->values();
            
            // Statistiques globales
            $stats = [
                'total_types_produits' => $stocksRegroupes->count(),
                'total_lots' => $stocksRegroupes->sum('nombre_lots'),
                'quantite_totale_disponible' => $stocksRegroupes->sum('quantite_totale_disponible')
            ];

            return response()->json([
                'success' => true,
                'data' => $stocksRegroupes,
                'stats' => $stats,
                'distilleur_info' => [
                    'id' => $user->id,
                    'nom_complet' => $user->nom . ' ' . $user->prenom,
                    'site_collecte' => $user->siteCollecte->Nom ?? 'Non défini'
                ]
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Erreur lors de la récupération des stocks disponibles pour transport',
                'error' => env('APP_DEBUG') ? $e->getMessage() : null
            ], 500);
        }
    }
}