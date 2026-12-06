<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Mission de livraison (table `livraisons`).
 *
 * Machine d'états : en_attente → proposee | annulee ;
 * proposee → acceptee | refusee | annulee ;
 * acceptee → en_cours | annulee ; en_cours → livree | echec ;
 * echec → en_cours | annulee.
 * `en_attente` (Lot 2.3) : aucun livreur assigné (livreur_id NULL, CHECK
 * bidirectionnel) — la ligne attend un candidat éligible (moteur auto),
 * jamais un override manuel.
 *
 * `refusee` et `annulee` sont terminales pour la mission (aucune transition
 * sortante) mais ne bloquent pas la transaction : l'admin réattribue en créant
 * une nouvelle mission (index UNIQUE partiel sur transaction_ref). `refusee`
 * n'est donc jamais reprise en `en_cours` : seule une nouvelle attribution le permet.
 */
class Livraison extends Model
{
    use HasUuids;

    protected $table = 'livraisons';

    protected $fillable = ['transaction_ref', 'livreur_id', 'statut', 'motif_annulation', 'motif_refus', 'tentatives', 'tarif_snapshot_fcfa', 'commune_destination', 'commune_enlevement', 'livreurs_exclus'];

    protected $casts = ['created_at' => 'datetime', 'updated_at' => 'datetime', 'tentatives' => 'integer', 'tarif_snapshot_fcfa' => 'decimal:2', 'livreurs_exclus' => 'array'];

    public const STATUT_EN_ATTENTE = 'en_attente';
    public const STATUT_PROPOSEE = 'proposee';
    public const STATUT_ACCEPTEE = 'acceptee';
    public const STATUT_EN_COURS = 'en_cours';
    public const STATUT_LIVREE = 'livree';
    public const STATUT_ANNULEE = 'annulee';
    public const STATUT_REFUSEE = 'refusee';
    public const STATUT_ECHEC = 'echec';

    /** Missions actives (susceptibles d'être annulées ou avancées). */
    public const ACTIVES = [
        self::STATUT_EN_ATTENTE,
        self::STATUT_PROPOSEE,
        self::STATUT_ACCEPTEE,
        self::STATUT_EN_COURS,
        self::STATUT_ECHEC,
    ];

    /** Missions terminales (fin d'activité : livree, refusee, ou arrêt : annulee). Aucune transition sortante. */
    public const TERMINALES = [self::STATUT_LIVREE, self::STATUT_REFUSEE, self::STATUT_ANNULEE];

    /**
     * Missions comptées dans la limite par livreur (Lot 9). `echec` n'en fait
     * pas partie : elle attend une reprise ou une annulation, pas une livraison.
     */
    public const MISSIONS_COMPTABLES = [self::STATUT_PROPOSEE, self::STATUT_ACCEPTEE, self::STATUT_EN_COURS];

    /** Limite de missions actives simultanées par livreur. */
    public const MAX_MISSIONS_ACTIVES = 3;

    /** Nombre maximal de tentatives de livraison (démarrage + reprises). */
    public const MAX_TENTATIVES = 3;

    /** Transitions autorisées par la machine d'états des missions. */
    public const TRANSITIONS = [
        self::STATUT_EN_ATTENTE => [self::STATUT_PROPOSEE, self::STATUT_ANNULEE],
        self::STATUT_PROPOSEE => [self::STATUT_ACCEPTEE, self::STATUT_REFUSEE, self::STATUT_ANNULEE],
        self::STATUT_ACCEPTEE => [self::STATUT_EN_COURS, self::STATUT_ANNULEE],
        self::STATUT_EN_COURS => [self::STATUT_LIVREE, self::STATUT_ECHEC],
        self::STATUT_ECHEC => [self::STATUT_EN_COURS, self::STATUT_ANNULEE],
        self::STATUT_LIVREE => [],
        self::STATUT_REFUSEE => [],
        self::STATUT_ANNULEE => [],
    ];

    /** Vrai si la transition `$cible` est autorisée depuis le statut courant. */
    public function peutTransitionnerVers(string $cible): bool
    {
        return in_array($cible, self::TRANSITIONS[$this->statut] ?? [], true);
    }
}
