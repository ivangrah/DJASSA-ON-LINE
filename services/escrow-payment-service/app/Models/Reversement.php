<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Historique d'un reversement Mobile Money à un bénéficiaire (vendeur ou
 * livreur). La destination est toujours masquée : aucun numéro en clair.
 */
class Reversement extends Model
{
    use HasUuids;

    public const ROLE_VENDEUR = 'vendeur';
    public const ROLE_LIVREUR = 'livreur';

    public const STATUT_DEMANDE = 'demande';
    public const STATUT_REUSSI = 'reussi';
    public const STATUT_ECHOUE = 'echoue';
    public const STATUT_INCONNU = 'inconnu';

    protected $fillable = [
        'transaction_id', 'beneficiaire_id', 'role_beneficiaire', 'montant',
        'operateur', 'destination', 'statut', 'payout_ref', 'idempotency_key',
        'acteur_id', 'message', 'wallet_entry_ref', 'wallet_debite_at',
        'wallet_compense_at', 'compensation_key',
    ];

    protected function casts(): array
    {
        return [
            'montant' => 'decimal:2',
            'wallet_debite_at' => 'datetime', 'wallet_compense_at' => 'datetime',
            'created_at' => 'datetime', 'updated_at' => 'datetime',
        ];
    }

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class);
    }
}
