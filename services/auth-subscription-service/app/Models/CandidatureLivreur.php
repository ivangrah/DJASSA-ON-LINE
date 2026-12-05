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
    ];

    protected $casts = ['reviewed_at' => 'datetime'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function historique(): HasMany
    {
        return $this->hasMany(CandidatureLivreurHistorique::class, 'candidature_id')->latest();
    }
}
