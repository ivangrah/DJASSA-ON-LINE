<?php

namespace App\Console\Commands;

use App\Models\Transaction;
use App\Services\BrevoNotificationService;
use App\Services\EscrowService;
use App\Services\InternalApiClient;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Délais du séquestre (Lot 9) : une transaction `held` trop ancienne passe en
 * litige, JAMAIS en libération automatique (aucune preuve de remise = aucun
 * versement). Lecture seule par défaut ; --appliquer effectue le passage.
 *
 * Règles (heures configurables par env ou option) :
 *  - remise requise mais non confirmée depuis plus de N heures → litige ;
 *  - remise confirmée depuis plus de N heures sans PIN saisi → litige ;
 *  - aucune remise ni PIN depuis plus de N heures → litige.
 *
 * Le PIN n'est jamais lu, journalisé ni modifié par cette commande.
 */
class VerifierDelaisEscrow extends Command
{
    protected $signature = 'escrow:delais
        {--appliquer : applique le passage en litige (lecture seule par défaut)}
        {--remise= : heures avant litige quand la remise est requise mais non confirmée (défaut env ESCROW_DELAI_REMISE_HEURES)}
        {--confirmation= : heures après remise confirmée sans PIN (défaut env ESCROW_DELAI_CONFIRMATION_HEURES)}
        {--litige= : heures sans remise ni PIN (défaut env ESCROW_DELAI_LITIGE_HEURES)}
        {--limite=500 : nombre maximal de transactions examinées par passage}';

    protected $description = 'Passe en litige les transactions held dont les délais de remise/confirmation sont dépassés (jamais de libération).';

    public const MOTIF_REMISE_NON_CONFIRMEE = 'remise_non_confirmee';
    public const MOTIF_PIN_NON_SAISI = 'pin_non_saisi';
    public const MOTIF_DELAI_DEPASSE = 'delai_depasse';

    public function handle(
        EscrowService $escrow,
        InternalApiClient $internal,
        BrevoNotificationService $notifications,
    ): int {
        $appliquer = (bool) $this->option('appliquer');
        $remiseHeures = $this->heures('remise', 'escrow.delais.remise_heures', 24);
        $confirmationHeures = $this->heures('confirmation', 'escrow.delais.confirmation_heures', 24);
        $litigeHeures = $this->heures('litige', 'escrow.delais.litige_heures', 48);
        $limite = max(1, (int) $this->option('limite'));

        $maintenant = now();
        $seuilRemise = $maintenant->copy()->subHours($remiseHeures);
        $seuilConfirmation = $maintenant->copy()->subHours($confirmationHeures);
        $seuilLitige = $maintenant->copy()->subHours($litigeHeures);

        $this->info(sprintf(
            'Délais escrow %s (remise %dh, confirmation %dh, litige %dh, limite %d).',
            $appliquer ? 'avec application' : 'en lecture seule',
            $remiseHeures,
            $confirmationHeures,
            $litigeHeures,
            $limite,
        ));

        $transactions = $this->transactionsAExaminer($seuilRemise, $seuilConfirmation, $seuilLitige, $limite);

        $lignes = [];
        $proposees = 0;
        $appliquees = 0;
        $ignorees = 0;

        foreach ($transactions as $transaction) {
            $motif = $this->motif($transaction, $seuilRemise, $seuilConfirmation, $seuilLitige);
            $anciennete = $this->ancienneteHeures($transaction, $motif);

            if (! $appliquer) {
                $proposees++;
                $lignes[] = [$this->reference($transaction), $motif, $anciennete.' h', 'litige proposé (dry-run)'];
                Log::info('[Délais escrow] Litige proposé', [
                    'transaction_id' => $transaction->id,
                    'motif' => $motif,
                    'anciennete_heures' => $anciennete,
                ]);

                continue;
            }

            $resultat = $escrow->ouvrirLitige($transaction, $motif);
            if ($resultat === null) {
                // Déjà traité par un autre passage ou arbitrage : idempotence.
                $ignorees++;

                continue;
            }

            $appliquees++;
            $lignes[] = [$this->reference($transaction), $motif, $anciennete.' h', 'litige ouvert'];
            $this->notifier($resultat, $motif, $internal, $notifications);
        }

        if ($lignes !== []) {
            $this->table(['Transaction', 'Motif', 'Ancienneté', 'Action'], $lignes);
        }

        $this->newLine();
        $this->line(sprintf('examinées : %d · proposées : %d · appliquées : %d · ignorées : %d', $transactions->count(), $proposees, $appliquees, $ignorees));

        Log::info('[Délais escrow] Rapport terminé', [
            'mode' => $appliquer ? 'application' : 'dry_run',
            'remise_heures' => $remiseHeures,
            'confirmation_heures' => $confirmationHeures,
            'litige_heures' => $litigeHeures,
            'examinees' => $transactions->count(),
            'proposees' => $proposees,
            'appliquees' => $appliquees,
            'ignorees' => $ignorees,
        ]);

        return self::SUCCESS;
    }

