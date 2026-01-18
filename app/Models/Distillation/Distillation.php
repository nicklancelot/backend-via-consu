<?php

namespace App\Models\Distillation;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class Distillation extends Model
{
    protected $table = 'distillations';
    
    protected $fillable = [
        // Référence au stock à distiller (optionnel maintenant)
        'stock_a_distiller_id',
        
        // Données du stock (copiées)
        'numero_pv',
        'type_matiere_premiere',
        'quantite_recue',
        'taux_humidite',
        'taux_dessiccation',
        
        // Informations de la distillation
        'statut',
        'id_ambalic',
        'date_debut',
        'date_fin',
        'usine',
        'duree_distillation',
        'poids_distiller', 
        'prix_unitaire',
        'prix_total',
        
        // Coûts
        'quantite_bois_chauffage',
        'prix_bois_chauffage',
        'quantite_carburant',
        'prix_carburant',
        'nombre_ouvriers',
        'heures_travail_par_ouvrier',
        'prix_main_oeuvre',
        
        // Résultats
        'reference',
        'matiere',
        'site',
        'quantite_traitee',
        'type_he',
        'quantite_resultat',
        'observations',
        
        // Durées calculées
        'duree_calculee_heures',
        'duree_calculee_jours',
        'nom_distillateur',
        
        // Qui a créé
        'created_by'
    ];
    
    protected $dates = [
        'date_debut',
        'date_fin',
        'created_at',
        'updated_at'
    ];
    
    protected $casts = [
        'date_debut' => 'datetime',
        'date_fin' => 'datetime',
    ];
    
    /**
     * Créer une nouvelle distillation
     */
    public static function creerNouvelle(array $donnees, StockADistiller $stock): self
    {
        DB::beginTransaction();
        
        try {
            // Réserver la quantité dans le stock
            if (!$stock->reserverPourDistillation($donnees['poids_distiller'])) {
                throw new \Exception('Quantité insuffisante dans le stock');
            }
            
            // Calculer le prix total automatiquement
            $prixTotal = isset($donnees['prix_unitaire']) && isset($donnees['poids_distiller']) 
                ? $donnees['prix_unitaire'] * $donnees['poids_distiller']
                : null;
            
            // NOUVEAU CALCUL : nombre_ouvriers × prix_main_oeuvre
            $coutMainOeuvre = isset($donnees['nombre_ouvriers']) && isset($donnees['prix_main_oeuvre'])
                ? $donnees['nombre_ouvriers'] * $donnees['prix_main_oeuvre']
                : null;
            
            // Créer la distillation
            $distillation = self::create([
                'type_matiere_premiere' => $stock->type_matiere,
                'poids_distiller' => $donnees['poids_distiller'],
                'prix_unitaire' => $donnees['prix_unitaire'] ?? null,
                'prix_total' => $prixTotal,
                'statut' => 'en_cours',
                'id_ambalic' => $donnees['id_ambalic'],
                'date_debut' => $donnees['date_debut'],
                'usine' => $donnees['usine'],
                'duree_distillation' => $donnees['duree_distillation'],
                'quantite_bois_chauffage' => $donnees['quantite_bois_chauffage'],
                'prix_bois_chauffage' => $donnees['prix_bois_chauffage'],
                'quantite_carburant' => $donnees['quantite_carburant'],
                'prix_carburant' => $donnees['prix_carburant'],
                'nombre_ouvriers' => $donnees['nombre_ouvriers'],
                // SUPPRIMÉ: heures_travail_par_ouvrier
                'prix_main_oeuvre' => $coutMainOeuvre, // Nouveau calcul
                'created_by' => $donnees['created_by'],
                'observations' => 'Démarrée avec ' . $donnees['poids_distiller'] . ' kg de ' . $stock->type_matiere
            ]);
            
            DB::commit();
            return $distillation;
            
        } catch (\Exception $e) {
            DB::rollBack();
            throw $e;
        }
    } 
    /**
     * Boot method
     */
       protected static function boot()
    {
        parent::boot();

        // Calcul automatique du prix total
        static::saving(function ($distillation) {
            $distillation->calculerPrixTotal();
            $distillation->calculerCoutMainOeuvre(); // Nouveau calcul
            
            // Calculer la durée si la distillation est terminée
            if ($distillation->estTerminee() || $distillation->estPayee()) {
                $distillation->calculerDuree();
            }
        });

        // Créer automatiquement un stock pour les statuts "termine" et "paye"
        static::updated(function ($distillation) {
            if ($distillation->wasChanged('statut') && ($distillation->estTerminee() || $distillation->estPayee())) {
                $distillation->creerStockProduitFini();
            }
        });
    }
    /**
     * Synchroniser les données depuis le StockADistiller
     */
    public function syncFromStockADistiller(): void
    {
        if ($this->stockADistiller && $this->estEnAttente()) {
            $this->update([
                'numero_pv' => $this->stockADistiller->numero_pv_reference,
                'type_matiere_premiere' => $this->stockADistiller->type_matiere,
                'quantite_recue' => $this->stockADistiller->quantite_restante,
                'taux_humidite' => $this->stockADistiller->taux_humidite_moyen,
                'taux_dessiccation' => $this->stockADistiller->taux_dessiccation_moyen,
                'observations' => 'Distillation créée depuis stock agrégé: ' . $this->stockADistiller->type_matiere
            ]);
        }
    }

