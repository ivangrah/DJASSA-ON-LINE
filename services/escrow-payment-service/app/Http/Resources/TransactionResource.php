<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** Contrat transaction.schema.json — aucun objet cross-domaine, le PIN n'apparaît jamais. */
class TransactionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'type' => $this->type,
            'mode_paiement' => $this->mode_paiement ?? 'plateforme',
            'montant_fcfa' => (string) $this->montant,
            'statut' => $this->escrow_status,
            'escrow_status' => $this->escrow_status,
            'geniuspay_ref' => $this->geniuspay_ref,
            'pin_attempts' => (int) $this->pin_attempts,
            'pin_visible' => false,
            'article_id' => $this->article_id,
            'offre_troc_id' => $this->offre_troc_id,
            'acheteur_id' => $this->acheteur_id,
            'vendeur_id' => $this->vendeur_id,
            'held_at' => $this->held_at?->toIso8601String(),
            'released_at' => $this->released_at?->toIso8601String(),
            'disputed_at' => $this->disputed_at?->toIso8601String(),
            'motif_litige' => $this->motif_litige,
            'created_at' => $this->created_at?->toIso8601String(),
            'point_rendez_vous' => $this->point_rendez_vous,
            'rendez_vous_at' => $this->rendez_vous_at?->toIso8601String(),
            'rendez_vous_accepte_at' => $this->rendez_vous_accepte_at?->toIso8601String(),
            'rendez_vous_refuse_at' => $this->rendez_vous_refuse_at?->toIso8601String(),
            'rendez_vous_refus_motif' => $this->rendez_vous_refus_motif,
            'cash_confirme_acheteur_at' => $this->cash_confirme_acheteur_at?->toIso8601String(),
            'cash_confirme_vendeur_at' => $this->cash_confirme_vendeur_at?->toIso8601String(),
        ];
    }
}
