<?php

namespace App\Services;

use App\Models\Transaction;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Cash à la remise en main propre : rendez-vous puis confirmations croisées.
 *
 * Invariants :
 *  - AUCUN mouvement d'argent : ni wallet, ni payout, ni GeniusPay. L'argent
 *    change de main entre les parties ; la plateforme n'écrit que des preuves
 *    horodatées et une piste d'audit.
 *  - l'acteur vient TOUJOURS du header X-User-Id validé par la gateway ;
 *  - chaque transition est verrouillée (SELECT ... FOR UPDATE) et rejouable :
 *    une seconde confirmation identique ne produit aucun effet supplémentaire ;
 *  - l'état final dédié `cash_completed` n'est jamais `released` (aucun fonds
 *    séquestré à libérer, aucun reversement à créditer).
 */
class CashRemiseService
{
    public const ACTION_RENDEZ_VOUS = 'cash.rendez_vous_fixe';
    public const ACTION_RENDEZ_VOUS_ACCEPTE = 'cash.rendez_vous_accepte';
    public const ACTION_RENDEZ_VOUS_REFUSE = 'cash.rendez_vous_refuse';
    public const ACTION_CONFIRMATION_ACHETEUR = 'cash.confirme_acheteur';
    public const ACTION_CONFIRMATION_VENDEUR = 'cash.confirme_vendeur';
    public const ACTION_TERMINE = 'cash.termine';

    public function __construct(
        private readonly InternalApiClient $internal,
        private readonly BrevoNotificationService $brevo,
        private readonly RedisStreamPublisher $events,
    ) {
    }

    /**
     * Signale un rendez-vous déjà porté par une transaction nouvellement
     * créée au checkout cash (MODE_COD) : audit, e-mail vendeur
     * (best-effort, jamais bloquant) puis événement Redis in-app.
     *
     * À appeler APRÈS la création réussie, jamais sur un rejeu
     * idempotent. Le chemin Messages (fixerRendezVous) audite déjà dans
     * sa transaction et ne passe que par la notification/publication
     * ci-dessous : exactement une ligne d'audit par transition.
     */
    public function signalerRendezVousPropose(Transaction $tx, string $acteurId): void
    {
        if ($tx->point_rendez_vous === null || $tx->point_rendez_vous === '' || $tx->rendez_vous_at === null) {
            return;
        }

        $this->auditer($tx->id, self::ACTION_RENDEZ_VOUS, $acteurId, ['rendez_vous_at' => $tx->rendez_vous_at->toIso8601String()]);
        $this->notifierEtPublierRendezVousPropose($tx, $this->nombrePropositionsFixees($tx->id));
    }

    /**
     * Nombre d'audits cash.rendez_vous_fixe déjà écrits pour la transaction.
     * Sert de suffixe déterministe à la référence de déduplication de
     * l'événement proposed : après un refus puis une reproposition
     * identique (même lieu, même date), la seconde proposition doit
     * produire une référence DISTINCTE de la première, sinon le
     * consommateur chat la dédupliquerait et le vendeur ne serait pas
     * renotifié. Calculé après l'audit de la transition (sous verrou
     * dans fixerRendezVous) : rejeu = aucun publish, donc aucune
     * collision introduite. La première proposition garde le format
     * historique sans suffixe (références déjà notifiées inchangées).
     */
    private function nombrePropositionsFixees(string $transactionId): int
    {
        return (int) DB::table('escrow_audit_logs')
            ->where('transaction_id', $transactionId)
            ->where('action', self::ACTION_RENDEZ_VOUS)
            ->count();
    }

    /** E-mail vendeur (best-effort) + événement proposé, après commit. */
    private function notifierEtPublierRendezVousPropose(Transaction $tx, int $nombrePropositions): void
    {
        $this->notifier($tx->vendeur_id, fn (object $vendeur) => $this->brevo->rendezVousProposeEmail(
            $vendeur, (string) $tx->point_rendez_vous, $this->dateLisible($tx),
        ));

        $this->events->publish('escrow.cash_rendezvous_proposed', [
            'transaction_id' => $tx->id,
            'user_id' => $tx->vendeur_id,
            'acheteur_id' => $tx->acheteur_id,
            'vendeur_id' => $tx->vendeur_id,
            'point_rendez_vous' => $tx->point_rendez_vous,
            'rendez_vous_at' => $tx->rendez_vous_at?->toIso8601String(),
            'reference' => 'cash-rdv:'.$tx->id.':'.$tx->rendez_vous_at?->getTimestamp()
                .($nombrePropositions > 1 ? ':'.$nombrePropositions : ''),
        ]);
    }

