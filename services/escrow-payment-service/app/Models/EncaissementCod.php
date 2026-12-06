<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Encaissement COD direct vendeur (Lot 2) — table sœur 1:1 de Transaction,
 * même base escrow (FK intra-service). La preuve d'encaissement à la porte
 * vit ici ; la transaction reste escrow_status=initiated (trigger migration).
 *
 * pin_hash n'est volontairement PAS dans $fillable : réservé phase 2, jamais
 * écrit en v1 (voir migration 2026_12_06_000002).
 */
class EncaissementCod extends Model
{
    use HasUuids;

    protected $table = 'encaissements_cod';

    protected $fillable = [
        'transaction_id', 'statut', 'mode_encaissement', 'reference_presentee',
        'reference_mobile_money', 'operateur', 'montant_attendu', 'montant_recue',
        'presentee_at', 'presentee_expire_at', 'tentatives_presentations',
        'confirmee_acheteur_at', 'confirmee_acheteur_par',
        'confirmee_vendeur_at', 'confirmee_vendeur_par',
        'payee_at', 'refusee_at', 'motif_refus', 'motif_refus_libre',
        'litige_at', 'motif_litige',
        'commission_due', 'part_livreur_due', 'reglee_at', 'regle_mode', 'regle_reference',
    ];

    protected $hidden = ['pin_hash', 'reference_mobile_money'];

    protected function casts(): array
    {
        return [
            'montant_attendu' => 'decimal:2', 'montant_recue' => 'decimal:2',
            'commission_due' => 'decimal:2', 'part_livreur_due' => 'decimal:2',
            'tentatives_presentations' => 'integer',
            'presentee_at' => 'datetime', 'presentee_expire_at' => 'datetime',
            'confirmee_acheteur_at' => 'datetime', 'confirmee_vendeur_at' => 'datetime',
            'payee_at' => 'datetime', 'refusee_at' => 'datetime',
            'litige_at' => 'datetime', 'reglee_at' => 'datetime',
        ];
    }

    public const STATUT_INITIEE = 'initiee';
    public const STATUT_ASSIGNEE = 'assignee';
    public const STATUT_PRESENTEE = 'presentee';
    public const STATUT_CONFIRMEE_ACHETEUR = 'confirmee_acheteur';
    public const STATUT_PAYEE = 'payee';
    public const STATUT_ECHOUEE = 'echouee';
    public const STATUT_REFUSEE_PORTE = 'refusee_porte';
    public const STATUT_LITIGE = 'litige';

    public const MODE_DIRECT_VENDEUR = 'direct_vendeur';

    /** Ensemble fermé des motifs de refus à la porte (CHECK migration). */
    public const MOTIFS_REFUS = ['acheteur_absent', 'article_non_conforme', 'paiement_refuse', 'prix_divergent', 'autre'];

    public const REGLE_WALLET_DEBIT = 'wallet_debit';
    public const REGLE_FACTURE = 'facture';
    public const REGLE_RENONCEE = 'renoncee';

    public const MAX_TENTATIVES = 3;

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class);
    }

    /** Créance COD impayée : payée à la porte mais jamais réglée (reglee_at NULL). */
    public function estCreanceImpayee(): bool
    {
        return $this->statut === self::STATUT_PAYEE && $this->reglee_at === null;
    }

    /**
     * Requête unique du gate créance COD (checkout COD direct + conversion
     * plateforme→COD) : le vendeur porte-t-il un encaissement payee jamais
     * réglé ? Source partagée, ne pas dupliquer cette définition ailleurs.
     */
    public static function creanceImpayeeExistePourVendeur(string $vendeurId): bool
    {
        return self::query()
            ->whereHas('transaction', fn ($q) => $q->where('vendeur_id', $vendeurId))
            ->where('statut', self::STATUT_PAYEE)
            ->whereNull('reglee_at')
            ->exists();
    }
}
