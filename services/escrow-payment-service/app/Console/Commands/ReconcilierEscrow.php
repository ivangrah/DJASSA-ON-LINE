<?php

namespace App\Console\Commands;

use App\Models\Reconciliation;
use App\Models\Remboursement;
use App\Models\Reversement;
use App\Models\Transaction;
use App\Services\BrevoNotificationService;
use App\Services\EscrowService;
use App\Services\GeniusPayService;
use App\Services\InternalApiClient;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Réconciliation du séquestre local avec l'état réel chez GeniusPay.
 *
 * Lecture seule par défaut. --corriger n'applique que des alignements sûrs :
 * aucun appel de libération, de remboursement ou de reversement n'est émis,
 * donc aucun mouvement d'argent n'est déclenché par cette commande.
 * Aucun PIN ni secret n'est journalisé.
 */
class ReconcilierEscrow extends Command
{
    protected $signature = 'escrow:reconcilier
        {--corriger : applique uniquement les corrections sûres (aucun mouvement d’argent)}
        {--jours=30 : fenêtre d’analyse des transactions non terminales}';

    protected $description = 'Réconcilie l’état local du séquestre (transactions, remboursements, reversements) avec GeniusPay.';

    // Actions du rapport.
    private const ACTION_AUCUNE = 'aucune';
    private const ACTION_MARQUER_HELD = 'marquer_held';
    private const ACTION_MARQUER_ECHEC = 'marquer_echec';
    private const ACTION_CONFIRMER_REMBOURSEMENT = 'confirmer_remboursement';
    private const ACTION_MARQUER_REMBOURSEMENT_ECHOUE = 'marquer_remboursement_echoue';
    private const ACTION_MARQUER_REVERSEMENT_REUSSI = 'marquer_reversement_reussi';
    private const ACTION_MARQUER_REVERSEMENT_ECHOUE = 'marquer_reversement_echoue';
    private const ACTION_VERIFICATION_MANUELLE = 'verification_manuelle';

    private string $runId;

    private bool $corriger = false;

    /** @var array<string, int> */
    private array $compteurs = [];

    /** @var array<int, array<int, string>> */
    private array $lignes = [];

    public function handle(
        GeniusPayService $geniusPay,
        EscrowService $escrow,
        InternalApiClient $internal,
        BrevoNotificationService $notifications,
    ): int {
        $this->runId = (string) Str::uuid();
        $this->corriger = (bool) $this->option('corriger');
        $this->compteurs = ['concordant' => 0, 'en_attente' => 0, 'divergent' => 0, 'non_verifiable' => 0, 'corrigees' => 0];
        $this->lignes = [];
        $jours = max(1, (int) $this->option('jours'));

        $this->info(sprintf(
            'Réconciliation %s des %d derniers jours (run %s).',
            $this->corriger ? 'avec corrections sûres' : 'en lecture seule',
            $jours,
            $this->runId
        ));

        $this->reconcilierTransactions($geniusPay, $escrow, $internal, $notifications, $jours);
        $this->reconcilierRemboursements($geniusPay, $escrow);
        $this->reconcilierReversements($geniusPay);

        if ($this->lignes !== []) {
            $this->table(['Entité', 'Référence', 'Local', 'Distant', 'État', 'Action'], $this->lignes);
        }

        $this->newLine();
        $this->line(sprintf(
            'concordant : %d · en attente : %d · divergent : %d · non vérifiable : %d · corrigées : %d',
            $this->compteurs['concordant'],
            $this->compteurs['en_attente'],
            $this->compteurs['divergent'],
            $this->compteurs['non_verifiable'],
            $this->compteurs['corrigees'],
        ));

        Log::info('[Réconciliation] Rapport terminé', [
            'run_id' => $this->runId,
            'mode' => $this->corriger ? 'correction' : 'dry_run',
            'jours' => $jours,
        ] + $this->compteurs);

        return self::SUCCESS;
    }

    /* ------------------------------------------------------------------
     |  Transactions non terminales récentes
     * ------------------------------------------------------------------ */