    /** L'acheteur fixe (ou remplace avant acceptation) le point et la date. */
    public function fixerRendezVous(string $transactionId, string $acteurId, string $point, string $date): Transaction
    {
        $point = trim($point);
        $moment = Carbon::parse($date);
        if ($point === '' || mb_strlen($point) > 200) {
            throw new RuntimeException('Point de rendez-vous invalide (1 à 200 caractères).', 422);
        }
        if ($moment->isPast()) {
            throw new RuntimeException('La date du rendez-vous doit être future.', 422);
        }

        $transition = false;
        $nombrePropositions = 0;
        $tx = DB::transaction(function () use ($transactionId, $acteurId, $point, $moment, &$transition, &$nombrePropositions): Transaction {
            $tx = Transaction::query()->lockForUpdate()->findOrFail($transactionId);
            $this->assertCashOuverte($tx);
            if ($acteurId !== $tx->acheteur_id) {
                throw new RuntimeException('Seul l’acheteur fixe le rendez-vous.', 403);
            }
            if ($tx->rendez_vous_accepte_at !== null) {
                throw new RuntimeException('Rendez-vous déjà accepté : modification impossible.', 409);
            }
            // Rejeu identique : aucun nouvel événement, aucune notification.
            // (Comparaison à la seconde : la colonne timestamptz stocke sans microseconde.)
            // Mais si le rendez-vous courant a été REFUSÉ, la même proposition
            // est une vraie transition : l'acheteur repropose après refus,
            // le refus est effacé et le vendeur est renotifié.
            if ($tx->point_rendez_vous === $point
                && $tx->rendez_vous_at?->getTimestamp() === $moment->getTimestamp()
                && $tx->rendez_vous_refuse_at === null) {
                return $tx;
            }

            $tx->update([
                'point_rendez_vous' => $point,
                'rendez_vous_at' => $moment,
                'rendez_vous_refuse_at' => null,
                'rendez_vous_refus_motif' => null,
            ]);
            $this->auditer($tx->id, self::ACTION_RENDEZ_VOUS, $acteurId, ['rendez_vous_at' => $moment->toIso8601String()]);
            // Compté sous verrou, après l'audit : suffixe déterministe de la
            // référence de déduplication de l'événement proposed (voir
            // nombrePropositionsFixees). Le calcul hors verrou risquerait
            // une collision avec une reproposition concurrente déjà committée.
            $nombrePropositions = $this->nombrePropositionsFixees($tx->id);
            $transition = true;

            return $tx->refresh();
        });

        if ($transition) {
            // Audit déjà écrit dans la transaction ci-dessus : ici,
            // uniquement e-mail + événement, après commit.
            $this->notifierEtPublierRendezVousPropose($tx, $nombrePropositions);
        }

        return $tx;
    }

    /** Le vendeur accepte le rendez-vous (idempotent). */
    public function accepterRendezVous(string $transactionId, string $acteurId): Transaction
    {
        $transition = false;
        $tx = DB::transaction(function () use ($transactionId, $acteurId, &$transition): Transaction {
            $tx = Transaction::query()->lockForUpdate()->findOrFail($transactionId);
            $this->assertCashOuverte($tx);
            if ($acteurId !== $tx->vendeur_id) {
                throw new RuntimeException('Seul le vendeur accepte le rendez-vous.', 403);
            }
            if ($tx->rendez_vous_refuse_at !== null) {
                throw new RuntimeException('Rendez-vous refusé : l’acheteur doit proposer un nouveau rendez-vous.', 409);
            }
            if ($tx->point_rendez_vous === null || $tx->rendez_vous_at === null) {
                throw new RuntimeException('Aucun rendez-vous à accepter.', 409);
            }
            if ($tx->rendez_vous_accepte_at === null) {
                $tx->update(['rendez_vous_accepte_at' => now()]);
                $this->auditer($tx->id, self::ACTION_RENDEZ_VOUS_ACCEPTE, $acteurId);
                $transition = true;
            }

            return $tx->refresh();
        });

        if ($transition) {
            $this->notifier($tx->acheteur_id, fn (object $acheteur) => $this->brevo->rendezVousAccepteEmail(
                $acheteur, (string) $tx->point_rendez_vous, $this->dateLisible($tx),
            ));

            $this->events->publish('escrow.cash_rendezvous_accepted', [
                'transaction_id' => $tx->id,
                'user_id' => $tx->acheteur_id,
                'acheteur_id' => $tx->acheteur_id,
                'vendeur_id' => $tx->vendeur_id,
                'point_rendez_vous' => $tx->point_rendez_vous,
                'rendez_vous_at' => $tx->rendez_vous_at?->toIso8601String(),
                'reference' => 'cash-rdv-ok:'.$tx->id,
            ]);
        }

        return $tx;
    }

