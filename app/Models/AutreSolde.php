<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use App\Models\Utilisateur;

class AutreSolde extends Model
{
    //
    protected $table = 'autre_soldes';

    protected $fillable = [
        'utilisateur_id',
        'montant',
        'type_transaction',
        'reference',
        'raison',
        'created_by',
    ];

    protected $casts = [
        'montant' => 'float',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    /**
     * Utilisateur concerné par le retrait
     */
    public function utilisateur(): BelongsTo
    {
        return $this->belongsTo(Utilisateur::class, 'utilisateur_id');
    }

    /**
     * Utilisateur qui a créé l'enregistrement
     */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(Utilisateur::class, 'created_by');
    }
}
