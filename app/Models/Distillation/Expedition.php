<?php

namespace App\Models\Distillation;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class Expedition extends Model
{
    protected $fillable = [
        'fiche_livraison_id',
        'statut',
        'date_expedition',
        'date_reception',
        'quantite_expediee',
        'quantite_recue',
        'type_matiere',
        'lieu_depart',
        'observations'
    ];

    /**
     * Attributs pour suivre le traitement
     */
    protected $appends = ['est_traite_stock'];
    protected $traiteStock = false; // Flag pour éviter les traitements en double

    /**
     * Boot method pour ajouter automatiquement la quantité au stock agrégé
     */
    protected static function boot()
    {
        parent::boot();

        // Ajouter au stock agrégé quand l'expédition est réceptionnée
        static::updated(function ($expedition) {
            // Vérifier spécifiquement si le statut a changé vers "receptionne"
            if ($expedition->isDirty('statut') && 
                $expedition->statut === 'receptionne' && 
                $expedition->getOriginal('statut') !== 'receptionne') {
                
                Log::info('Expédition réceptionnée, ajout au StockADistiller agrégé - ID: ' . $expedition->id);
                $expedition->ajouterAuStockAgrege();
            }
            
            // Si le statut change depuis "receptionne" vers autre chose, retirer du stock
            if ($expedition->isDirty('statut') && 
                $expedition->getOriginal('statut') === 'receptionne' && 
                $expedition->statut !== 'receptionne') {
                
                Log::info('Expédition n\'est plus réceptionnée, retrait du StockADistiller agrégé - ID: ' . $expedition->id);
                $expedition->retirerDuStockAgrege();
            }
        });

        // Pour les expéditions déjà réceptionnées (migration)
        static::created(function ($expedition) {
            if ($expedition->estReceptionne() && !$expedition->estTraiteStock()) {
                Log::info('Expédition créée déjà réceptionnée, ajout au StockADistiller agrégé - ID: ' . $expedition->id);
                $expedition->ajouterAuStockAgrege();
            }
        });

        // Supprimer du stock agrégé si l'expédition est supprimée
        static::deleted(function ($expedition) {
            if ($expedition->estReceptionne() && $expedition->estTraiteStock()) {
                Log::info('Expédition supprimée, retrait du StockADistiller agrégé - ID: ' . $expedition->id);
                $expedition->retirerDuStockAgrege();
            }
        });
    }

    /**
     * Vérifier si l'expédition a déjà été traitée pour le stock
     */
    public function estTraiteStock(): bool
    {
        // Vérifier dans les observations ou utiliser un flag
        if ($this->traiteStock) {
            return true;
        }
        
        // Vérifier dans les observations
        if (str_contains($this->observations ?? '', 'ajoutée au stock agrégé')) {
            return true;
        }
        
        // Vérifier si un stock agrégé existe déjà pour cette expédition
        $stock = $this->stockAgrege();
        if ($stock) {
            // Vérifier si cette expédition est déjà enregistrée dans l'historique du stock
            return $this->estEnregistreeDansStock($stock);
        }
        
        return false;
    }

    /**
     * Vérifier si l'expédition est déjà enregistrée dans le stock
     */
    private function estEnregistreeDansStock(StockADistiller $stock): bool
    {
        // Vérifier via l'historique du stock si disponible
        if (method_exists($stock, 'expeditions')) {
            return $stock->expeditions()->where('expedition_id', $this->id)->exists();
        }
        
        // Vérifier via une table de liaison si elle existe
        if (Schema::hasTable('expedition_stock_a_distiller')) {
            return DB::table('expedition_stock_a_distiller')
                ->where('expedition_id', $this->id)
                ->where('stock_a_distiller_id', $stock->id)
                ->exists();
        }
        
        return false;
    }

