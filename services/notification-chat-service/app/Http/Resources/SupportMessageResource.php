<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** Message du fil de conversation d'un ticket support. */
class SupportMessageResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'ticket_id' => $this->ticket_id,
            'auteur_id' => $this->auteur_id,
            'auteur_role' => $this->auteur_role,
            'auteur_type' => $this->auteur_type,
            'contenu' => $this->contenu,
            'canal_diffusion' => $this->canal_diffusion,
            'lu_le' => $this->lu_le?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
