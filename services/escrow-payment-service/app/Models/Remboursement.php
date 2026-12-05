<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Historique d'un remboursement (séquestre ou trésorerie plateforme).
 * `source` sépare explicitement les mouvements du séquestre de la trésorerie.
 */
class Remboursement extends Model
{
    use HasUuids;

    public const SOURCE_SEQUESTRE = 'sequestre';
    public const SOURCE_TRESORERIE = 'tresorerie';

    public const STATUT_DEMANDE = 'demande';
    public const STATUT_REUSSI = 'reussi';
    public const STATUT_ECHOUE = 'echoue';
    public const STATUT_INCONNU = 'inconnu';

    protected $fillable = [
        'transaction_id', 'montant', 'source', 'statut', 'geniuspay_refund_ref',
        'idempotency_key', 'motif', 'imputabilite', 'acteur_id', 'message',
    ];

    protected function casts(): array
    {
        return [
            'montant' => 'decimal:2',
            'created_at' => 'datetime', 'updated_at' => 'datetime',
        ];
    }

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class);
    }
}