    /**
     * Ajouter la quantité au stock agrégé
     */
    public function ajouterAuStockAgrege(): void
    {
        try {
            // Éviter les traitements en double
            if ($this->estTraiteStock()) {
                Log::warning('Expédition déjà traitée pour le stock - ID: ' . $this->id);
                return;
            }
            
            // Vérifier que la fiche de livraison existe
            if (!$this->ficheLivraison) {
                Log::error('FicheLivraison non trouvée pour expédition ID: ' . $this->id);
                return;
            }

            // Vérifier que le distilleur existe
            if (!$this->ficheLivraison->distilleur) {
                Log::error('Distilleur non trouvé pour expédition ID: ' . $this->id);
                return;
            }

            // Récupérer la quantité reçue
            $quantiteRecue = $this->quantite_recue ?? $this->quantite_expediee;
            
            if ($quantiteRecue <= 0) {
                Log::warning('Quantité reçue nulle ou négative pour expédition ID: ' . $this->id);
                return;
            }

            // Vérifier d'abord si un stock existe déjà pour ce distilleur et type de matière
            $stockExistant = StockADistiller::where('distilleur_id', $this->ficheLivraison->distilleur_id)
                ->where('type_matiere', $this->type_matiere)
                ->first();

            if ($stockExistant) {
                // Mettre à jour le stock existant
                $stockExistant->quantite_initiale += $quantiteRecue;
                
                // Recalculer les taux moyens si nécessaire
                $this->mettreAJourTauxMoyens($stockExistant);
                
                // Mettre à jour le statut
                if ($stockExistant->quantite_initiale > 0 && $stockExistant->statut === 'epuise') {
                    $stockExistant->statut = 'disponible';
                }
                
                $stockExistant->save();
                $stockAgrege = $stockExistant;
                
                Log::info('Stock existant mis à jour - Stock ID: ' . $stockExistant->id . 
                         ', Nouvelle quantité: ' . $stockExistant->quantite_initiale);
            } else {
                // Créer un nouveau stock agrégé
                $stockAgrege = StockADistiller::ajouterDepuisExpedition($this);
            }

            // Marquer comme traité
            $this->traiteStock = true;
            $this->update([
                'observations' => trim(($this->observations ?? '') . ' - Quantité ajoutée au stock agrégé le ' . now()->format('Y-m-d H:i:s'))
            ]);

            // Enregistrer la liaison entre l'expédition et le stock
            $this->enregistrerLiaisonStock($stockAgrege);

            Log::info('Quantité ajoutée au stock agrégé - Expédition ID: ' . $this->id . 
                     ', Type: ' . $this->type_matiere . 
                     ', Quantité: ' . $quantiteRecue . 
                     ', Stock ID: ' . ($stockAgrege->id ?? 'N/A'));

        } catch (\Exception $e) {
            Log::error('Erreur ajout au stock agrégé: ' . $e->getMessage() . 
                      ' - Trace: ' . $e->getTraceAsString() . 
                      ' - Expédition ID: ' . $this->id);
        }
    }

    /**
     * Mettre à jour les taux moyens dans le stock
     */
    private function mettreAJourTauxMoyens(StockADistiller $stock): void
    {
        // Récupérer le stockpv pour les taux
        $stockpv = $this->ficheLivraison->stockpv ?? null;
        
        if ($stockpv && method_exists($stockpv, 'taux_humidite')) {
            // Calculer le nouveau taux moyen basé sur les quantités
            // Cette logique dépend de votre structure de données
            $nouveauTauxHumidite = $this->calculerTauxMoyen($stock, $stockpv);
            
            if ($nouveauTauxHumidite) {
                $stock->taux_humidite_moyen = $nouveauTauxHumidite;
            }
        }
    }

    /**
     * Calculer le taux moyen pondéré
     */
    private function calculerTauxMoyen(StockADistiller $stock, $nouveauStockpv): ?float
    {
        // Logique pour calculer le taux moyen pondéré
        // (ancienne quantité * ancien taux + nouvelle quantité * nouveau taux) / (ancienne quantité + nouvelle quantité)
        
        $ancienneQuantite = $stock->quantite_initiale - ($this->quantite_recue ?? $this->quantite_expediee);
        $nouvelleQuantite = $this->quantite_recue ?? $this->quantite_expediee;
        $ancienTaux = $stock->taux_humidite_moyen ?? 0;
        $nouveauTaux = $nouveauStockpv->taux_humidite ?? 0;
        
        if (($ancienneQuantite + $nouvelleQuantite) > 0) {
            return (($ancienneQuantite * $ancienTaux) + ($nouvelleQuantite * $nouveauTaux)) 
                   / ($ancienneQuantite + $nouvelleQuantite);
        }
        
        return null;
    }

