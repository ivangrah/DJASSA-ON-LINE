<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Tarif forfaitaire d'un livreur pour une commune de destination (Lot 2.2). */
class LivreurTarif extends Model
{
    use HasUuids;

    protected $table = 'livreur_tarifs';

    protected $fillable = ['livreur_id', 'commune', 'montant_fcfa', 'actif'];

    protected $casts = ['montant_fcfa' => 'decimal:2', 'actif' => 'boolean'];

    public function livreur(): BelongsTo
    {
        return $this->belongsTo(User::class, 'livreur_id');
    }

    /** Comparaison de communes insensible à la casse et aux espaces. */
    public static function normaliserCommune(string $commune): string
    {
        return mb_strtolower(trim($commune));
    }
}
