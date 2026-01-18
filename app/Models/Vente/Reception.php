<?php

namespace App\Models\Vente;

use Illuminate\Database\Eloquent\Model;
use App\Models\TestHuille\HEFicheLivraison;
use App\Models\Distillation\Transport;
use App\Models\Utilisateur;

class Reception extends Model
{
    protected $fillable = [
        'fiche_livraison_id',
        'transport_id',
        'vendeur_id',
        'date_reception',
        'heure_reception',
        'statut',
        'observations',
        'quantite_recue',
        'lieu_reception',
        'type_livraison',
        'type_produit', // AJOUTÉ
        'date_receptionne',
        'restant' // quantité restante (nullable)
    ];

    /**
     * Déterminer automatiquement le type de livraison et le type de produit
     */
    protected static function boot()
    {
        parent::boot();

        static::creating(function ($reception) {
            if ($reception->fiche_livraison_id) {
                $reception->type_livraison = 'fiche_livraison';
                // Récupérer le type de produit depuis la fiche de livraison
                if ($fiche = HEFicheLivraison::find($reception->fiche_livraison_id)) {
                    $reception->type_produit = $fiche->type_produit;
                    // calculer le restant si possible
                    $total = $fiche->quantite_a_livrer ?? null;
                    $received = $reception->quantite_recue ?? 0;
                    if ($total !== null) {
                        if (($reception->statut ?? null) === 'receptionne') {
                            // si déjà réceptionné, on conserve le total réceptionné
                            $reception->restant = $received;
                        } else {
                            $reception->restant = max(0, $total - $received);
                        }
                    }
                }
            } elseif ($reception->transport_id) {
                $reception->type_livraison = 'transport';
                // Récupérer le type de produit depuis le transport
                if ($transport = Transport::find($reception->transport_id)) {
                    $reception->type_produit = $transport->type_matiere;
                    // calculer le restant si possible
                    $total = $transport->quantite_a_livrer ?? null;
                    $received = $reception->quantite_recue ?? 0;
                    if ($total !== null) {
                        if (($reception->statut ?? null) === 'receptionne') {
                            $reception->restant = $received;
                        } else {
                            $reception->restant = max(0, $total - $received);
                        }
                    }
                }
            }
        });
    }

    /**
     * Relation avec la fiche de livraison HE
     */
    public function ficheLivraison()
    {
        return $this->belongsTo(HEFicheLivraison::class, 'fiche_livraison_id');
    }

    /**
     * Relation avec le transport
     */
    public function transport()
    {
        return $this->belongsTo(Transport::class, 'transport_id');
    }

    /**
     * Relation avec le vendeur
     */
    public function vendeur()
    {
        return $this->belongsTo(Utilisateur::class, 'vendeur_id');
    }

    /**
     * Obtenir la source (fiche ou transport)
     */
    public function source()
    {
        if ($this->fiche_livraison_id) {
            return $this->ficheLivraison;
        }
        return $this->transport;
    }

    /**
     * Vérifier si c'est une fiche de livraison
     */
    public function estFicheLivraison(): bool
    {
        return $this->type_livraison === 'fiche_livraison';
    }

    /**
     * Vérifier si c'est un transport
     */
    public function estTransport(): bool
    {
        return $this->type_livraison === 'transport';
    }

    /**
     * Vérifier si la réception est en attente
     */
    public function estEnAttente(): bool
    {
        return $this->statut === 'en attente';
    }

    /**
     * Vérifier si la réception est réceptionnée
     */
    public function estReceptionne(): bool
    {
        return $this->statut === 'receptionne';
    }

    /**
     * Marquer comme réceptionnée
     */
    public function marquerReceptionne(array $data = []): void
    {
        $this->update([
            'statut' => 'receptionne',
            'date_receptionne' => now(),
            'observations' => $data['observations'] ?? $this->observations,
            // Si l'appel fournit explicitement un restant, on l'utilise, sinon on considère le total réceptionné
            'restant' => $data['restant'] ?? $this->quantite_recue,
        ]);
    }

    /**
     * Scope pour les réceptions d'un type spécifique
     */
    public function scopeType($query, $type)
    {
        return $query->where('type_livraison', $type);
    }

    /**
     * Scope pour les réceptions en attente
     */
    public function scopeEnAttente($query)
    {
        return $query->where('statut', 'en attente');
    }

    /**
     * Scope pour les réceptions réceptionnées
     */
    public function scopeRecues($query)
    {
        return $query->where('statut', 'receptionne');
    }
}