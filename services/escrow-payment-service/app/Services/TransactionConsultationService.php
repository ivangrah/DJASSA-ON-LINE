<?php

namespace App\Services;

use App\Models\Transaction;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

/**
 * Consultation des transactions (liste et détail).
 *
 * L'administration voit toutes les transactions ; une partie ne voit que les
 * siennes. Toute défaillance de la dépendance (base indisponible, timeout)
 * remonte une exception au contrôleur, qui répond 503 : jamais un 500.
 */
class TransactionConsultationService
{
    /** Colonnes explicites (règle 20), alignées sur TransactionResource. */
    private const COLONNES = [
        'id', 'type', 'mode_paiement', 'montant', 'escrow_status', 'geniuspay_ref', 'pin_attempts',
        'article_id', 'offre_troc_id', 'acheteur_id', 'vendeur_id',
        'held_at', 'released_at', 'disputed_at', 'motif_litige', 'created_at',
        'point_rendez_vous', 'rendez_vous_at', 'rendez_vous_accepte_at',
        'rendez_vous_refuse_at', 'rendez_vous_refus_motif',
        'cash_confirme_acheteur_at', 'cash_confirme_vendeur_at',
    ];

    /**
     * @param array<string, string> $filtres escrow_status (+ acheteur_id, vendeur_id : admin uniquement)
     */
    public function lister(string $userId, string $role, array $filtres = [], int $parPage = 20): LengthAwarePaginator
    {
        $query = Transaction::query()->select(self::COLONNES);

        if ($role === 'admin') {
            foreach (['escrow_status', 'acheteur_id', 'vendeur_id'] as $champ) {
                if (isset($filtres[$champ]) && $filtres[$champ] !== '') {
                    $query->where($champ, $filtres[$champ]);
                }
            }
        } else {
            // Une partie ne voit que ses propres transactions, aucun filtre libre
            // sur acheteur/vendeur. escrow_status reste applicable, toujours à
            // l'intérieur de ce périmètre (jamais d'élargissement).
            $query->where(fn ($q) => $q->where('acheteur_id', $userId)->orWhere('vendeur_id', $userId));
            if (isset($filtres['escrow_status']) && $filtres['escrow_status'] !== '') {
                $query->where('escrow_status', $filtres['escrow_status']);
            }
        }

        return $query->latest()->paginate($parPage);
    }

    /** @throws \Illuminate\Database\Eloquent\ModelNotFoundException */
    public function consulter(string $id): Transaction
    {
        return Transaction::query()->select(self::COLONNES)->findOrFail($id);
    }
}