    /**
     * Calculer le prix total
     */
    public function calculerPrixTotal(): void
    {
        if ($this->poids_distiller && $this->prix_unitaire) {
            $this->prix_total = $this->poids_distiller * $this->prix_unitaire;
        }
    }


        /**
     * Calculer le coût total de la main d'œuvre
     */
    public function calculerCoutMainOeuvre(): void
    {
        if ($this->nombre_ouvriers && $this->prix_main_oeuvre) {
            // nombre_ouvriers × prix_main_oeuvre
            $this->attributes['prix_main_oeuvre'] = $this->nombre_ouvriers * $this->prix_main_oeuvre;
        }
    }

    /**
     * Calculer la durée de distillation automatiquement
     */
    public function calculerDuree(): void
    {
        if ($this->date_debut && $this->date_fin) {
            $dateDebut = Carbon::parse($this->date_debut);
            $dateFin = Carbon::parse($this->date_fin);
            
            // Calculer la différence en heures
            $dureeHeures = $dateDebut->diffInHours($dateFin);
            $this->duree_calculee_heures = $dureeHeures;
            
            // Calculer la différence en jours
            $dureeJours = $dateDebut->diffInDays($dateFin);
            $this->duree_calculee_jours = $dureeJours;
        }
    }

    /**
     * Créer un stock de produit fini
     */
    public function creerStockProduitFini(): void
    {
        try {
            // Vérifier qu'un stock n'existe pas déjà via la relation
            if ($this->stock) {
                return;
            }

            // Vérifier qu'un stock n'existe pas déjà directement dans la base
            $stockExistant = Stock::where('distillation_id', $this->id)->first();
            if ($stockExistant) {
                return;
            }

            // Vérifier que la distillation a une quantité de résultat
            if (!$this->quantite_resultat || $this->quantite_resultat <= 0) {
                return;
            }

            // Créer le stock
            Stock::creerDepuisDistillation($this);

        } catch (\Exception $e) {
            \Log::error('Erreur création stock produit fini: ' . $e->getMessage());
        }
    }

    /**
     * Relation avec le stock à distiller
     */
    public function stockADistiller(): BelongsTo
    {
        return $this->belongsTo(StockADistiller::class, 'stock_a_distiller_id');
    }

    /**
     * Relation avec le stock de produit fini
     */
    public function stock(): HasOne
    {
        return $this->hasOne(Stock::class);
    }

    /**
     * Relation avec les transports
     */
    public function transport(): HasOne
    {
        return $this->hasOne(Transport::class, 'distillation_id');
    }
    
    public function transports(): HasMany
    {
        return $this->hasMany(Transport::class, 'distillation_id');
    }