    private function reconcilierTransactions(
        GeniusPayService $geniusPay,
        EscrowService $escrow,
        InternalApiClient $internal,
        BrevoNotificationService $notifications,
        int $jours,
    ): void {
        Transaction::query()
            ->whereIn('escrow_status', [Transaction::ESCROW_INITIATED, Transaction::ESCROW_HELD, Transaction::ESCROW_DISPUTED])
            ->where('created_at', '>=', now()->subDays($jours))
            ->chunkById(100, function ($transactions) use ($geniusPay, $escrow, $internal, $notifications): void {
                foreach ($transactions as $transaction) {
                    $this->examinerTransaction($transaction, $geniusPay, $escrow, $internal, $notifications);
                }
            });
    }

    private function examinerTransaction(
        Transaction $transaction,
        GeniusPayService $geniusPay,
        EscrowService $escrow,
        InternalApiClient $internal,
        BrevoNotificationService $notifications,
    ): void {
        $reference = (string) ($transaction->geniuspay_ref ?? '');
        $local = $transaction->escrow_status;

        if ($reference === '') {
            $this->enregistrer('transaction', $transaction->id, null, $local, null, 'non_verifiable', null, self::ACTION_AUCUNE, false, 'Référence GeniusPay absente.');

            return;
        }

        $distant = $geniusPay->consulterOperation('paiement', $reference);
        [$classification, $action, $gravite, $message] = $this->classerTransaction($local, $distant['statut']);

        // Un montant distant différent interdit toute correction, même si le statut semble bon.
        if ($classification !== 'non_verifiable' && $this->montantIncoherent($distant['montant'], $transaction->montant_total)) {
            [$classification, $action, $gravite, $message] = ['divergent', self::ACTION_VERIFICATION_MANUELLE, 'critique', 'Montant distant incohérent avec la transaction locale.'];
        }

        $appliquee = false;
        if ($this->corriger && $classification === 'divergent' && $action !== self::ACTION_AUCUNE) {
            try {
                $appliquee = $this->appliquerCorrectionTransaction($transaction, $action, $escrow, $internal, $notifications);
            } catch (Throwable $e) {
                Log::error('[Réconciliation] Correction de transaction impossible', [
                    'run_id' => $this->runId,
                    'transaction_id' => $transaction->id,
                    'action' => $action,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        $this->enregistrer('transaction', $transaction->id, $reference, $local, $this->libelleDistant($distant), $classification, $gravite, $action, $appliquee, $message);
    }

    /**
     * @return array{0: string, 1: string, 2: ?string, 3: string} [classification, action, gravité, message]
     */
    private function classerTransaction(string $local, string $distant): array
    {
        if (in_array($distant, ['indisponible', 'introuvable', 'inconnu'], true)) {
            return ['non_verifiable', self::ACTION_AUCUNE, null, 'État distant non vérifiable ('.$distant.').'];
        }

        if ($local === Transaction::ESCROW_INITIATED) {
            return match ($distant) {
                'retenu' => ['divergent', self::ACTION_MARQUER_HELD, 'avertissement', 'Paiement confirmé chez GeniusPay : webhook manqué probable.'],
                'echoue' => ['divergent', self::ACTION_MARQUER_ECHEC, 'avertissement', 'Paiement échoué chez GeniusPay : webhook manqué probable.'],
                'en_attente' => ['en_attente', self::ACTION_AUCUNE, null, 'Paiement encore en attente chez GeniusPay.'],
                default => ['divergent', self::ACTION_VERIFICATION_MANUELLE, 'critique', 'GeniusPay indique '.$distant.' alors que la transaction est seulement initiée.'],
            };
        }

        // held | disputed : les fonds sont censés être bloqués des deux côtés.
        return match ($distant) {
            'retenu' => ['concordant', self::ACTION_AUCUNE, null, 'Fonds bloqués des deux côtés.'],
            'en_attente' => ['divergent', self::ACTION_AUCUNE, 'avertissement', 'GeniusPay n’a pas encore confirmé la retenue.'],
            default => ['divergent', self::ACTION_VERIFICATION_MANUELLE, 'critique', 'GeniusPay indique '.$distant.' alors que les fonds sont marqués bloqués localement.'],
        };
    }

    /**
     * Corrections sûres uniquement : jamais de libération, remboursement ni
     * reversement. Retourne true si la correction a été appliquée.
     */
    private function appliquerCorrectionTransaction(
        Transaction $transaction,
        string $action,
        EscrowService $escrow,
        InternalApiClient $internal,
        BrevoNotificationService $notifications,
    ): bool {
        $transaction->refresh();

        if ($transaction->escrow_status !== Transaction::ESCROW_INITIATED) {
            return false; // un webhook a déjà fait avancer l'état entre-temps
        }

        if ($action === self::ACTION_MARQUER_HELD) {
            try {
                $pin = $escrow->marquerHeld($transaction);
            } catch (RuntimeException $e) {
                Log::warning('[Réconciliation] Retenue non appliquée', [
                    'transaction_id' => $transaction->id,
                    'motif' => $e->getMessage(),
                ]);

                return false;
            }

            if ($pin !== null) {
                $this->notifierPin($transaction, $pin, $internal, $notifications);
            }
            unset($pin);

            return true;
        }

        if ($action === self::ACTION_MARQUER_ECHEC) {
            $escrow->marquerEchec($transaction);

            return true;
        }

        return false;
    }

    /**
     * Le PIN régénéré n'est jamais journalisé : il part uniquement vers
     * l'e-mail de l'acheteur, comme le ferait le webhook manqué.
     */
    private function notifierPin(
        Transaction $transaction,
        string $pin,
        InternalApiClient $internal,
        BrevoNotificationService $notifications,
    ): void {
        try {
            $acheteur = $internal->getUser($transaction->acheteur_id);
            if (empty($acheteur['email'])) {
                Log::error('[Réconciliation] Code de remise régénéré mais acheteur sans e-mail', ['transaction_id' => $transaction->id]);

                return;
            }

            if (! $notifications->pinEscrowEmail((object) $acheteur, $pin, (float) $transaction->montant, 'Article Djassa Online')) {
                Log::error('[Réconciliation] Code de remise régénéré mais e-mail non envoyé', ['transaction_id' => $transaction->id]);
            }
        } catch (Throwable $e) {
            Log::error('[Réconciliation] Code de remise régénéré mais notification impossible', [
                'transaction_id' => $transaction->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /* ------------------------------------------------------------------
     |  Remboursements en attente
     * ------------------------------------------------------------------ */

    private function reconcilierRemboursements(GeniusPayService $geniusPay, EscrowService $escrow): void
    {
        Remboursement::query()
            ->whereIn('statut', [Remboursement::STATUT_DEMANDE, Remboursement::STATUT_INCONNU])
            ->chunkById(100, function ($remboursements) use ($geniusPay, $escrow): void {
                foreach ($remboursements as $remboursement) {
                    $this->examinerRemboursement($remboursement, $geniusPay, $escrow);
                }
            });
    }

    private function examinerRemboursement(Remboursement $remboursement, GeniusPayService $geniusPay, EscrowService $escrow): void
    {
        // Doc legacy : aucun GET refund dédié → relecture du paiement d'origine.
        // La référence consultée est donc la MTX (Transaction.geniuspay_ref),
        // jamais la refund_reference TXN du remboursement.
        $reference = (string) (Transaction::query()->whereKey($remboursement->transaction_id)->value('geniuspay_ref') ?? '');
        $local = $remboursement->statut;

        if ($reference === '') {
            $this->enregistrer('remboursement', $remboursement->id, null, $local, null, 'non_verifiable', null, self::ACTION_AUCUNE, false, 'Référence du paiement d\'origine absente : vérification manuelle chez GeniusPay.');

            return;
        }

        $distant = $geniusPay->consulterOperation('remboursement', $reference);

        [$classification, $action, $gravite, $message] = match ($distant['statut']) {
            'indisponible', 'introuvable', 'inconnu' => ['non_verifiable', self::ACTION_AUCUNE, null, 'État distant non vérifiable ('.$distant['statut'].').'],
            'en_attente' => ['en_attente', self::ACTION_AUCUNE, null, 'Remboursement encore en attente chez GeniusPay.'],
            'reussi' => ['divergent', self::ACTION_CONFIRMER_REMBOURSEMENT, 'avertissement', 'Remboursement réussi chez GeniusPay : confirmation locale manquante.'],
            'echoue' => ['divergent', self::ACTION_MARQUER_REMBOURSEMENT_ECHOUE, 'avertissement', 'Remboursement échoué chez GeniusPay : statut local non aligné.'],
            default => ['non_verifiable', self::ACTION_AUCUNE, null, 'Statut distant inexploitable ('.$distant['statut'].').'],
        };

        if ($classification === 'divergent' && $this->montantIncoherent($distant['montant'], (float) $remboursement->montant)) {
            [$classification, $action, $gravite, $message] = ['divergent', self::ACTION_VERIFICATION_MANUELLE, 'critique', 'Montant distant incohérent avec le remboursement local.'];
        }

        $appliquee = false;
        if ($this->corriger && $classification === 'divergent' && $action !== self::ACTION_AUCUNE) {
            try {
                $appliquee = $this->appliquerCorrectionRemboursement($remboursement, $action, $escrow);
            } catch (Throwable $e) {
                Log::error('[Réconciliation] Correction de remboursement impossible', [
                    'run_id' => $this->runId,
                    'remboursement_id' => $remboursement->id,
                    'action' => $action,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        $this->enregistrer('remboursement', $remboursement->id, $reference, $local, $this->libelleDistant($distant), $classification, $gravite, $action, $appliquee, $message);
    }

    private function appliquerCorrectionRemboursement(Remboursement $remboursement, string $action, EscrowService $escrow): bool
    {
        return DB::transaction(function () use ($remboursement, $action, $escrow): bool {
            /** @var ?Remboursement $r */
            $r = Remboursement::query()->lockForUpdate()->find($remboursement->id);
            if (! $r || ! in_array($r->statut, [Remboursement::STATUT_DEMANDE, Remboursement::STATUT_INCONNU], true)) {
                return false;
            }

            if ($action === self::ACTION_CONFIRMER_REMBOURSEMENT) {
                $transaction = Transaction::find($r->transaction_id);
                if (! $transaction) {
                    Log::error('[Réconciliation] Remboursement orphelin', ['remboursement_id' => $r->id]);

                    return false;
                }

                // Même règle de comptage que le webhook : jamais deux fois le même montant.
                return $escrow->confirmerRemboursementParWebhook($transaction, $r->geniuspay_refund_ref) !== null;
            }

            if ($action === self::ACTION_MARQUER_REMBOURSEMENT_ECHOUE) {
                $r->update(['statut' => Remboursement::STATUT_ECHOUE, 'message' => 'Échec confirmé par réconciliation GeniusPay']);

                return true;
            }

            return false;
        });
    }

    /* ------------------------------------------------------------------
     |  Reversements en attente
     * ------------------------------------------------------------------ */

    private function reconcilierReversements(GeniusPayService $geniusPay): void
    {
        Reversement::query()
            ->whereIn('statut', [Reversement::STATUT_DEMANDE, Reversement::STATUT_INCONNU])
            ->chunkById(100, function ($reversements) use ($geniusPay): void {
                foreach ($reversements as $reversement) {
                    $this->examinerReversement($reversement, $geniusPay);
                }
            });
    }

    private function examinerReversement(Reversement $reversement, GeniusPayService $geniusPay): void
    {
        $reference = (string) ($reversement->payout_ref ?? '');
        $local = $reversement->statut;

        if ($reference === '') {
            $this->enregistrer('reversement', $reversement->id, null, $local, null, 'non_verifiable', null, self::ACTION_AUCUNE, false, 'Référence de reversement absente : vérification manuelle chez GeniusPay.');

            return;
        }

        $distant = $geniusPay->consulterOperation('reversement', $reference);

        [$classification, $action, $gravite, $message] = match ($distant['statut']) {
            'indisponible', 'introuvable', 'inconnu' => ['non_verifiable', self::ACTION_AUCUNE, null, 'État distant non vérifiable ('.$distant['statut'].').'],
            'en_attente' => ['en_attente', self::ACTION_AUCUNE, null, 'Reversement encore en attente chez GeniusPay.'],
            'reussi' => ['divergent', self::ACTION_MARQUER_REVERSEMENT_REUSSI, 'avertissement', 'Reversement réussi chez GeniusPay : statut local non aligné.'],
            'echoue' => ['divergent', self::ACTION_MARQUER_REVERSEMENT_ECHOUE, 'avertissement', 'Reversement échoué chez GeniusPay : statut local non aligné.'],
            default => ['non_verifiable', self::ACTION_AUCUNE, null, 'Statut distant inexploitable ('.$distant['statut'].').'],
        };

        if ($classification === 'divergent' && $this->montantIncoherent($distant['montant'], (float) $reversement->montant)) {
            [$classification, $action, $gravite, $message] = ['divergent', self::ACTION_VERIFICATION_MANUELLE, 'critique', 'Montant distant incohérent avec le reversement local.'];
        }

        $appliquee = false;
        if ($this->corriger && $classification === 'divergent' && $action !== self::ACTION_AUCUNE) {
            try {
                $appliquee = $this->appliquerCorrectionReversement($reversement, $action);
            } catch (Throwable $e) {
                Log::error('[Réconciliation] Correction de reversement impossible', [
                    'run_id' => $this->runId,
                    'reversement_id' => $reversement->id,
                    'action' => $action,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        $this->enregistrer('reversement', $reversement->id, $reference, $local, $this->libelleDistant($distant), $classification, $gravite, $action, $appliquee, $message);
    }

    private function appliquerCorrectionReversement(Reversement $reversement, string $action): bool
    {
        return DB::transaction(function () use ($reversement, $action): bool {
            /** @var ?Reversement $r */
            $r = Reversement::query()->lockForUpdate()->find($reversement->id);
            if (! $r || ! in_array($r->statut, [Reversement::STATUT_DEMANDE, Reversement::STATUT_INCONNU], true)) {
                return false;
            }

            if ($action === self::ACTION_MARQUER_REVERSEMENT_REUSSI) {
                $r->update(['statut' => Reversement::STATUT_REUSSI, 'message' => null]);

                return true;
            }

            if ($action === self::ACTION_MARQUER_REVERSEMENT_ECHOUE) {
                $r->update(['statut' => Reversement::STATUT_ECHOUE, 'message' => 'Échec confirmé par réconciliation GeniusPay']);

                return true;
            }

            return false;
        });
    }

    /* ------------------------------------------------------------------
     |  Rapport
     * ------------------------------------------------------------------ */

    /** Compare le montant distant (FCFA) au montant local, sans tolérance de flottant. */
    private function montantIncoherent(?float $montantDistant, ?float $montantLocal): bool
    {
        if ($montantDistant === null || $montantLocal === null) {
            return false; // montant non fourni par l'API : on ne devine pas
        }

        return abs($montantDistant - $montantLocal) > 0.005;
    }

    /** @param array<string, mixed> $distant */
    private function libelleDistant(array $distant): ?string
    {
        $libelle = $distant['statut_distant'] ?? $distant['statut'];

        return is_string($libelle) && $libelle !== '' ? $libelle : null;
    }

    private function enregistrer(
        string $entite,
        string $entiteId,
        ?string $reference,
        string $statutLocal,
        ?string $statutDistant,
        string $classification,
        ?string $gravite,
        string $action,
        bool $appliquee,
        ?string $message,
    ): void {
        $this->compteurs[$classification] = ($this->compteurs[$classification] ?? 0) + 1;
        if ($appliquee) {
            $this->compteurs['corrigees']++;
        }

        Reconciliation::create([
            'run_id' => $this->runId,
            'executee_le' => now(),
            'mode' => $this->corriger ? 'correction' : 'dry_run',
            'entite' => $entite,
            'entite_id' => $entiteId,
            'reference' => $reference,
            'statut_local' => $statutLocal,
            'statut_distant' => $statutDistant,
            'classification' => $classification,
            'gravite' => $gravite,
            'action' => $action,
            'appliquee' => $appliquee,
            'message' => $message !== null ? mb_substr($message, 0, 255) : null,
        ]);

        $this->lignes[] = [
            $entite,
            $reference !== null ? mb_substr($reference, 0, 28) : '—',
            $statutLocal,
            $statutDistant ?? '—',
            $classification.($gravite === 'critique' ? ' (critique)' : ''),
            $action.($appliquee ? ' ✓' : ($this->corriger ? '' : ' (proposée)')),
        ];

        $contexte = [
            'run_id' => $this->runId,
            'entite' => $entite,
            'entite_id' => $entiteId,
            'reference' => $reference,
            'statut_local' => $statutLocal,
            'statut_distant' => $statutDistant,
            'action' => $action,
            'appliquee' => $appliquee,
            'message' => $message,
        ];

        if ($classification === 'divergent') {
            // Alerte structurée : aucune donnée secrète, aucun PIN.
            Log::error('[Réconciliation] Divergence détectée', $contexte + ['gravite' => $gravite ?? 'avertissement']);
        } elseif ($classification === 'non_verifiable') {
            Log::warning('[Réconciliation] Élément non vérifiable', $contexte);
        }
    }
}
