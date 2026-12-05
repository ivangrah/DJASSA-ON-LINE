<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CandidatureLivreurHistorique extends Model
{
    use HasUuids;

    protected $table = 'candidatures_livreur_historique';

    protected $fillable = [
        'candidature_id', 'statut_precedent', 'statut_nouveau', 'motif',
        'motif_annulation', 'admin_id',
    ];

    protected $casts = ['created_at' => 'datetime', 'updated_at' => 'datetime'];

    public function candidature(): BelongsTo
    {
        return $this->belongsTo(CandidatureLivreur::class, 'candidature_id');
    }
}