    public function expedition(): BelongsTo
    {
        return $this->belongsTo(Expedition::class, 'stock_a_distiller_id', 'id');
    }

    /**
     * Relation avec l'utilisateur créateur
     */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(\App\Models\Utilisateur::class, 'created_by');
    }

    /**
     * Démarrer la distillation
     */
    public function demarrer(array $donneesDemarrage): self
    {
        $this->update(array_merge($donneesDemarrage, [
            'statut' => 'en_cours'
        ]));

        return $this;
    }

    /**
     * Terminer la distillation
     */
    public function terminer(array $donnees): bool
    {
        DB::beginTransaction();
        
        try {
            $this->update([
                'statut' => 'termine',
                'date_fin' => $donnees['date_fin'],
                'quantite_traitee' => $donnees['quantite_traitee'],
                'type_he' => $donnees['type_he'],
                'quantite_resultat' => $donnees['quantite_resultat'],
                'reference' => $donnees['reference'] ?? null,
                'matiere' => $donnees['matiere'] ?? null,
                'site' => $donnees['site'] ?? null,
                'nom_distillateur' => $donnees['nom_distillateur'] ?? null,
                'observations' => $donnees['observations'] ?? $this->observations
            ]);
            
            // Calculer la durée automatiquement
            $this->calculerDuree();
            $this->save();
            
            DB::commit();
            return true;
            
        } catch (\Exception $e) {
            DB::rollBack();
            throw $e;
        }
    }
    

    /**
     * Vérifier si la distillation est en attente
     */
    public function estEnAttente(): bool
    {
        return $this->statut === 'en_attente';
    }

    /**
     * Vérifier si la distillation est en cours
     */
    public function estEnCours(): bool
    {
        return $this->statut === 'en_cours';
    }

    /**
     * Vérifier si la distillation est terminée
     */
    public function estTerminee(): bool
    {
        return $this->statut === 'termine';
    }

    /**
     * Vérifier si la distillation est payée
     */
    public function estPayee(): bool
    {
        return $this->statut === 'paye';
    }

    /**
     * Accessor pour obtenir la quantité utilisée (alias de poids_distiller)
     */
    public function getQuantiteUtiliseeAttribute(): float
    {
        return (float) $this->poids_distiller;
    }

    /**
     * Calculer le rendement
     */
    public function getRendementAttribute(): float
    {
        if ($this->quantite_traitee > 0 && $this->quantite_resultat > 0) {
            return ($this->quantite_resultat / $this->quantite_traitee) * 100;
        }
        return 0;
    }

    /**
     * Formater le rendement
     */
    public function getRendementFormateAttribute(): string
    {
        return number_format($this->rendement, 2) . ' %';
    }

    /**
     * Calculer la durée réelle entre date_debut et date_fin
     */
    public function getDureeReelleAttribute(): ?float
    {
        if ($this->duree_calculee_heures !== null) {
            return $this->duree_calculee_heures;
        }
        
        if ($this->date_debut && $this->date_fin) {
            $dateDebut = Carbon::parse($this->date_debut);
            $dateFin = Carbon::parse($this->date_fin);
            
            // Calculer la différence en heures
            return $dateDebut->diffInHours($dateFin);
        }
        
        return null;
    }

    /**
     * Formater la durée réelle en heures ou jours selon la durée
     */
    public function getDureeReelleFormateAttribute(): string
    {
        if ($this->duree_reelle !== null) {
            if ($this->duree_reelle < 24) {
                return number_format($this->duree_reelle, 1) . ' heures';
            } else {
                $jours = floor($this->duree_reelle / 24);
                $heures = $this->duree_reelle % 24;
                if ($heures > 0) {
                    return $jours . ' jour(s) et ' . number_format($heures, 1) . ' heure(s)';
                }
                return $jours . ' jour(s)';
            }
        }
        
        return 'Non disponible';
    }

    /**
     * Comparer la durée estimée (duree_distillation en jours) avec la durée réelle
     */
    public function getDifferenceDureeAttribute(): ?float
    {
        if ($this->duree_distillation && $this->duree_reelle !== null) {
            // Convertir la durée estimée (jours) en heures pour comparaison
            $dureeEstimeeHeures = $this->duree_distillation * 24;
            return $this->duree_reelle - $dureeEstimeeHeures;
        }
        
        return null;
    }

    /**
     * Formater la différence de durée
     */
    public function getDifferenceDureeFormateAttribute(): string
    {
        if ($this->difference_duree !== null) {
            $differenceHeures = abs($this->difference_duree);
            
            if ($differenceHeures < 24) {
                $texte = number_format($differenceHeures, 1) . ' heure(s)';
            } else {
                $jours = floor($differenceHeures / 24);
                $heures = $differenceHeures % 24;
                $texte = $jours . ' jour(s)';
                if ($heures > 0) {
                    $texte .= ' et ' . number_format($heures, 1) . ' heure(s)';
                }
            }
            
            if ($this->difference_duree > 0) {
                return '+' . $texte . ' (plus long)';
            } elseif ($this->difference_duree < 0) {
                return '-' . $texte . ' (plus court)';
            } else {
                return 'Délai respecté';
            }
        }
        
        return 'Non calculable';
    }

    /**
     * Calculer le nombre total d'heures de travail
     */
    public function getHeuresTravailTotalesAttribute(): float
    {
        // Retourne le nombre d'ouvriers directement
        return (float) $this->nombre_ouvriers;
    }

    /**
     * Formater les heures totales de travail
     */
    public function getHeuresTravailTotalesFormateAttribute(): string
    {
        return number_format($this->heures_travail_totales, 0) . ' ouvrier(s)';
    }

    /**
     * Calculer le coût total du bois de chauffage
     */
    public function getCoutBoisChauffageAttribute(): float
    {
        if ($this->quantite_bois_chauffage && $this->prix_bois_chauffage) {
            return $this->quantite_bois_chauffage * $this->prix_bois_chauffage;
        }
        return 0;
    }

    /**
     * Formater le coût du bois de chauffage
     */
    public function getCoutBoisChauffageFormateAttribute(): string
    {
        return number_format($this->cout_bois_chauffage, 2) . ' MGA';
    }

    /**
     * Calculer le coût total du carburant
     */
    public function getCoutCarburantAttribute(): float
    {
        if ($this->quantite_carburant && $this->prix_carburant) {
            return $this->quantite_carburant * $this->prix_carburant;
        }
        return 0;
    }

    /**
     * Formater le coût du carburant
     */
    public function getCoutCarburantFormateAttribute(): string
    {
        return number_format($this->cout_carburant, 2) . ' MGA';
    }

    /**
     * Calculer le coût total de la main d'œuvre
     */
    public function getCoutMainOeuvreAttribute(): float
    {
        // Si le prix total est déjà calculé et sauvegardé
        if ($this->prix_main_oeuvre) {
            return $this->prix_main_oeuvre;
        }
        
        return 0;
    }

    /**
     * Formater le coût de la main d'œuvre
     */
    public function getCoutMainOeuvreFormateAttribute(): string
    {
        return number_format($this->cout_main_oeuvre, 2) . ' MGA';
    }

    /**
     * Calculer le coût horaire moyen par ouvrier
     */
  public function getCoutHoraireMoyenAttribute(): ?float
    {
        // Le coût horaire n'est plus calculable avec la nouvelle logique
        return null;
    }

    /**
     * Formater le coût horaire moyen
     */
    public function getCoutHoraireMoyenFormateAttribute(): string
    {
        if ($this->cout_main_oeuvre > 0 && $this->nombre_ouvriers > 0) {
            // Coût par ouvrier
            $coutParOuvrier = $this->cout_main_oeuvre / $this->nombre_ouvriers;
            return number_format($coutParOuvrier, 2) . ' MGA/ouvrier';
        }
        return 'Non calculable';
    }

    /**
     * Calculer le coût par heure de travail
     */
    public function getCoutParHeureTravailAttribute(): ?float
    {
        // N'est plus calculable sans heures de travail
        return null;
    }
    /**
     * Formater le coût par heure de travail
     */
    public function getCoutParHeureTravailFormateAttribute(): string
    {
        // Remplacé par coût par ouvrier
        if ($this->cout_main_oeuvre > 0 && $this->nombre_ouvriers > 0) {
            $coutParOuvrier = $this->cout_main_oeuvre / $this->nombre_ouvriers;
            return number_format($coutParOuvrier, 2) . ' MGA/ouvrier';
        }
        return 'Non calculable';
    }

    /**
     * Calculer le coût total de la distillation
     */
    public function getCoutTotalDistillationAttribute(): float
    {
        return $this->cout_bois_chauffage + $this->cout_carburant + $this->cout_main_oeuvre;
    }

    /**
     * Formater le coût total de la distillation
     */
    public function getCoutTotalDistillationFormateAttribute(): string
    {
        return number_format($this->cout_total_distillation, 2) . ' MGA';
    }

    /**
     * Calculer le coût par litre/kg d'HE produit
     */
    public function getCoutParProduitAttribute(): ?float
    {
        if ($this->quantite_resultat > 0 && $this->cout_total_distillation > 0) {
            return $this->cout_total_distillation / $this->quantite_resultat;
        }
        return null;
    }

    /**
     * Formater le coût par litre/kg d'HE produit
     */
    public function getCoutParProduitFormateAttribute(): string
    {
        if ($this->cout_par_produit !== null) {
            return number_format($this->cout_par_produit, 2) . ' MGA/L';
        }
        return 'Non calculable';
    }

    /**
     * Calculer la quantité déjà transportée
     */
    public function getQuantiteDejaTransporteeAttribute(): float
    {
        return $this->transports()->where('statut', 'en_cours')->sum('quantite_a_livrer');
    }

    /**
     * Calculer la quantité restante dans le stock de produit fini
     */
    public function getQuantiteRestanteAttribute(): float
    {
        if ($this->stock) {
            return $this->stock->quantite_disponible;
        }
        return 0;
    }

    /**
     * Obtenir le pourcentage d'utilisation du stock à distiller
     */
    public function getPourcentageUtiliseStockAttribute(): ?float
    {
        if ($this->poids_distiller > 0) {
            if ($this->stockADistiller) {
                $quantiteInitiale = $this->stockADistiller->getOriginal('quantite_recue');
                if ($quantiteInitiale > 0) {
                    return ($this->poids_distiller / $quantiteInitiale) * 100;
                }
            } elseif ($this->quantite_recue > 0) {
                return ($this->poids_distiller / $this->quantite_recue) * 100;
            }
        }
        return null;
    }

    /**
     * Scope pour les distillations en attente de démarrage
     */
    public function scopeEnAttente($query)
    {
        return $query->where('statut', 'en_attente');
    }

    /**
     * Scope pour les distillations payées
     */
    public function scopePayes($query)
    {
        return $query->where('statut', 'paye');
    }

    /**
     * Créer une distillation automatique pour un stock
     */
    public static function creerPourStock(StockADistiller $stock): self
    {
        return self::create([
            'type_matiere_premiere' => $stock->type_matiere,
            'numero_pv' => $stock->numero_pv_reference,
            'quantite_recue' => $stock->quantite_restante,
            'taux_humidite' => $stock->taux_humidite_moyen,
            'taux_dessiccation' => $stock->taux_dessiccation_moyen,
            'statut' => 'en_attente',
            'observations' => 'Distillation créée pour stock agrégé: ' . $stock->type_matiere,
            'created_by' => $stock->distilleur_id
        ]);
    }

        public function getNomResponsableAttribute(): ?string
    {
        if ($this->createdBy) {
            return $this->createdBy->nom . ' ' . $this->createdBy->prenom;
        }
        return null;
    }

    public function getResponsableIdAttribute(): ?int
    {
        return $this->created_by;
    }
}