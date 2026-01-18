<?php

namespace App\Models\Distillation;

use App\Models\Livreur;
use App\Models\Utilisateur;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\DB;

class Transport extends Model
{
    protected $fillable = [
        'stock_id',
        'vendeur_id',
        'livreur_id',
        'date_transport',
        'lieu_depart',
        'site_destination',
        'type_matiere',
        'quantite_a_livrer',
        'frais_transport', 
        'type_transport', 
        'ristourne_regionale',
        'ristourne_communale',
        'observations',
        'statut',
        'date_livraison',
        'created_by'
    ];

    public function stock(): BelongsTo
    {
        return $this->belongsTo(Stock::class);
    }

    public function livreur(): BelongsTo
    {
        return $this->belongsTo(Livreur::class);
    }

    public function vendeur(): BelongsTo
    {
        return $this->belongsTo(Utilisateur::class, 'vendeur_id');
    }

    public function createur(): BelongsTo
    {
        return $this->belongsTo(Utilisateur::class, 'created_by');
    }

    /**
     * Boot method pour gérer les événements
     */
    protected static function boot()
    {
        parent::boot();

        // Quand un transport est créé
        static::created(function ($transport) {
            try {
                // Toujours créer une réception "en attente" quand un transport est créé
                // Le statut sera mis à jour quand le transport sera livré
                $transport->creerReception();
                
                Log::info('Transport créé - ID: ' . $transport->id . 
                         ', Statut: ' . $transport->statut . 
                         ', Réception créée avec statut "en attente"');
            } catch (\Exception $e) {
                Log::error('Erreur lors de la création automatique de la réception: ' . $e->getMessage());
            }
        });

        // Quand un transport est marqué comme "livré"
        static::updated(function ($transport) {
            if ($transport->wasChanged('statut') && $transport->estLivre()) {
                try {
                    // Mettre à jour la réception existante de "en attente" à "receptionne"
                    $transport->mettreAJourReceptionLivre();
                    
                    Log::info('Transport marqué comme livré - ID: ' . $transport->id . 
                             ', Réception mise à jour de "en attente" à "receptionne"');
                } catch (\Exception $e) {
                    Log::error('Erreur lors de la mise à jour de la réception livrée: ' . $e->getMessage());
                }
            }
        });
    }

