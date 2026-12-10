<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Ticket du service client.
 *
 * `demandeur_id` est un UUID LOGIQUE (la table users est dans djassa_auth_db) :
 * aucune relation Eloquent vers User n'existe ici (règle Database-per-Service).
 */
class SupportTicket extends Model
{
    use HasUuids;

    /** Statuts du cycle de vie d'un ticket. */
    public const STATUT_OUVERT = 'ouvert';
    public const STATUT_TRAITE = 'traite';
    public const STATUT_CLOS = 'clos';

    /** Priorités. */
    public const PRIORITE_BASSE = 'basse';
    public const PRIORITE_NORMALE = 'normale';
    public const PRIORITE_HAUTE = 'haute';

    /** Catégories de demande (liste commune aux trois rôles). */
    public const CATEGORIES = [
        'probleme_commande',
        'probleme_livraison',
        'probleme_paiement',
        'probleme_compte',
        'probleme_boutique',
        'contestation_produit',
        'autre',
    ];

    /** Rôles autorisés à ouvrir un ticket (l'admin ne Demande pas le support). */
    public const ROLES_DEMANDEURS = ['particulier', 'vendeur_pro', 'livreur'];

    protected $fillable = [
        'demandeur_id', 'demandeur_role', 'categorie', 'sujet', 'statut',
        'priorite', 'reference_metier', 'assigned_admin_id',
        'derniere_reponse_at', 'clos_le',
    ];

    protected $casts = [
        'derniere_reponse_at' => 'datetime',
        'clos_le' => 'datetime',
    ];

    /** Fil de conversation du ticket (relation INTRA-service). */
    public function messages(): HasMany
    {
        return $this->hasMany(SupportMessage::class, 'ticket_id');
    }

    public function estClos(): bool
    {
        return $this->statut === self::STATUT_CLOS;
    }

    /** @return list<string> */
    public static function categories(): array
    {
        return self::CATEGORIES;
    }
}