    /**
     * Le vendeur refuse le rendez-vous proposé (idempotent) : refuse_at et
     * motif optionnel persistés, audit cash.rendez_vous_refuse, puis après
     * commit e-mail acheteur + événement escrow.cash_rendezvous_refused.
     * L'acheteur repropose ensuite via fixerRendezVous, qui efface le refus.
     */
    public function refuserRendezVous(string $transactionId, string $acteurId, ?string $motif = null): Transaction
    {
        $motifNormalise = $motif === null ? null : trim($motif);
        if ($motifNormalise === '') {
            $motifNormalise = null;
        }
        if ($motifNormalise !== null && mb_strlen($motifNormalise) > 500) {
            throw new RuntimeException('Le motif du refus ne peut pas dépasser 500 caractères.', 422);
        }

        $transition = false;
        $tx = DB::transaction(function () use ($transactionId, $acteurId, $motifNormalise, &$transition): Transaction {
            $tx = Transaction::query()->lockForUpdate()->findOrFail($transactionId);
            $this->assertCashOuverte($tx);
            if ($acteurId !== $tx->vendeur_id) {
                throw new RuntimeException('Seul le vendeur refuse le rendez-vous.', 403);
            }
            if ($tx->point_rendez_vous === null || $tx->rendez_vous_at === null) {
                throw new RuntimeException('Aucun rendez-vous à refuser.', 409);
            }
            if ($tx->rendez_vous_accepte_at !== null) {
                throw new RuntimeException('Rendez-vous déjà accepté : refus impossible.', 409);
            }
            // Rejeu : déjà refusé ⇒ retour idempotent, aucun nouvel audit,
            // aucun nouvel événement, motif d'origine inchangé (patron accepter).
            if ($tx->rendez_vous_refuse_at !== null) {
                return $tx;
            }

            $tx->update([
                'rendez_vous_refuse_at' => now(),
                'rendez_vous_refus_motif' => $motifNormalise,
            ]);
            $this->auditer(
                $tx->id,
                self::ACTION_RENDEZ_VOUS_REFUSE,
                $acteurId,
                $motifNormalise !== null ? ['motif' => $motifNormalise] : [],
            );
            $transition = true;

            return $tx->refresh();
        });

        if ($transition) {
            $this->notifier($tx->acheteur_id, fn (object $acheteur) => $this->brevo->rendezVousRefuseEmail(
                $acheteur, (string) $tx->point_rendez_vous, $this->dateLisible($tx), $tx->rendez_vous_refus_motif,
            ));

            $this->events->publish('escrow.cash_rendezvous_refused', [
                'transaction_id' => $tx->id,
                'user_id' => $tx->acheteur_id,
                'acheteur_id' => $tx->acheteur_id,
                'vendeur_id' => $tx->vendeur_id,
                'point_rendez_vous' => $tx->point_rendez_vous,
                'rendez_vous_at' => $tx->rendez_vous_at?->toIso8601String(),
                'motif' => $tx->rendez_vous_refus_motif,
                // Unique par refus (horodatage du refus) : un second refus
                // après reproposition ne doit pas être dédupliqué par le consommateur.
                'reference' => 'cash-rdv-ko:'.$tx->id.':'.$tx->rendez_vous_refuse_at?->getTimestamp(),
            ]);
        }

        return $tx;
    }