    /**
     * Enregistrer la liaison entre l'expédition et le stock
     */
    private function enregistrerLiaisonStock(StockADistiller $stock): void
    {
        try {
            // Méthode 1: Via une table pivot si elle existe
            if (Schema::hasTable('expedition_stock_a_distiller')) {
                DB::table('expedition_stock_a_distiller')->updateOrInsert([
                    'expedition_id' => $this->id,
                    'stock_a_distiller_id' => $stock->id
                ], [
                    'quantite_ajoutee' => $this->quantite_recue ?? $this->quantite_expediee,
                    'created_at' => now(),
                    'updated_at' => now()
                ]);
            }
            
            // Méthode 2: Via un champ dans le stock (si vous avez un champ expedition_ids)
            elseif (Schema::hasColumn('stock_a_distillers', 'expedition_ids')) {
                $expeditionIds = json_decode($stock->expedition_ids ?? '[]', true);
                if (!in_array($this->id, $expeditionIds)) {
                    $expeditionIds[] = $this->id;
                    $stock->expedition_ids = json_encode($expeditionIds);
                    $stock->save();
                }
            }
            
        } catch (\Exception $e) {
            Log::warning('Impossible d\'enregistrer la liaison stock-expédition: ' . $e->getMessage());
        }
    }

    /**
     * Retirer la quantité du stock agrégé (pour suppression ou annulation)
     */
    public function retirerDuStockAgrege(): void
    {
        try {
            // Vérifier que la fiche de livraison existe
            if (!$this->ficheLivraison) {
                Log::error('FicheLivraison non trouvée pour expédition ID: ' . $this->id);
                return;
            }

            // Récupérer la quantité reçue
            $quantiteRecue = $this->quantite_recue ?? $this->quantite_expediee;
            
            if ($quantiteRecue <= 0) {
                return;
            }

            // Chercher le stock agrégé pour ce type de matière
            $stock = StockADistiller::where('distilleur_id', $this->ficheLivraison->distilleur_id)
                ->where('type_matiere', $this->type_matiere)
                ->first();
            
            if (!$stock) {
                Log::warning('Stock agrégé non trouvé pour retrait - Distilleur: ' . 
                           $this->ficheLivraison->distilleur_id . ', Type: ' . $this->type_matiere);
                return;
            }

            // IMPORTANT: Vérifier combien a été réellement utilisé depuis ce stock
            $quantiteUtiliseeDepuisCetteExpedition = $this->getQuantiteUtiliseeDepuisExpedition($stock);
            $quantiteARetirer = min($quantiteRecue, $quantiteRecue - $quantiteUtiliseeDepuisCetteExpedition);
            
            if ($quantiteARetirer <= 0) {
                Log::info('Aucune quantité à retirer - toute la quantité a été utilisée - Expédition ID: ' . $this->id);
                // Supprimer seulement la liaison, pas la quantité
                $this->supprimerLiaisonStock($stock);
                return;
            }

            // Vérifier qu'il y a assez de quantité à retirer
            if ($stock->quantite_initiale < $quantiteARetirer) {
                Log::warning('Quantité insuffisante dans le stock pour retrait - Stock: ' . 
                           $stock->quantite_initiale . ', Demande: ' . $quantiteARetirer);
                $quantiteARetirer = $stock->quantite_initiale;
            }

            // Retirer la quantité
            $stock->quantite_initiale -= $quantiteARetirer;
            
            // Si la quantité devient négative, mettre à zéro
            if ($stock->quantite_initiale < 0) {
                $stock->quantite_initiale = 0;
            }
            
            // Mettre à jour le statut si nécessaire
            if ($stock->quantite_initiale <= 0) {
                $stock->statut = 'epuise';
            } elseif ($stock->statut === 'epuise' && $stock->quantite_initiale > 0) {
                $stock->statut = 'disponible';
            }
            
            $stock->save();
            
            // Supprimer la liaison
            $this->supprimerLiaisonStock($stock);
            
            // Marquer comme non traité
            $this->update([
                'observations' => str_replace(' - Quantité ajoutée au stock agrégé', '', $this->observations ?? '')
            ]);
            
            Log::info('Quantité retirée du stock agrégé - Expédition ID: ' . $this->id . 
                     ', Type: ' . $this->type_matiere . 
                     ', Quantité retirée: ' . $quantiteARetirer .
                     ', Quantité totale expédition: ' . $quantiteRecue .
                     ', Stock ID: ' . $stock->id . 
                     ', Nouvelle quantité: ' . $stock->quantite_initiale);

        } catch (\Exception $e) {
            Log::error('Erreur retrait du stock agrégé: ' . $e->getMessage() . 
                      ' - Trace: ' . $e->getTraceAsString() . 
                      ' - Expédition ID: ' . $this->id);
        }
    }

