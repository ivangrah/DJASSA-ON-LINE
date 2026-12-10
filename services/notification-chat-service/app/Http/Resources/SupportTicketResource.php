<?php

namespace App\Http\Resources;

use App\Models\SupportMessage;
use App\Models\SupportTicket;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Ticket de support — représentation publique.
 *
 * Aucun secret, aucun PIN, aucune donnée d'authentification : uniquement ce
 * que le demandeur (ou l'admin) doit voir pour traiter la demande.
 */
class SupportTicketResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $estAdmin = $request->header('X-User-Role') === 'admin';

        return [
            'id' => $this->id,
            'demandeur_id' => $this->demandeur_id,
            'demandeur_role' => $this->demandeur_role,
            'categorie' => $this->categorie,
            'sujet' => $this->sujet,
            'statut' => $this->statut,
            'priorite' => $this->priorite,
            'reference_metier' => $this->reference_metier,
            'assigned_admin_id' => $this->assigned_admin_id,
            'derniere_reponse_at' => $this->derniere_reponse_at?->toIso8601String(),
            'clos_le' => $this->clos_le?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
            // Le demandeur voit le fil ; l'admin aussi. L'indicateur
            // « arbitrage » n'est visible que par l'admin (il connaît le
            // workflow escrow, le demandeur n'a pas à le connaître).
            'marqueur_arbitrage' => $estAdmin ? app(\App\Services\SupportService::class)->marqueurArbitrage($this->reference_metier) : null,
            'messages' => SupportMessageResource::collection($this->whenLoaded('messages', fn () => $this->messages, [])),
        ];
    }
}
