<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Écriture append-only du ledger wallet : jamais modifiée ni supprimée.
 * Le couple (sens, idempotency_key) rend chaque mouvement rejouable sans
 * effet de bord ; `cle_compensation` borne à une la compensation d'un
 * même reversement.
 */
class WalletEcriture extends Model
{
    use HasUuids;

    public const SENS_CREDIT = 'credit';
    public const SENS_DEBIT = 'debit';
    public const SENS_COMPENSATION = 'compensation';

    /** Écritures immuables : pas d'updated_at. */
    public const UPDATED_AT = null;

    protected $table = 'wallet_ecritures';

    protected $fillable = [
        'user_id', 'sens', 'montant', 'solde_apres', 'transaction_ref',
        'source_type', 'source_id', 'idempotency_key', 'cle_compensation',
    ];

    protected function casts(): array
    {
        return [
            'montant' => 'decimal:2',
            'solde_apres' => 'decimal:2',
            'created_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
