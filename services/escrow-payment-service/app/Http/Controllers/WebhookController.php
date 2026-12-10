<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Remboursement;
use App\Models\Reversement;
use App\Models\Transaction;
use App\Models\WebhookLog;
use App\Rules\MobileMoneyIvoirien;
use App\Services\BrevoNotificationService;
use App\Services\EscrowService;
use App\Services\GeniusPayService;
use App\Services\InternalApiClient;
use App\Services\RedisStreamPublisher;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Webhook GeniusPay.
 *
 * Garde-fous, dans cet ordre :
 *  1. signature HMAC-SHA256 sur le corps brut, avant tout traitement ;
 *  2. horodatage facultatif (anti-rejeu) avec tolérance configurable ;
 *  3. idempotence par (fournisseur, référence, identifiant d'événement) ;
 *  4. machine d'états : un événement tardif ou contradictoire est journalisé
 *     puis ignoré, jamais appliqué à un état terminal.
 */
class WebhookController extends Controller
{
    private const SUCCESS = ['success', 'successful', 'completed', 'payment.success', 'paid'];
    private const FAILURE = ['failed', 'failure', 'cancelled', 'canceled', 'error', 'payment.failed'];

    public function __construct(
        private readonly GeniusPayService $geniusPay,
        private readonly EscrowService $escrow,
        private readonly InternalApiClient $internal,
        private readonly RedisStreamPublisher $events,
        private readonly BrevoNotificationService $notifications,
    ) {
    }

    public function geniuspay(Request $request): JsonResponse
    {
        $raw = $request->getContent();
        $payload = json_decode($raw, true) ?: [];

        // Doc legacy : X-Webhook-Signature sur HMAC(timestamp + '.' + corps brut),
        // X-Webhook-Timestamp en header (anciens noms X-GeniusPay-* tolérés en
        // lecture). Timestamp absent = refus hors mock (dans verifyWebhookSignature).
        $signature = $request->header('X-Webhook-Signature') ?? $request->header('X-GeniusPay-Signature');
        $timestamp = $request->header('X-Webhook-Timestamp') ?? $request->header('X-GeniusPay-Timestamp')
            ?? $payload['timestamp'] ?? $payload['created_at'] ?? data_get($payload, 'data.timestamp');
        if (! $this->geniusPay->verifyWebhookSignature($raw, $signature, $timestamp !== null ? (string) $timestamp : null)) {
            Log::warning('[Webhook] Signature invalide');

            return response()->json(['message' => 'Signature invalide.'], 401);
        }
        if ($timestamp !== null && ! $this->geniusPay->verifyWebhookTimestamp((string) $timestamp)) {
            Log::warning('[Webhook] Horodatage hors tolérance', ['timestamp' => (string) $timestamp]);

            return response()->json(['message' => 'Horodatage hors tolérance.'], 401);
        }

        $candidats = $this->candidatsReference($payload);
        if ($candidats === []) {
            return response()->json(['message' => 'Référence manquante.'], 422);
        }

        $reference = $candidats[0];
        $eventId = (string) ($payload['event_id'] ?? $payload['id'] ?? hash('sha256', $raw));

        // Journal d'idempotence AVANT traitement : deux livraisons simultanées
        // du même événement ne peuvent pas produire deux effets (index unique).
        // insertOrIgnore (ON CONFLICT DO NOTHING) n'abandonne jamais la transaction.
        $log = [
            'id' => (string) Str::uuid(), 'fournisseur' => 'geniuspay', 'reference' => $reference,
            'event_id' => $eventId, 'payload_hash' => hash('sha256', $raw),
            'traite_le' => now(), 'created_at' => now(), 'updated_at' => now(),
        ];
        if (WebhookLog::query()->insertOrIgnore([$log]) === 0) {
            return response()->json(['received' => true, 'idempotent' => true]);
        }

        try {
            return $this->process($reference, $candidats, $payload);
        } catch (Throwable $e) {
            // Événement non traité : on retire la trace pour permettre un rejeu.
            WebhookLog::query()->where('id', $log['id'])->delete();

            throw $e;
        }
    }

    /** @param array<int, string> $candidats références possibles, la première sert de clé d'idempotence */
    private function process(string $reference, array $candidats, array $payload): JsonResponse
    {
        $type = $this->typeEvenement($payload);
        $status = strtolower(trim((string) ($payload['status'] ?? data_get($payload, 'data.status') ?? data_get($payload, 'data.transaction.status') ?? data_get($payload, 'data.payout.status') ?? '')));

        // COD direct vendeur : aucun encaissement COD ne transite par la
        // plateforme en v1 — webhook ignoré et loggé (trace WebhookLog
        // déjà insérée en amont + warning ci-dessous).
        if (str_starts_with($reference, 'DJASSA-COD-')) {
            Log::warning('[Webhook] Référence DJASSA-COD- ignorée (COD hors plateforme)', ['reference' => $reference]);

            return response()->json(['received' => true, 'ignored' => true, 'motif' => 'cod_hors_plateforme']);
        }

        // Abonnements Pro et livreur : l'activation est déléguée à
        // auth-subscription via événement, APRÈS contrôle obligatoire du
        // montant (centimes) et de la devise du webhook (SB-05/SM-15).
        if (str_starts_with($reference, 'DJASSA-PRO-') || str_starts_with($reference, 'DJASSA-LIV-')) {
            return $this->traiterAbonnement($reference, $candidats, $payload, $type, $status);
        }

        // Remboursement confirmé : jamais recompté, jamais requalifié.
        if ($this->estRemboursement($type, $status)) {
            return $this->traiterRemboursement($candidats, $payload);
        }

        // Reversement Mobile Money : succès ou échec définitif.
        if ($this->estReversement($type)) {
            return $this->traiterReversement($type, $candidats, $payload);
        }

        $transaction = $this->trouverTransaction($candidats);
        if (! $transaction) {
            return response()->json(['message' => 'Transaction inconnue.'], 404);
        }

        if ($this->estSuccesPaiement($type, $status)) {
            // P0 : montant ET devise obligatoires et conformes à la
            // transaction locale (centimes exacts) — absent ou divergent =
            // rejet explicite, aucun PIN minté, aucun changement d'état.
            if (! $this->montantDeviseCoherents($transaction->montant_total ?? $transaction->montant, $payload)) {
                Log::error('[Webhook] Montant/devise du webhook incohérents avec la transaction', [
                    'transaction_id' => $transaction->id,
                ]);

                return response()->json(['received' => true, 'ignored' => true, 'motif' => 'montant_incoherent']);
            }

            try {
                $pin = $this->escrow->marquerHeld($transaction);
            } catch (RuntimeException $e) {
                if ($e->getCode() === 500) {
                    // Erreur de configuration (ex. PIN_PEPPER invalide) : elle
                    // remonte — le journal d'idempotence est retiré en amont
                    // et GeniusPay peut rejouer l'événement une fois corrigé.
                    throw $e;
                }
                // Événement tardif (déjà failed/released/refunded) : jamais d'écrasement.
                Log::warning('[Webhook] payment.completed ignoré : état incompatible', [
                    'transaction_id' => $transaction->id,
                    'escrow_status' => $transaction->escrow_status,
                ]);

                return response()->json(['received' => true, 'ignored' => true, 'motif' => 'etat_incompatible']);
            }

            if ($pin !== null) {
                $acheteur = $this->internal->getUser($transaction->acheteur_id);
                if (! empty($acheteur['email'])) {
                    $this->notifications->pinEscrowEmail(
                        (object) $acheteur, $pin, (float) $transaction->montant, 'Article Djassa Online'
                    );
                }
                $this->events->publish('payment.held', [
                    'transaction_id' => $transaction->id, 'reference' => $reference,
                    'user_id' => $transaction->acheteur_id, 'acheteur_id' => $transaction->acheteur_id,
                    'vendeur_id' => $transaction->vendeur_id,
                ]);
            }

            return response()->json(['received' => true]);
        }

        if ($this->estEchecPaiement($type, $status)) {
            $this->escrow->marquerEchec($transaction);

            return response()->json(['received' => true]);
        }

        return response()->json(['received' => true, 'ignored' => true]);
    }

    /**
     * Activation abonnement (Pro : flux historique ; livreur : contrat figé
     * Lot 2 — payment.succeeded type=abonnement, formule=livreur, montant,
     * devise). Avant TOUTE publication d'activation : montant ET devise du
     * webhook obligatoires et égaux à l'attendu (montant de la transaction
     * abonnement converti en centimes, convention existante ; devise XOF).
     * Absent ou divergent = rejet 422 sans publication, loggé. L'idempotence
     * amont (WebhookLog) reste en place : un rejeu déjà traité est acquitté
     * sans republier.
     *
     * @param array<int, string> $candidats
     */
    private function traiterAbonnement(string $reference, array $candidats, array $payload, string $type, string $status): JsonResponse
    {
        $formule = str_starts_with($reference, 'DJASSA-LIV-') ? 'livreur' : 'pro';

        if (! $this->estSuccesPaiement($type, $status)) {
            $evenement = ['reference' => $reference, 'type' => 'abonnement', 'user_id' => $payload['user_id'] ?? null];
            if ($formule === 'livreur') {
                $evenement['formule'] = 'livreur';
            }
            $this->events->publish('payment.failed', $evenement);

            return response()->json(['received' => true, 'abonnement' => 'failed']);
        }

        $abonnementTx = $this->trouverTransactionAbonnement($candidats);
        if (! $this->montantDeviseAbonnementCoherents($abonnementTx, $payload)) {
            Log::warning('[Webhook] Activation abonnement rejetée : montant/devise incohérents ou absents', [
                'reference' => $reference,
                'formule' => $formule,
            ]);

            return response()->json(['message' => 'Montant ou devise du webhook incohérent.'], 422);
        }

        // Identifiants cibles pour notification-chat (aucun PIN dans l'événement).
        $evenement = [
            'reference' => $reference, 'type' => 'abonnement',
            'user_id' => $abonnementTx?->acheteur_id,
            'acheteur_id' => $abonnementTx?->acheteur_id,
            'vendeur_id' => $abonnementTx?->vendeur_id,
            'payload' => $payload,
        ];
        if ($formule === 'livreur') {
            $montantFcfa = (float) ($abonnementTx->montant_total ?? $abonnementTx->montant);
            $evenement['formule'] = 'livreur';
            $evenement['montant'] = number_format($montantFcfa, 2, '.', '');
            $evenement['montant_centimes'] = $this->geniusPay->fcfaVersCentimes($montantFcfa);
            $evenement['devise'] = 'XOF';
        }
        $this->events->publish('payment.succeeded', $evenement);

        return response()->json(['received' => true, 'abonnement' => 'active']);
    }

    /**
     * Transaction abonnement par référence GeniusPay ou clé d'idempotence
     * déterministe du checkout interne (DJASSA-PRO-/DJASSA-LIV-…).
     *
     * @param array<int, string> $candidats
     */
    private function trouverTransactionAbonnement(array $candidats): ?Transaction
    {
        return Transaction::query()
            ->whereIn('geniuspay_ref', $candidats)
            ->orWhereIn('idempotency_key', $candidats)
            ->first();
    }

    /**
     * Contrôle obligatoire avant activation abonnement : montant webhook
     * (centimes, convention existante montantCoherent) égal au montant de la
     * transaction abonnement converti en centimes, devise XOF. Tout absent
     * ou divergent = false (fail-closed, aussi si la transaction est introuvable).
     */
    private function montantDeviseAbonnementCoherents(?Transaction $transaction, array $payload): bool
    {
        if ($transaction === null) {
            return false;
        }

        return $this->montantDeviseCoherents($transaction->montant_total ?? $transaction->montant, $payload);
    }

    /** @param array<int, string> $candidats */
    private function traiterRemboursement(array $candidats, array $payload): JsonResponse
    {
        $transaction = $this->trouverTransaction($candidats);
        if (! $transaction) {
            // La référence peut être celle du remboursement, pas du paiement.
            $remboursement = Remboursement::query()->whereIn('geniuspay_refund_ref', $candidats)->first();
            $transaction = $remboursement ? Transaction::find($remboursement->transaction_id) : null;
        }
        if (! $transaction) {
            Log::warning('[Webhook] payment.refunded : transaction inconnue');

            return response()->json(['message' => 'Transaction inconnue.'], 404);
        }

        $referenceGeniusPay = $this->premiereValeur($payload, [
            'refund_reference', 'data.refund_reference', 'refund_id', 'data.refund_id',
        ]);

        // P0 : montant (centimes) ET devise obligatoires dans le payload ;
        // l'égalité au remboursement LOCAL est vérifiée dans le service,
        // sous verrou, avant tout comptage (422 si divergent).
        $centimesWebhook = $this->centimesDepuisPayload($payload);
        $deviseWebhook = $this->deviseDepuisPayload($payload);
        // Payload doc : montant XOF entier sous data.transaction.amount, sans
        // champ devise → XOF par contrat legacy ; conversion en centimes pour
        // l'appel interne existant (EscrowService, signature inchangée).
        $docEntierRemboursement = $this->montantEntierDocDepuisPayload($payload);
        if ($docEntierRemboursement !== null) {
            $centimesWebhook = $docEntierRemboursement * 100;
            $deviseWebhook ??= 'XOF';
        }
        if ($centimesWebhook === null || $deviseWebhook === null) {
            Log::warning('[Webhook] payment.refunded rejeté : montant ou devise absent', [
                'transaction_id' => $transaction->id,
            ]);

            return response()->json(['message' => 'Montant ou devise du webhook incohérent.'], 422);
        }

        try {
            $remboursement = $this->escrow->confirmerRemboursementParWebhook($transaction, $referenceGeniusPay, $centimesWebhook, $deviseWebhook);
        } catch (RuntimeException $e) {
            if ($e->getCode() !== 422) {
                throw $e;
            }
            Log::warning('[Webhook] payment.refunded rejeté : montant/devise incohérents', [
                'transaction_id' => $transaction->id,
            ]);

            return response()->json(['message' => 'Montant ou devise du webhook incohérent.'], 422);
        }
        if (! $remboursement) {
            return response()->json(['received' => true, 'ignored' => true]);
        }

        return response()->json(['received' => true, 'remboursement' => $remboursement->statut]);
    }

    /** @param array<int, string> $candidats */
    private function traiterReversement(string $type, array $candidats, array $payload): JsonResponse
    {
        // Numéro Mobile Money éventuellement exposé : validé avant tout
        // changement, jamais journalisé en clair. Un numéro masqué n'est pas rejeté.
        $numero = $this->premiereValeur($payload, [
            'recipient.phone', 'recipient.numero', 'data.recipient.phone', 'data.recipient.numero',
            'phone', 'telephone', 'data.phone',
        ]);
        if ($numero !== null && ! str_contains($numero, '*') && ! MobileMoneyIvoirien::valide($numero)) {
            Log::warning('[Webhook] Numéro Mobile Money invalide', ['numero' => MobileMoneyIvoirien::masquer($numero)]);

            return response()->json(['message' => 'Numéro Mobile Money invalide.'], 422);
        }

        $reversement = $this->trouverReversement($candidats);
        if (! $reversement) {
            Log::warning('[Webhook] Reversement inconnu');

            return response()->json(['message' => 'Reversement inconnu.'], 404);
        }

        // P0 : montant (centimes) ET devise obligatoires, égaux au
        // reversement local — absent ou divergent = 422, aucun état changé.
        if (! $this->montantDeviseCoherents($reversement->montant, $payload)) {
            Log::warning('[Webhook] Reversement rejeté : montant/devise incohérents ou absents', [
                'reversement_id' => $reversement->id,
            ]);

            return response()->json(['message' => 'Montant ou devise du webhook incohérent.'], 422);
        }

        $succes = in_array($type, ['payout.completed', 'payout.success', 'payout.succeeded'], true);
        $referencePayout = $this->premiereValeur($payload, [
            'payout_reference', 'data.payout_reference', 'reference', 'data.reference',
        ]);

        // Transaction courte : transition d'état uniquement, aucun HTTP.
        // La compensation wallet (HTTP auth) part après le commit.
        $resultat = DB::transaction(function () use ($reversement, $succes, $referencePayout, $payload): array {
            /** @var Reversement $r */
            $r = Reversement::query()->lockForUpdate()->findOrFail($reversement->id);

            if (in_array($r->statut, [Reversement::STATUT_REUSSI, Reversement::STATUT_ECHOUE], true)) {
                // État terminal : jamais de retour en arrière, même dans le désordre.
                if ($succes && $r->statut === Reversement::STATUT_REUSSI) {
                    if ($referencePayout !== null && $r->payout_ref === null) {
                        $r->update(['payout_ref' => $referencePayout]);
                    }

                    return ['response' => response()->json(['received' => true, 'idempotent' => true]), 'a_compenser' => false, 'reversement' => $r];
                }
                if (! $succes && $r->statut === Reversement::STATUT_ECHOUE) {
                    // Reprise de la compensation si elle n'a pas abouti.
                    return ['response' => response()->json(['received' => true, 'idempotent' => true]), 'a_compenser' => true, 'reversement' => $r];
                }

                Log::warning('[Webhook] Événement de reversement contradictoire ignoré', [
                    'reversement_id' => $r->id,
                    'statut' => $r->statut,
                    'evenement' => $succes ? 'payout.completed' : 'payout.failed',
                ]);

                return ['response' => response()->json(['received' => true, 'ignored' => true, 'motif' => 'etat_terminal']), 'a_compenser' => false, 'reversement' => $r];
            }

            $r->update($succes
                ? ['statut' => Reversement::STATUT_REUSSI, 'payout_ref' => $referencePayout ?? $r->payout_ref, 'message' => null]
                : [
                    'statut' => Reversement::STATUT_ECHOUE,
                    'message' => $this->messageEchecReversement($payload),
                ]);

            return [
                'response' => response()->json(['received' => true, 'statut' => $r->refresh()->statut]),
                'a_compenser' => ! $succes,
                'reversement' => $r,
            ];
        });

        // Hors transaction : compensation uniquement sur échec confirmé.
        // Un `inconnu` devenu `reussi` ne recrédite jamais (le débit
        // wallet tient lieu de règlement), un échec confirmé rend le
        // wallet une seule fois — rejouable si l'appel auth échoue.
        if ($resultat['a_compenser']) {
            $this->escrow->compenserReversementEchoue($resultat['reversement']);
        }

        return $resultat['response'];
    }

    private function typeEvenement(array $payload): string
    {
        $type = $payload['event'] ?? $payload['type'] ?? $payload['event_type']
            ?? data_get($payload, 'data.event') ?? data_get($payload, 'data.type') ?? '';

        return strtolower(trim((string) $type));
    }

    /** Message d'échec du reversement, borné et jamais non textuel. */
    private function messageEchecReversement(array $payload): string
    {
        $message = $payload['message'] ?? data_get($payload, 'data.message');

        return is_string($message) && $message !== ''
            ? mb_substr($message, 0, 255)
            : 'Échec du reversement GeniusPay';
    }

    private function estSuccesPaiement(string $type, string $status): bool
    {
        return in_array($type, ['payment.completed', 'payment.success', 'payment.succeeded'], true)
            || in_array($status, self::SUCCESS, true);
    }

    private function estEchecPaiement(string $type, string $status): bool
    {
        return $type === 'payment.failed' || in_array($status, self::FAILURE, true);
    }

    private function estRemboursement(string $type, string $status): bool
    {
        return in_array($type, ['payment.refunded', 'refund.completed', 'refund.succeeded'], true)
            || $status === 'refunded';
    }

    private function estReversement(string $type): bool
    {
        return in_array($type, ['payout.completed', 'payout.failed', 'payout.success', 'payout.succeeded'], true);
    }

    /** Références exploitables du payload, sans doublon et sans valeur vide. */
    private function candidatsReference(array $payload): array
    {
        $valeurs = [
            $payload['reference'] ?? null,
            $payload['geniuspay_ref'] ?? null,
            $payload['payment_reference'] ?? null,
            $payload['payout_reference'] ?? null,
            $payload['refund_reference'] ?? null,
            data_get($payload, 'data.reference'),
            data_get($payload, 'data.geniuspay_ref'),
            data_get($payload, 'data.payment_reference'),
            data_get($payload, 'data.payout_reference'),
            data_get($payload, 'data.refund_reference'),
            // Payload doc legacy : data.transaction{reference MTX-…} ; payout doc : data.payout{reference PYT-…}.
            data_get($payload, 'data.transaction.reference'),
            data_get($payload, 'data.transaction.refund_reference'),
            data_get($payload, 'data.payout.reference'),
        ];

        $candidats = [];
        foreach ($valeurs as $valeur) {
            if (is_string($valeur) && trim($valeur) !== '') {
                $candidats[] = trim($valeur);
            }
        }

        return array_values(array_unique($candidats));
    }

    /** Première valeur texte non vide parmi des chemins de payload. */
    private function premiereValeur(array $payload, array $chemins): ?string
    {
        foreach ($chemins as $chemin) {
            $valeur = data_get($payload, $chemin);
            if (is_string($valeur) && trim($valeur) !== '') {
                return trim($valeur);
            }
            if (is_int($valeur) || is_float($valeur)) {
                return (string) $valeur;
            }
        }

        return null;
    }

    /** @param array<int, string> $candidats */
    private function trouverTransaction(array $candidats): ?Transaction
    {
        foreach ($candidats as $reference) {
            $transaction = Transaction::where('geniuspay_ref', $reference)->first();
            if ($transaction) {
                return $transaction;
            }
            if (preg_match('/^DJASSA-[A-Z_]+-([0-9a-f-]{36})$/i', $reference, $m)) {
                $transaction = Transaction::find($m[1]);
                if ($transaction) {
                    return $transaction;
                }
            }
        }

        return null;
    }

    /** @param array<int, string> $candidats */
    private function trouverReversement(array $candidats): ?Reversement
    {
        foreach ($candidats as $reference) {
            $reversement = Reversement::query()->where('payout_ref', $reference)->first();
            if ($reversement) {
                return $reversement;
            }

            // Référence locale émise par le service : DJASSA-PAYOUT-{ROLE}-{transaction}.
            if (preg_match('/^DJASSA-PAYOUT-(VENDEUR|LIVREUR)-([0-9a-f-]{36})$/i', $reference, $m)) {
                $reversement = Reversement::query()
                    ->where('transaction_id', $m[2])
                    ->where('role_beneficiaire', strtolower($m[1]))
                    ->orderByDesc('created_at')
                    ->first();
                if ($reversement) {
                    return $reversement;
                }
            }

            $transaction = $this->trouverTransaction([$reference]);
            if ($transaction) {
                $actifs = Reversement::query()
                    ->where('transaction_id', $transaction->id)
                    ->whereIn('statut', [Reversement::STATUT_DEMANDE, Reversement::STATUT_INCONNU, Reversement::STATUT_REUSSI])
                    ->orderByDesc('created_at')
                    ->get();
                // Un seul candidat possible : jamais d'ambiguïté sur qui est payé.
                if ($actifs->count() === 1) {
                    return $actifs->first();
                }
            }
        }

        return null;
    }

    /**
     * Montant du webhook en centimes entiers, ou null s'il est absent ou non
     * entier (aucun float tronqué : rejet plutôt qu'approximation).
     * Hypothèse payload GeniusPay : `amount` en centimes (convention déjà
     * utilisée par le chemin abonnement) ; `amount_centimes` toléré.
     */
    private function centimesDepuisPayload(array $payload): ?int
    {
        $brut = $payload['amount'] ?? data_get($payload, 'data.amount')
            ?? $payload['amount_centimes'] ?? data_get($payload, 'data.amount_centimes');

        if (is_int($brut)) {
            return $brut;
        }
        if (is_string($brut) && preg_match('/^-?\d+$/', trim($brut)) === 1) {
            return (int) trim($brut);
        }

        return null;
    }

    /**
     * Montant XOF entier au format doc (data.transaction.amount ou
     * data.payout.amount), ou null si absent/non entier. Distinct du chemin
     * historique en centimes (data.amount) encore accepté hors forme doc.
     */
    private function montantEntierDocDepuisPayload(array $payload): ?int
    {
        $brut = data_get($payload, 'data.transaction.amount') ?? data_get($payload, 'data.payout.amount');
        if (is_int($brut)) {
            return $brut;
        }
        if (is_string($brut) && preg_match('/^-?\d+$/', trim($brut)) === 1) {
            return (int) trim($brut);
        }

        return null;
    }

    /** Devise du webhook normalisée (majuscules), ou null si absente/vide. */
    private function deviseDepuisPayload(array $payload): ?string
    {
        $brute = $payload['currency'] ?? data_get($payload, 'data.currency')
            ?? data_get($payload, 'data.transaction.currency') ?? data_get($payload, 'data.payout.currency')
            ?? $payload['devise'] ?? data_get($payload, 'data.devise');

        if (! is_string($brute) || trim($brute) === '') {
            return null;
        }

        return strtoupper(trim($brute));
    }

    /**
     * Contrôle strict et unique (P0) : montant webhook (centimes entiers)
     * égal au montant local converti en bcmath exact, devise XOF — celle de
     * tous nos checkouts GeniusPay. Tout absent ou divergent = false.
     */
    private function montantDeviseCoherents(mixed $montantAttenduFcfa, array $payload): bool
    {
        if ($montantAttenduFcfa === null) {
            return false;
        }

        // Forme doc : montant XOF entier (data.transaction.amount), devise
        // absente = XOF par contrat legacy, présente divergente = rejet.
        $docEntier = $this->montantEntierDocDepuisPayload($payload);
        if ($docEntier !== null) {
            $deviseDoc = $this->deviseDepuisPayload($payload);
            if ($deviseDoc !== null && $deviseDoc !== 'XOF') {
                return false;
            }
            try {
                return $docEntier * 100 === $this->geniusPay->fcfaVersCentimesExact((string) $montantAttenduFcfa);
            } catch (\InvalidArgumentException) {
                return false;
            }
        }

        $centimes = $this->centimesDepuisPayload($payload);
        if ($centimes === null || $this->deviseDepuisPayload($payload) !== 'XOF') {
            return false;
        }

        try {
            $attenduCentimes = $this->geniusPay->fcfaVersCentimesExact((string) $montantAttenduFcfa);
        } catch (\InvalidArgumentException) {
            return false;
        }

        return $centimes === $attenduCentimes;
    }
}
