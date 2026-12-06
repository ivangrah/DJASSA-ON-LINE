<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CandidatureLivreur extends Model
{
    use HasUuids;

    protected $table = 'candidatures_livreur';

    protected $fillable = [
        'user_id', 'statut', 'ville', 'zone', 'photo', 'motif_rejet', 'reviewed_at',
        'reviewed_by', 'statut_precedent', 'motif_annulation',
        // Lot 2.2 (migration 2026_12_06_000004) — champs gelés ; les paires
        // doublons photo/motif_rejet/reviewed_* restent alimentées en miroir.
        'commune_residence', 'zones_couvertes', 'vehicule_type', 'vehicule_immatriculation',
        'telephone_mobile_money', 'piece_recto_path', 'piece_verso_path', 'photo_path',
        'motif_refus', 'revu_par_uuid', 'revu_at',
    ];

    protected $casts = [
        'reviewed_at' => 'datetime', 'revu_at' => 'datetime', 'zones_couvertes' => 'array',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function historique(): HasMany
    {
        return $this->hasMany(CandidatureLivreurHistorique::class, 'candidature_id')->latest();
    }
}