    /**
     * Confirmation de l'acheteur OU du vendeur. Les deux confirmations
     * terminent la transaction : article sold, statut final dédié, audit.
     *
     * @return array{transaction: Transaction, deja_confirme: bool, termine: bool, article_sold: ?bool}
     */
    public function confirmerCash(string $transactionId, string $acteurId): array
    {
        $resultat = DB::transaction(function () use ($transactionId, $acteurId): array {
            $tx = Transaction::query()->lockForUpdate()->findOrFail($transactionId);
            if ($acteurId !== $tx->acheteur_id && $acteurId !== $tx->vendeur_id) {
                throw new RuntimeException('Seules les parties de la transaction peuvent confirmer.', 403);
            }
            if ($tx->mode_paiement !== Transaction::MODE_COD) {
                throw new RuntimeException('Transaction non concernée par le cash en main propre.', 409);
            }
            if ($tx->escrow_status === Transaction::ESCROW_CASH_COMPLETED) {
                return ['transaction' => $tx, 'deja_confirme' => true, 'termine' => true, 'transition' => false];
            }
            $this->assertCashOuverte($tx);
            if ($tx->rendez_vous_accepte_at === null) {
                throw new RuntimeException('Rendez-vous non accepté : confirmation impossible.', 409);
            }

            $colonne = $acteurId === $tx->acheteur_id ? 'cash_confirme_acheteur_at' : 'cash_confirme_vendeur_at';
            if ($tx->{$colonne} !== null) {
                return ['transaction' => $tx, 'deja_confirme' => true, 'termine' => false, 'transition' => false];
            }

            $tx->update([$colonne => now()]);
            $this->auditer(
                $tx->id,
                $colonne === 'cash_confirme_acheteur_at' ? self::ACTION_CONFIRMATION_ACHETEUR : self::ACTION_CONFIRMATION_VENDEUR,
                $acteurId,
            );

            $termine = $tx->cash_confirme_acheteur_at !== null && $tx->cash_confirme_vendeur_at !== null;
            if ($termine) {
                $tx->update(['escrow_status' => Transaction::ESCROW_CASH_COMPLETED]);
                $this->auditer($tx->id, self::ACTION_TERMINE, $acteurId, ['article_id' => $tx->article_id]);
            }

            return ['transaction' => $tx->refresh(), 'deja_confirme' => false, 'termine' => $termine, 'transition' => true];
        });

        // Appel interne hors transaction ouverte (jamais d'HTTP dans une TX PG).
        $articleSold = null;
        $tx = $resultat['transaction'];
        if ($resultat['transition'] && $resultat['termine']) {
            if ($tx->article_id !== null) {
                try {
                    $this->internal->setArticleStatut((string) $tx->article_id, 'sold');
                    $articleSold = true;
                } catch (\Throwable $e) {
                    // La transaction cash reste valide : l'article sera régularisé.
                    Log::error('[Cash] Article non marqué sold après confirmation', [
                        'transaction_id' => $tx->id,
                        'error' => $e->getMessage(),
                    ]);
                    $articleSold = false;
                }
            }

            // Clôture : une notification par partie, jamais bloquante.
            foreach ([$tx->acheteur_id, $tx->vendeur_id] as $partie) {
                $this->notifier($partie, fn (object $utilisateur) => $this->brevo->cashClotureEmail(
                    $utilisateur, (string) $tx->point_rendez_vous, $this->dateLisible($tx),
                ));
            }
        }

        return [
            'transaction' => $tx,
            'deja_confirme' => $resultat['deja_confirme'],
            'termine' => $resultat['termine'],
            'article_sold' => $articleSold,
        ];
    }

    private function assertCashOuverte(Transaction $tx): void
    {
        if ($tx->mode_paiement !== Transaction::MODE_COD) {
            throw new RuntimeException('Transaction non concernée par le cash en main propre.', 409);
        }
        if ($tx->escrow_status !== Transaction::ESCROW_INITIATED) {
            throw new RuntimeException('Transaction terminée : aucune action possible.', 409);
        }
    }

    /** Piste d'audit persistante : aucun secret, aucune donnée bancaire. */
    private function auditer(string $transactionId, string $action, string $acteurId, array $metadata = []): void
    {
        DB::table('escrow_audit_logs')->insert([
            'transaction_id' => $transactionId,
            'action' => $action,
            'acteur_id' => $acteurId !== '' ? $acteurId : null,
            'metadata' => $metadata === [] ? null : json_encode($metadata, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'created_at' => now(),
        ]);
    }

    /**
     * Notification best-effort : résout l'adresse par l'API interne signée,
     * logge l'échec sans donnée sensible, et ne casse JAMAIS la transition
     * déjà committée.
     */
    private function notifier(string $userId, callable $envoi): void
    {
        try {
            $utilisateur = $this->internal->getUser($userId);
            $email = (string) ($utilisateur['email'] ?? '');
            if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                Log::warning('[Cash] Notification non envoyée : destinataire sans e-mail valide', ['user_id' => $userId]);

                return;
            }
            if (! $envoi((object) $utilisateur)) {
                Log::warning('[Cash] Échec d’envoi de la notification', ['user_id' => $userId]);
            }
        } catch (\Throwable $e) {
            Log::warning('[Cash] Notification impossible', ['user_id' => $userId, 'error' => $e->getMessage()]);
        }
    }

    private function dateLisible(Transaction $tx): string
    {
        return $tx->rendez_vous_at?->format('d/m/Y à H:i') ?? '';
    }
}