    /**
     * Transactions held concernées par au moins un délai. Colonnes explicites
     * (règle 20), borne de sécurité (règle 14) et index partiel dédié.
     *
     * @return \Illuminate\Database\Eloquent\Collection<int, Transaction>
     */
    private function transactionsAExaminer(Carbon $seuilRemise, Carbon $seuilConfirmation, Carbon $seuilLitige, int $limite)
    {
        return Transaction::query()
            ->select([
                'id', 'acheteur_id', 'vendeur_id', 'geniuspay_ref', 'montant', 'escrow_status',
                'held_at', 'created_at', 'remise_requise', 'remise_confirmee_at', 'motif_litige',
            ])
            ->where('escrow_status', Transaction::ESCROW_HELD)
            ->where(function ($query) use ($seuilRemise, $seuilConfirmation, $seuilLitige): void {
                $query->where(function ($query) use ($seuilRemise): void {
                    $query->where('remise_requise', true)
                        ->whereNull('remise_confirmee_at')
                        ->whereRaw('COALESCE(held_at, created_at) <= ?', [$seuilRemise]);
                })->orWhere(function ($query) use ($seuilConfirmation): void {
                    $query->whereNotNull('remise_confirmee_at')
                        ->where('remise_confirmee_at', '<=', $seuilConfirmation);
                })->orWhere(function ($query) use ($seuilLitige): void {
                    $query->whereNull('remise_confirmee_at')
                        ->whereRaw('COALESCE(held_at, created_at) <= ?', [$seuilLitige]);
                });
            })
            ->orderBy('id')
            ->limit($limite)
            ->get();
    }

    /** Motif le plus spécifique d'abord (remise > confirmation > délai global). */
    private function motif(Transaction $transaction, Carbon $seuilRemise, Carbon $seuilConfirmation, Carbon $seuilLitige): string
    {
        $reference = $this->dateReference($transaction);

        if ($transaction->remise_requise && $transaction->remise_confirmee_at === null && $reference <= $seuilRemise) {
            return self::MOTIF_REMISE_NON_CONFIRMEE;
        }
        if ($transaction->remise_confirmee_at !== null && $transaction->remise_confirmee_at <= $seuilConfirmation) {
            return self::MOTIF_PIN_NON_SAISI;
        }

        return self::MOTIF_DELAI_DEPASSE;
    }

    private function ancienneteHeures(Transaction $transaction, string $motif): int
    {
        $reference = $motif === self::MOTIF_PIN_NON_SAISI
            ? $transaction->remise_confirmee_at
            : $this->dateReference($transaction);

        return max(0, (int) $reference?->diffInHours(now()));
    }

    private function dateReference(Transaction $transaction): Carbon
    {
        return $transaction->held_at ?? $transaction->created_at ?? now();
    }

    private function reference(Transaction $transaction): string
    {
        return substr((string) $transaction->id, 0, 8);
    }

    /**
     * Notifie les deux parties (jamais le PIN, jamais de coordinateur bancaire).
     * Une indisponibilité du service auth ou de Brevo ne remet jamais en cause
     * le litige déjà enregistré : elle est journalisée pour rejeu.
     */
    private function notifier(
        Transaction $transaction,
        string $motif,
        InternalApiClient $internal,
        BrevoNotificationService $notifications,
    ): void {
        foreach (['acheteur' => $transaction->acheteur_id, 'vendeur' => $transaction->vendeur_id] as $role => $utilisateurId) {
            try {
                $utilisateur = $internal->getUser((string) $utilisateurId);
                if (empty($utilisateur['email'])) {
                    Log::warning('[Délais escrow] Litige ouvert mais destinataire sans e-mail', [
                        'transaction_id' => $transaction->id,
                        'user_id' => $utilisateurId,
                        'role' => $role,
                    ]);

                    continue;
                }

                if (! $notifications->litigeOuvertEmail((object) $utilisateur, $role, $motif, (float) $transaction->montant)) {
                    Log::warning('[Délais escrow] Litige ouvert mais e-mail non envoyé', [
                        'transaction_id' => $transaction->id,
                        'user_id' => $utilisateurId,
                        'role' => $role,
                    ]);
                }
            } catch (Throwable $e) {
                Log::warning('[Délais escrow] Notification de litige impossible', [
                    'transaction_id' => $transaction->id,
                    'user_id' => $utilisateurId,
                    'role' => $role,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    private function heures(string $option, string $cleConfig, int $defaut): int
    {
        $valeur = $this->option($option);
        if ($valeur === null || $valeur === '') {
            $valeur = config($cleConfig, $defaut);
        }

        return max(1, (int) $valeur);
    }
}
