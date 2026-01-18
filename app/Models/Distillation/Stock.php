<?php

namespace App\Models\Distillation;

use App\Models\Utilisateur;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Stock extends Model
{
    protected $fillable = [
        'distillation_id',
        'distilleur_id',
        'type_produit',
        'reference',
        'matiere',
        'site_production',
        'quantite_initiale',
        'quantite_disponible',
        'quantite_reservee',
        'quantite_sortie',
        'date_entree',
        'date_production',
        'statut',
        'observations'
    ];

    protected $dates = [
        'date_entree',
        'date_production',
        'created_at',
        'updated_at'
    ];

    /**
     * Relation avec la distillation
     */
    public function distillation(): BelongsTo
    {
        return $this->belongsTo(Distillation::class);
    }

    /**
     * Relation avec le distilleur
     */
    public function distilleur(): BelongsTo
    {
        return $this->belongsTo(Utilisateur::class, 'distilleur_id');
    }

    /**
     * Relation avec les transports
     */
    public function transports()
    {
        return $this->hasMany(Transport::class);
    }

    /**
     * Créer automatiquement une entrée en stock après distillation
     */
    public static function creerDepuisDistillation(Distillation $distillation)
    {
        // Vérifier que la distillation est terminée ou payée
        if (!$distillation->estTerminee() && !$distillation->estPayee()) {
            throw new \Exception('La distillation doit être terminée ou payée pour créer un stock');
        }

        // Vérifier que la distillation a une quantité de résultat
        if (!$distillation->quantite_resultat || $distillation->quantite_resultat <= 0) {
            throw new \Exception('La distillation doit avoir une quantité de résultat positive');
        }

        // Utiliser created_by comme distilleur_id si la relation expedition n'existe pas
        $distilleurId = $distillation->created_by;
        
        // Essayer de récupérer le distilleur depuis la relation expedition si disponible
        try {
            $distillation->load(['expedition.ficheLivraison']);
            if ($distillation->expedition && $distillation->expedition->ficheLivraison) {
                $distilleurId = $distillation->expedition->ficheLivraison->distilleur_id;
            }
        } catch (\Exception $e) {
            // Si la relation n'existe pas, utiliser created_by
            \Log::warning('Relation expedition non trouvée, utilisation de created_by: ' . $e->getMessage());
        }

        return self::create([
            'distillation_id' => $distillation->id,
            'distilleur_id' => $distilleurId,
            'type_produit' => $distillation->type_he,
            'reference' => $distillation->reference,
            'matiere' => $distillation->matiere,
            'site_production' => $distillation->site,
            'quantite_initiale' => $distillation->quantite_resultat,
            'quantite_disponible' => $distillation->quantite_resultat,
            'date_entree' => now(),
            'date_production' => $distillation->date_fin ? Carbon::parse($distillation->date_fin)->toDateString() : now()->toDateString(),
            'statut' => $distillation->quantite_resultat > 0 ? 'disponible' : 'epuise',
            'observations' => $distillation->observations
        ]);
    }

    /**
     * Réserver une quantité pour un transport
     */
    public function reserverQuantite($quantite): bool
    {
        if ($this->quantite_disponible >= $quantite) {
            $this->quantite_disponible -= $quantite;
            $this->quantite_reservee += $quantite;
            $this->statut = $this->quantite_disponible > 0 ? 'disponible' : 'epuise';
            return $this->save();
        }
        return false;
    }

    /**
     * Libérer une quantité réservée
     */
    public function libererQuantite($quantite): bool
    {
        if ($this->quantite_reservee >= $quantite) {
            $this->quantite_reservee -= $quantite;
            $this->quantite_disponible += $quantite;
            $this->statut = 'disponible';
            return $this->save();
        }
        return false;
    }

    /**
     * Sortir une quantité du stock (après transport effectué)
     */
    public function sortirQuantite(float $quantite): bool
    {
        if ($quantite <= 0) {
            return false;
        }
        
        if ($this->quantite_disponible < $quantite) {
            return false;
        }
        
        $this->quantite_disponible -= $quantite;
        $this->quantite_sortie += $quantite;
        
        // Mettre à jour le statut si nécessaire
        if ($this->quantite_disponible <= 0) {
            $this->statut = 'epuise';
        } elseif ($this->quantite_disponible < $this->quantite_initiale * 0.1) {
            $this->statut = 'reserve';
        }
        
        return $this->save();
    }

    /**
     * Vérifier si le stock est disponible
     */
    public function estDisponible(): bool
    {
        return $this->statut === 'disponible' && $this->quantite_disponible > 0;
    }

    /**
     * Obtenir la quantité réellement disponible (non réservée)
     */
    public function getQuantiteReellementDisponibleAttribute(): float
    {
        return $this->quantite_disponible;
    }

    /**
     * Obtenir le pourcentage d'utilisation
     */
    public function getPourcentageUtiliseAttribute(): float
    {
        if ($this->quantite_initiale > 0) {
            return (($this->quantite_sortie + $this->quantite_reservee) / $this->quantite_initiale) * 100;
        }
        return 0;
    }
}