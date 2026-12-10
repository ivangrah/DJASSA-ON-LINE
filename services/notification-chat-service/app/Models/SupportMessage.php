<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Message du fil de conversation d'un ticket support.
 *
 * `auteur_id` : UUID logique (users est dans une autre base).
 * `auteur_type` : demandeur | admin — détermine l'orientation de la bulle.
 */
class SupportMessage extends Model
{
    use HasUuids;

    public const AUTEUR_DEMANDEUR = 'demandeur';
    public const AUTEUR_ADMIN = 'admin';

    protected $fillable = [
        'ticket_id', 'auteur_id', 'auteur_role', 'auteur_type',
        'contenu', 'canal_diffusion', 'lu_le',
    ];

    protected $casts = ['lu_le' => 'datetime'];

    public function ticket(): BelongsTo
    {
        return $this->belongsTo(SupportTicket::class, 'ticket_id');
    }
}