    /**
     * Obtenir la quantité utilisée depuis cette expédition
     */
    private function getQuantiteUtiliseeDepuisExpedition(StockADistiller $stock): float
    {
        // Cette méthode doit être adaptée à votre logique métier
        // Elle devrait vérifier combien de cette expédition a déjà été utilisée pour la distillation
        
        // Exemple: Vérifier dans les distillations liées à ce stock
        if (method_exists($stock, 'distillations')) {
            $quantiteUtilisee = $stock->distillations()
                ->where('source_type', 'expedition')
                ->where('source_id', $this->id)
                ->sum('quantite_matiere_premiere');
                
            return (float) $quantiteUtilisee;
        }
        
        return 0;
    }

    /**
     * Supprimer la liaison avec le stock
     */
    private function supprimerLiaisonStock(StockADistiller $stock): void
    {
        try {
            if (Schema::hasTable('expedition_stock_a_distiller')) {
                DB::table('expedition_stock_a_distiller')
                    ->where('expedition_id', $this->id)
                    ->where('stock_a_distiller_id', $stock->id)
                    ->delete();
            }
            
            if (Schema::hasColumn('stock_a_distillers', 'expedition_ids')) {
                $expeditionIds = json_decode($stock->expedition_ids ?? '[]', true);
                $key = array_search($this->id, $expeditionIds);
                if ($key !== false) {
                    unset($expeditionIds[$key]);
                    $stock->expedition_ids = json_encode(array_values($expeditionIds));
                    $stock->save();
                }
            }
            
        } catch (\Exception $e) {
            Log::warning('Erreur suppression liaison stock: ' . $e->getMessage());
        }
    }

    /**
     * Accessor pour est_traite_stock
     */
    public function getEstTraiteStockAttribute(): bool
    {
        return $this->estTraiteStock();
    }

    // ... [Le reste du code reste inchangé] ...

    /**
     * Obtenir le stock agrégé correspondant à cette expédition
     */
    public function stockAgrege()
    {
        if (!$this->ficheLivraison) {
            return null;
        }

        return StockADistiller::where('distilleur_id', $this->ficheLivraison->distilleur_id)
            ->where('type_matiere', $this->type_matiere)
            ->first();
    }

    /**
     * Vérifier si la quantité est disponible dans le stock agrégé
     */
    public function quantiteDisponibleDansStock(): float
    {
        $stock = $this->stockAgrege();
        
        if (!$stock) {
            return 0;
        }
        
        return $stock->quantite_restante;
    }

    /**
     * Obtenir les informations du stock agrégé formatées
     */
    public function getInfoStockAgregeAttribute(): array
    {
        $stock = $this->stockAgrege();
        
        if (!$stock) {
            return [
                'disponible' => false,
                'quantite_restante' => 0,
                'statut' => 'non_trouve',
                'est_traite' => $this->estTraiteStock()
            ];
        }
        
        return [
            'disponible' => $stock->estDisponible(),
            'quantite_restante' => $stock->quantite_restante,
            'quantite_initiale' => $stock->quantite_initiale,
            'quantite_utilisee' => $stock->quantite_utilisee,
            'statut' => $stock->statut,
            'taux_humidite_moyen' => $stock->taux_humidite_moyen,
            'taux_dessiccation_moyen' => $stock->taux_dessiccation_moyen,
            'stock_id' => $stock->id,
            'est_traite' => $this->estTraiteStock(),
            'quantite_expedition' => $this->quantite_recue ?? $this->quantite_expediee
        ];
    }

    /**
     * Relation avec la fiche de livraison
     */
    public function ficheLivraison(): BelongsTo
    {
        return $this->belongsTo(\App\Models\MatierePremiere\FicheLivraison::class, 'fiche_livraison_id');
    }

    /**
     * Relation avec le stock à distiller (ancienne relation - conservée pour compatibilité)
     */
    public function stockADistiller(): HasOne
    {
        return $this->hasOne(StockADistiller::class);
    }

