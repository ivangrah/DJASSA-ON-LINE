<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** Ligne du journal append-only des actions support (visible par l'admin). */
class SupportAuditLogResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'ticket_id' => $this->ticket_id,
            'actor_id' => $this->actor_id,
            'actor_role' => $this->actor_role,
            'action' => $this->action,
            'meta' => $this->meta,
            'ip' => $this->ip,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