    /**
     * Créer une réception automatiquement avec statut "en attente"
     */
    public function creerReception(): void
    {
        try {
            DB::beginTransaction();
            
            // Vérifier qu'une réception n'existe pas déjà
            $receptionExistante = \App\Models\Vente\Reception::where('transport_id', $this->id)->first();
            
            if ($receptionExistante) {
                Log::info('Réception déjà existante pour le transport ID: ' . $this->id);
                DB::rollBack();
                return;
            }

            // Vérifier que le vendeur existe
            if (!$this->vendeur) {
                Log::warning('Vendeur non trouvé pour transport ID: ' . $this->id);
                DB::rollBack();
                return;
            }

            // Vérifier que le stock existe
            if (!$this->stock) {
                Log::warning('Stock non trouvé pour transport ID: ' . $this->id);
                DB::rollBack();
                return;
            }

            // MODIFICATION: Toujours créer avec statut "en attente"
            // Le statut passera à "receptionne" quand le transport sera livré
            $statutReception = 'en attente';
            
            // Date de réceptionnement seulement si le transport est livré
            $dateReceptionne = $this->estLivre() 
                ? ($this->date_livraison ?? now()->format('Y-m-d'))
                : null;

            // Créer la réception
            $reception = \App\Models\Vente\Reception::create([
                'transport_id' => $this->id,
                'vendeur_id' => $this->vendeur_id,
                'fiche_livraison_id' => null,
                'date_reception' => $this->date_transport,
                'heure_reception' => now()->format('H:i:s'),
                'statut' => $statutReception,
                'quantite_recue' => $this->quantite_a_livrer,
                'lieu_reception' => $this->site_destination,
                'type_livraison' => 'transport',
                'type_produit' => $this->type_matiere,
                'reference_transport' => 'TR-' . str_pad($this->id, 6, '0', STR_PAD_LEFT),
                'distilleur_id' => $this->stock->distilleur_id,
                'distillation_id' => $this->stock->distillation_id,
                'site_production' => $this->stock->site_production,
                'observations' => $this->genererObservationsReception(),
                'date_receptionne' => $dateReceptionne,
                'created_by' => $this->created_by
            ]);
            
            DB::commit();
            
            Log::info('Réception créée automatiquement - Transport ID: ' . $this->id . 
                     ', Réception ID: ' . $reception->id . 
                     ', Quantité: ' . $this->quantite_a_livrer . 
                     ', Statut: ' . $reception->statut);
            
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Erreur création automatique réception: ' . $e->getMessage() . 
                      ' - Trace: ' . $e->getTraceAsString());
        }
    }

    /**
     * Mettre à jour la réception quand le transport est marqué comme livré
     * MODIFICATION: De "en attente" à "receptionne"
     */
    public function mettreAJourReceptionLivre(): void
    {
        try {
            DB::beginTransaction();
            
            // Trouver la réception existante
            $reception = \App\Models\Vente\Reception::where('transport_id', $this->id)->first();
            
            if (!$reception) {
                Log::warning('Aucune réception trouvée pour transport ID: ' . $this->id . 
                           ' - Création d\'une nouvelle réception');
                // Créer une nouvelle réception si elle n'existe pas
                $this->creerReception();
                DB::commit();
                return;
            }

            // MODIFICATION: Passer de "en attente" à "receptionne"
            $reception->update([
                'statut' => 'receptionne',
                'date_receptionne' => $this->date_livraison ?? now()->format('Y-m-d'),
                'heure_reception' => now()->format('H:i:s'),
                'observations' => $this->genererObservationsReception(),
                'updated_at' => now()
            ]);
            
            DB::commit();
            
            Log::info('Réception mise à jour de "en attente" à "receptionne" - Transport ID: ' . $this->id . 
                     ', Réception ID: ' . $reception->id);
            
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Erreur mise à jour réception livrée: ' . $e->getMessage());
        }
    }

    /**
     * Générer des observations automatiques pour la réception
     */
    private function genererObservationsReception(): string
    {
        $observations = [];
        
        // Informations de base
        $observations[] = 'Transport ID: ' . $this->id;
        $observations[] = 'Type: ' . $this->type_matiere;
        $observations[] = 'Quantité: ' . $this->quantite_a_livrer . ' L';
        $observations[] = 'De: ' . $this->lieu_depart;
        $observations[] = 'Vers: ' . $this->site_destination;
        
        // Informations du vendeur
        if ($this->vendeur) {
            $observations[] = 'Vendeur: ' . $this->vendeur->nom . ' ' . $this->vendeur->prenom;
        }

        if ($this->type_transport) {
        $observations[] = 'Type transport: ' . $this->type_transport;
        }
        
        // Informations du livreur
        if ($this->livreur) {
            $observations[] = 'Livreur: ' . $this->livreur->nom . ' ' . $this->livreur->prenom;
            $observations[] = 'Véhicule: ' . $this->livreur->numero_vehicule;
        }
        
        // Date
        $observations[] = 'Date transport: ' . $this->date_transport;
        
        // Ristournes si existent
        if ($this->ristourne_regionale > 0) {
            $observations[] = 'Ristourne régionale: ' . $this->ristourne_regionale . ' MGA';
        }
        
        if ($this->ristourne_communale > 0) {
            $observations[] = 'Ristourne communale: ' . $this->ristourne_communale . ' MGA';
        }
        
        // Ajouter les observations manuelles si existent
        if (!empty($this->observations)) {
            $observations[] = 'Notes: ' . $this->observations;
        }
        
        // MODIFICATION: Statut du transport
        $observations[] = 'Statut transport: ' . $this->statut;
        $observations[] = 'Réception créée automatiquement le: ' . now()->format('Y-m-d H:i:s');
        
        // MODIFICATION: Ajouter une note sur le statut de la réception
        if ($this->estLivre()) {
            $observations[] = 'STATUT: Livré et receptionné';
        } else {
            $observations[] = 'STATUT: En attente de livraison';
        }
        
        return implode(' | ', $observations);
    }

    /**
     * Vérifier si une réception existe déjà
     */
    public function aReception(): bool
    {
        return \App\Models\Vente\Reception::where('transport_id', $this->id)->exists();
    }

    /**
     * Obtenir la réception associée
     */
    public function getReceptionAttribute()
    {
        return \App\Models\Vente\Reception::where('transport_id', $this->id)->first();
    }

    /**
     * Marquer comme livré (et mettre à jour la réception)
     */
    public function marquerLivre(string $observations = null): void
    {
        DB::transaction(function () use ($observations) {
            // Mettre à jour les observations si fournies
            if ($observations) {
                $this->observations = $observations;
            }
            
            // Sortir la quantité du stock
            if ($this->stock) {
                $this->stock->sortirQuantite($this->quantite_a_livrer);
            }
            
            // DÉDUIRE DU SOLDE UTILISATEUR - NOUVEAU CODE AJOUTÉ
            $this->deduireSoldeUtilisateur();
            
            // Mettre à jour le transport
            $this->update([
                'statut' => 'livre',
                'date_livraison' => now()->format('Y-m-d')
            ]);
        });
    }

       private function deduireSoldeUtilisateur(): void
    {
        try {
            // Calculer le montant total à déduire
            $montantTotal = $this->ristourne_regionale 
                          + $this->ristourne_communale 
                          + ($this->frais_transport ?? 0);
            
            if ($montantTotal <= 0) {
                return; // Rien à déduire
            }
            
            // Récupérer le solde de l'utilisateur créateur
            $soldeUser = \App\Models\SoldeUser::where('utilisateur_id', $this->created_by)->first();
            
            if (!$soldeUser) {
                Log::warning('Solde utilisateur non trouvé pour created_by: ' . $this->created_by);
                throw new \Exception('Compte solde introuvable pour l\'utilisateur');
            }
            
            // Vérifier si le solde est suffisant
            if ($soldeUser->solde < $montantTotal) {
                Log::warning('Solde insuffisant pour utilisateur: ' . $this->created_by . 
                           ', Solde actuel: ' . $soldeUser->solde . 
                           ', Montant à déduire: ' . $montantTotal);
                throw new \Exception('Solde insuffisant pour payer les frais de transport et ristournes');
            }
            
            // Déduire du solde
            $soldeAvant = $soldeUser->solde;
            $soldeUser->solde -= $montantTotal;
            $soldeUser->save();
            
            // Journaliser l'opération
            Log::info('Déduction solde utilisateur - Transport ID: ' . $this->id . 
                     ', Utilisateur ID: ' . $this->created_by . 
                     ', Montant déduit: ' . $montantTotal . 
                     ', Solde avant: ' . $soldeAvant . 
                     ', Solde après: ' . $soldeUser->solde . 
                     ', Détails: ristourne régionale=' . $this->ristourne_regionale . 
                     ', ristourne communale=' . $this->ristourne_communale . 
                     ', frais transport=' . ($this->frais_transport ?? 0));
            
            // Ajouter une note dans les observations
            $this->observations .= " | Frais déduits du solde: " . number_format($montantTotal, 2) . " MGA" .
                                 " (Rist. régionale: " . $this->ristourne_regionale . 
                                 ", Rist. communale: " . $this->ristourne_communale . 
                                 ", Frais transport: " . ($this->frais_transport ?? 0) . ")";
            
        } catch (\Exception $e) {
            Log::error('Erreur lors de la déduction du solde utilisateur: ' . $e->getMessage());
            throw $e; // Propager l'exception pour rollback de la transaction
        }
    }

    /**
     * Vérifier si le transport est en cours
     */
    public function estEnCours(): bool
    {
        return $this->statut === 'en_cours';
    }

    /**
     * Vérifier si le transport est livré
     */
    public function estLivre(): bool
    {
        return $this->statut === 'livre';
    }

    /**
     * Obtenir le nom complet du vendeur
     */
    public function getVendeurNomCompletAttribute(): string
    {
        return $this->vendeur->nom . ' ' . $this->vendeur->prenom;
    }

    /**
     * Obtenir le nom complet du livreur
     */
    public function getLivreurNomCompletAttribute(): string
    {
        return $this->livreur->nom . ' ' . $this->livreur->prenom;
    }
}