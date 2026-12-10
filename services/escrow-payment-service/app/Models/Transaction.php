<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/** Modèle du domaine escrow — aucune relation Eloquent vers un autre domaine (D2). */
class Transaction extends Model
{
    use HasUuids;

    protected $fillable = [
        'acheteur_id', 'vendeur_id', 'article_id', 'offre_troc_id', 'boutique_id',
        'type', 'montant', 'frais_escrow', 'geniuspay_ref', 'escrow_status',
        'pin_hash', 'pin_attempts', 'held_at', 'released_at', 'refunded_at',
        'idempotency_key', 'prix_produit', 'montant_total', 'frais_operateur',
        'operateur', 'commission', 'vendeur_pro', 'part_livraison_acheteur',
        'part_livraison_vendeur', 'part_vendeur', 'part_livreur', 'livreur_id',
        'commission_encaissee', 'rembourse', 'statut_remboursement', 'mode_paiement',
        'remise_requise', 'remise_confirmee_at', 'disputed_at', 'motif_litige',
        'point_rendez_vous', 'rendez_vous_at', 'rendez_vous_accepte_at',
        'rendez_vous_refuse_at', 'rendez_vous_refus_motif',
        'cash_confirme_acheteur_at', 'cash_confirme_vendeur_at',
    ];

    protected $hidden = ['pin_hash'];

    protected function casts(): array
    {
        return [
            'montant' => 'decimal:2', 'frais_escrow' => 'decimal:2',
            'prix_produit' => 'decimal:2', 'montant_total' => 'decimal:2',
            'frais_operateur' => 'decimal:2', 'commission' => 'decimal:2',
            'part_livraison_acheteur' => 'decimal:2', 'part_livraison_vendeur' => 'decimal:2',
            'part_vendeur' => 'decimal:2', 'part_livreur' => 'decimal:2',
            'commission_encaissee' => 'decimal:2', 'rembourse' => 'decimal:2',
            'vendeur_pro' => 'boolean', 'remise_requise' => 'boolean',
            'pin_attempts' => 'integer', 'held_at' => 'datetime',
            'released_at' => 'datetime', 'refunded_at' => 'datetime',
            'remise_confirmee_at' => 'datetime', 'disputed_at' => 'datetime',
            'rendez_vous_at' => 'datetime', 'rendez_vous_accepte_at' => 'datetime',
            'rendez_vous_refuse_at' => 'datetime',
            'cash_confirme_acheteur_at' => 'datetime', 'cash_confirme_vendeur_at' => 'datetime',
        ];
    }

    public const TYPE_ACHAT = 'achat';
    public const TYPE_TROC_MIXTE = 'troc_mixte';
    /** Séquestre plateforme classique (défaut migration). */
    public const MODE_PLATEFORME = 'plateforme';
    /** COD direct vendeur : reste `initiated`, preuve dans EncaissementCod. */
    public const MODE_LIVRAISON = 'livraison';
    /** Cash à la remise en main propre : hors séquestre, hors GeniusPay, sans livreur. */
    public const MODE_COD = 'cod';
    public const ESCROW_INITIATED = 'initiated';
    public const ESCROW_HELD = 'held';
    public const ESCROW_RELEASED = 'released';
    public const ESCROW_REFUNDED = 'refunded';
    public const ESCROW_FAILED = 'failed';
    public const ESCROW_DISPUTED = 'disputed';
    /** État final du cash main propre : argent réglé entre parties, rien à libérer. */
    public const ESCROW_CASH_COMPLETED = 'cash_completed';
    public const PIN_MAX_TENTATIVES = 5;

    public const REMBOURSEMENT_PARTIEL = 'partiel';
    public const REMBOURSEMENT_TOTAL = 'total';
    public const REMBOURSEMENT_TRESORERIE = 'tresorerie';

    /**
     * Transitions autorisées par la SPEC (§ 3). `released`, `refunded` et `failed`
     * sont terminaux. Une transition hors de cette table est refusée par
     * l'application ; la contrainte CHECK en base garantit les états valides.
     */
    public const TRANSITIONS = [
        self::ESCROW_INITIATED => [self::ESCROW_HELD, self::ESCROW_FAILED, self::ESCROW_CASH_COMPLETED],
        self::ESCROW_HELD => [self::ESCROW_RELEASED, self::ESCROW_REFUNDED, self::ESCROW_DISPUTED],
        self::ESCROW_DISPUTED => [self::ESCROW_RELEASED, self::ESCROW_REFUNDED],
        self::ESCROW_RELEASED => [],
        self::ESCROW_REFUNDED => [],
        self::ESCROW_FAILED => [],
        self::ESCROW_CASH_COMPLETED => [],
    ];

    /** Vrai si la transition `$cible` est autorisée depuis l'état courant. */
    public function peutTransitionnerVers(string $cible): bool
    {
        return in_array($cible, self::TRANSITIONS[$this->escrow_status] ?? [], true);
    }

    public function remboursements(): HasMany
    {
        return $this->hasMany(Remboursement::class);
    }

    public function reversements(): HasMany
    {
        return $this->hasMany(Reversement::class);
    }

    /** Encaissement COD 1:1 (mode_paiement=livraison uniquement). */
    public function encaissementCod(): HasOne
    {
        return $this->hasOne(EncaissementCod::class);
    }
}