    /**
     * Relation avec le stock agrégé
     */
    public function stockAgregeRelation()
    {
        if (!$this->ficheLivraison) {
            return null;
        }

        return $this->hasOne(StockADistiller::class, 'type_matiere', 'type_matiere')
            ->where('distilleur_id', $this->ficheLivraison->distilleur_id);
    }

    /**
     * Vérifier si l'expédition est en attente
     */
    public function estEnAttente(): bool
    {
        return $this->statut === 'en_attente';
    }

    /**
     * Vérifier si l'expédition est réceptionnée
     */
    public function estReceptionne(): bool
    {
        return $this->statut === 'receptionne';
    }



    /**
     * Marquer comme réceptionné (avec mise à jour du stock agrégé)
     */
    public function marquerCommeReceptionne(float $quantiteRecue = null): bool
    {
        try {
            // Mettre à jour l'expédition
            $this->update([
                'statut' => 'receptionne',
                'date_reception' => now()->format('Y-m-d'),
                'quantite_recue' => $quantiteRecue ?? $this->quantite_expediee
            ]);

            // Le boot() method s'occupera d'ajouter au stock agrégé
            return true;

        } catch (\Exception $e) {
            Log::error('Erreur marquage réception expédition: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Annuler la réception (retirer du stock agrégé)
     */
    public function annulerReception(): bool
    {
        try {
            // Vérifier que l'expédition est réceptionnée
            if (!$this->estReceptionne()) {
                return false;
            }

            // Retirer du stock agrégé
            $this->retirerDuStockAgrege();

            // Revenir à en_attente
            $this->update([
                'statut' => 'en_attente',
                'date_reception' => null,
                'quantite_recue' => null
            ]);

            return true;

        } catch (\Exception $e) {
            Log::error('Erreur annulation réception expédition: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Obtenir l'historique des ajouts au stock
     */
    public function getHistoriqueStockAttribute(): array
    {
        $historique = [];
        
        // Information de base
        $historique[] = [
            'date' => $this->date_reception ?? $this->created_at,
            'type' => 'ajout',
            'quantite' => $this->quantite_recue ?? $this->quantite_expediee,
            'type_matiere' => $this->type_matiere,
            'source' => 'expedition',
            'source_id' => $this->id,
            'fiche_livraison_id' => $this->fiche_livraison_id,
            'livreur' => $this->ficheLivraison->livreur->nom_complet ?? 'Non défini'
        ];

        // Si on a un stock agrégé, ajouter son état actuel
        $stock = $this->stockAgrege();
        if ($stock) {
            $historique[] = [
                'date' => now(),
                'type' => 'etat_stock',
                'quantite_initiale' => $stock->quantite_initiale,
                'quantite_utilisee' => $stock->quantite_utilisee,
                'quantite_restante' => $stock->quantite_restante,
                'statut' => $stock->statut
            ];
        }

        return $historique;
    }

    /**
     * Accessor pour les informations complètes
     */
    public function getInformationsCompletesAttribute(): array
    {
        return [
            'expedition' => [
                'id' => $this->id,
                'type_matiere' => $this->type_matiere,
                'quantite_expediee' => $this->quantite_expediee,
                'quantite_recue' => $this->quantite_recue,
                'date_expedition' => $this->date_expedition,
                'date_reception' => $this->date_reception,
                'statut' => $this->statut,
                'lieu_depart' => $this->lieu_depart,
                'est_traite_stock' => $this->est_traite_stock
            ],
            'fiche_livraison' => $this->ficheLivraison ? [
                'id' => $this->ficheLivraison->id,
                'distilleur' => [
                    'id' => $this->ficheLivraison->distilleur_id,
                    'nom_complet' => $this->ficheLivraison->distilleur->nom_complet ?? 'Non défini'
                ],
                'livreur' => [
                    'id' => $this->ficheLivraison->livreur_id,
                    'nom_complet' => $this->ficheLivraison->livreur->nom_complet ?? 'Non défini'
                ],
                'date_livraison' => $this->ficheLivraison->date_livraison
            ] : null,
            'stock_agrege' => $this->info_stock_agrege,
            'peut_distiller' => $this->info_stock_agrege['disponible'] && 
                               $this->info_stock_agrege['quantite_restante'] > 0
        ];
    }
}