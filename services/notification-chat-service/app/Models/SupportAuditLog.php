<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Journal append-only des actions support (source de vérité locale).
 *
 * Aucun endpoint de mise à jour ni de suppression : le trigger en base
 * bloque UPDATE et DELETE.
 */
class SupportAuditLog extends Model
{
    use HasUuids;

    public const ACTION_TICKET_CREATED = 'ticket.created';
    public const ACTION_TICKET_REPLIED = 'ticket.replied';
    public const ACTION_TICKET_STATUS_CHANGED = 'ticket.status_changed';
    public const ACTION_TICKET_CLOSED = 'ticket.closed';
    public const ACTION_TICKET_ASSIGNED = 'ticket.assigned';

    public const UPDATED_AT = null;

    /** Table explicite : le pluriel par défaut d'Eloquent (« support_audit_logs »)
     * ne correspond pas au nom choisi (« support_audit_log », aligné sur
     * admin_audit_log du service auth). */
    protected $table = 'support_audit_log';

    protected $fillable = [
        'ticket_id', 'actor_id', 'actor_role', 'action', 'meta', 'ip', 'user_agent',
    ];

    protected $casts = ['meta' => 'array'];
}
