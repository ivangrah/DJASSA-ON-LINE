<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * GeniusPay — agrégateur Mobile Money (Wave, Orange Money, MTN, Moov) & cartes.
 *
 * Responsabilités (TRD §5.2) :
 *  - initialisation de session de paiement (checkout) avec référence unique ;
 *  - vérification de signature HMAC-SHA256 des webhooks (X-Webhook-Signature sur timestamp + '.' + corps) ;
 *  - libération des fonds séquestrés vers le portefeuille vendeur (release : endpoint non documenté, voir releaseFunds) ;
 *  - remboursement (refund) ;
 *  - consultation d'une opération par référence (réconciliation, aucun mouvement d'argent).
 *
 * Mode MOCK : si GENIUSPAY_API_KEY est absente, le service fonctionne en mode
 * démo déterministe — la référence est générée localement et le frontend simule
 * le webhook. Jamais en production.
 */
class GeniusPayService
{
    /**
     * B5 : le mode mock n'existe qu'en développement/test et jamais en production,
     * même si les clés GeniusPay sont absentes de la configuration.
     */
    public function isMock(): bool
    {
        if (! in_array(config('app.env'), ['local', 'testing'], true)) {
            return false;
        }

        return empty(config('services.geniuspay.api_key'));
    }

    /**
     * Convertit un montant FCFA local en centimes — usage INTERNE uniquement
     * (comparaisons ledger locales des services hors frontière GeniusPay) :
     * l'API GeniusPay legacy attend des XOF entiers, plus aucun appel sortant
     * ne passe par cette conversion. Double arrondi anti-binaire historique.
     */
    public function fcfaVersCentimes(float $montant): int
    {
        return (int) round(round($montant, 2) * 100);
    }

    /**
     * Conversion exacte FCFA décimal → centimes (bcmath, aucun flottant) :
     * accepte uniquement une chaîne décimale ≤ 2 décimales (1e3, 0.005 → invalide).
     */
    public function fcfaVersCentimesExact(string $montant): int
    {
        $montant = trim($montant);
        if (preg_match('/^-?\d+(\.\d{1,2})?$/', $montant) !== 1) {
            throw new \InvalidArgumentException('Montant décimal invalide (2 décimales max).');
        }
        $normalise = bcadd($montant, '0', 2);
        $negatif = str_starts_with($normalise, '-');
        $chiffres = ltrim(str_replace('.', '', ltrim($normalise, '-')), '0');

        return ($negatif ? -1 : 1) * (int) ($chiffres === '' ? 0 : $chiffres);
    }

    /**
     * Convertit des centimes GeniusPay en montant FCFA.
     */
    public function centimesVersFcfa(int $centimes): float
    {
        return $centimes / 100;
    }

    /**
     * Initialise une session de paiement GeniusPay.
     *
     * @return array{geniuspay_ref: string, payment_url: string, mock: bool}
     *
     * @throws RuntimeException en cas d'indisponibilité du service (clé configurée mais API KO)
     */
    public function initiate(float $montant, string $referenceLocale, array $meta = []): array
    {
        // Doc legacy : montants XOF ENTIERS (aucun centime côté API GeniusPay).
        return $this->initiateAvecMontantEntier((int) round($montant), (string) $montant, $referenceLocale, $meta);
    }

    /** Même initiation, montant décimal exact en chaîne (bcmath, aucun cast flottant). */
    public function initiateExact(string $montant, string $referenceLocale, array $meta = []): array
    {
        return $this->initiateAvecMontantEntier($this->fcfaEntierExact($montant), $montant, $referenceLocale, $meta);
    }

    /**
     * FCFA décimal → entier XOF arrondi (demi-supérieur sur la valeur absolue,
     * bcmath sans flottant). Les montants Djassa sont déjà entiers : l'arrondi
     * ne sert qu'à absorber une éventuelle écriture "2500.00".
     */
    private function fcfaEntierExact(string $montant): int
    {
        $montant = trim($montant);
        if (preg_match('/^-?\d+(\.\d+)?$/', $montant) !== 1) {
            throw new \InvalidArgumentException('Montant décimal invalide.');
        }
        $negatif = str_starts_with($montant, '-');
        $absolu = bcadd(ltrim($montant, '-'), '0.5', 0);

        return ($negatif ? -1 : 1) * (int) $absolu;
    }

    /** Headers d'auth doc legacy, uniques pour initiate/refund/release/consultation paiement. */
    private function headersAuth(array $extra = []): array
    {
        return array_merge([
            'X-API-Key' => config('services.geniuspay.api_key'),
            'X-API-Secret' => config('services.geniuspay.api_secret'),
            'Content-Type' => 'application/json',
        ], $extra);
    }

    private function initiateAvecMontantEntier(int $montantFcfa, string $montantLog, string $referenceLocale, array $meta): array
    {
        $montant = $montantLog;
        if ($this->isMock()) {
            $ref = 'GP-FAKE-'.strtoupper(bin2hex(random_bytes(4)));

            Log::info('[GeniusPay:MOCK] Session de paiement initialisée', ['reference' => $ref, 'montant' => $montant]);

            return [
                'geniuspay_ref' => $ref,
                'payment_url' => rtrim(config('app.url'), '/').'/dev/fake-checkout/'.$ref,
                'mock' => true,
            ];
        }

        // Payload doc legacy : amount XOF entier, external_reference métier
        // (sert aussi d'idempotence, doublée par le header Idempotency-Key),
        // success/error_url seulement si fournis, aucun callback_url inventé
        // (les webhooks sont configurés côté dashboard GeniusPay).
        $payload = [
            'amount' => $montantFcfa,
            'currency' => 'XOF',
            'external_reference' => $referenceLocale,
            'description' => $meta['description'] ?? 'Paiement Djassa Online',
        ];
        if (! empty($meta['success_url'])) {
            $payload['success_url'] = $meta['success_url'];
        }
        if (! empty($meta['error_url'])) {
            $payload['error_url'] = $meta['error_url'];
        }
        if (isset($meta['customer']) && is_array($meta['customer']) && $meta['customer'] !== []) {
            $payload['customer'] = $meta['customer'];
        }
        // payment_method mappé depuis meta operateur ; moov/pal/inconnu omis
        // (le checkout hébergé laisse alors le client choisir son moyen).
        $paymentMethod = match (strtolower((string) ($meta['operateur'] ?? ''))) {
            'wave' => 'wave',
            'orange' => 'orange_money',
            'mtn' => 'mtn_money',
            'card' => 'card',
            default => null,
        };
        if ($paymentMethod !== null) {
            $payload['payment_method'] = $paymentMethod;
        }
        $metadata = array_merge(
            isset($meta['metadata']) && is_array($meta['metadata']) ? $meta['metadata'] : [],
            array_diff_key($meta, array_flip(['description', 'customer', 'operateur', 'success_url', 'error_url', 'metadata']))
        );
        if ($metadata !== []) {
            $payload['metadata'] = $metadata;
        }

        try {
            $response = Http::baseUrl(config('services.geniuspay.base_url'))
                ->withHeaders($this->headersAuth(['Idempotency-Key' => $referenceLocale]))
                ->connectTimeout(3)
                ->timeout(8)
                ->post('/payments', $payload);
        } catch (ConnectionException $e) {
            Log::error('[GeniusPay] Indisponible', ['error' => $e->getMessage()]);

            throw new RuntimeException('Le service de paiement GeniusPay est momentanément indisponible. Réessayez dans quelques instants.');
        }

        if (! $response->successful()) {
            Log::error('[GeniusPay] Échec initialisation', ['status' => $response->status(), 'body' => $response->body()]);

            throw new RuntimeException('GeniusPay a refusé l’initialisation du paiement (HTTP '.$response->status().').');
        }

        $body = $response->json() ?: [];
        $data = isset($body['data']) && is_array($body['data']) ? $body['data'] : $body;

        return [
            // Doc : data.reference (MTX-… en production), sinon data.id.
            'geniuspay_ref' => (string) ($data['reference'] ?? $data['id'] ?? $body['reference'] ?? $body['id'] ?? $referenceLocale),
            'payment_url' => (string) ($data['checkout_url'] ?? $data['payment_url'] ?? $body['checkout_url'] ?? $body['payment_url'] ?? ''),
            'mock' => false,
        ];
    }

    /**
     * Vérifie la signature HMAC-SHA256 d'un webhook GeniusPay, formule doc
     * legacy : HMAC-SHA256(timestamp_header + '.' + corps brut, webhook_secret),
     * comparée à temps constant (hash_equals) à X-Webhook-Signature.
     * Timestamp absent : toléré uniquement en mode MOCK (comportement historique
     * préservé là, refus partout ailleurs).
     */
    public function verifyWebhookSignature(string $rawBody, ?string $signature, ?string $timestamp = null): bool
    {
        $secret = config('services.geniuspay.webhook_secret');

        if (empty($secret)) {
            // B5 : toléré uniquement en mode MOCK local ; refus strict partout ailleurs.
            if ($this->isMock()) {
                Log::warning('[GeniusPay] webhook_secret non configuré — mode MOCK, signature non vérifiée');

                return true;
            }

            Log::error('[GeniusPay] webhook_secret absent — signature refusée');

            return false;
        }

        if (empty($signature)) {
            return false;
        }

        if ($timestamp === null || trim($timestamp) === '') {
            // Hors mock : refus (la doc signe toujours avec timestamp). En mock
            // uniquement : repli sur la vérification historique corps seul, pour
            // ne jamais accepter une mauvaise signature même en démo/test.
            if (! $this->isMock()) {
                return false;
            }

            return hash_equals(hash_hmac('sha256', $rawBody, $secret), $signature);
        }

        $computed = hash_hmac('sha256', trim($timestamp).'.'.$rawBody, $secret);

        return hash_equals($computed, $signature);
    }

    /**
     * Vérifie l'horodatage d'un webhook (anti-rejeu), en complément de la signature.
     *
     * Rétro-compatible : sans horodatage, le webhook est accepté (la signature
     * HMAC et l'idempotence de WebhookLog restent les garde-fous principaux).
     * Un horodatage présent doit être à moins de `webhook_tolerance_seconds`
     * de l'heure serveur, en secondes ou millisecondes Unix, ou date lisible.
     */
    public function verifyWebhookTimestamp(?string $timestamp): bool
    {
        if ($timestamp === null || trim($timestamp) === '') {
            return true;
        }

        $valeur = trim($timestamp);
        if (is_numeric($valeur)) {
            $secondes = (int) $valeur;
            // Certains fournisseurs envoient des millisecondes.
            if (abs($secondes) > 99999999999) {
                $secondes = intdiv($secondes, 1000);
            }
        } else {
            $secondes = strtotime($valeur);
            if ($secondes === false) {
                return false;
            }
        }

        $tolerance = max(0, (int) config('services.geniuspay.webhook_tolerance_seconds', 300));

        return abs(time() - $secondes) <= $tolerance;
    }

    /**
     * Libère les fonds séquestrés vers le portefeuille du vendeur.
     * Idempotent côté GeniusPay via `reference` (déjà libéré → 200).
     */
    public function releaseFunds(string $geniuspayRef): bool
    {
        if ($this->isMock()) {
            Log::info('[GeniusPay:MOCK] Fonds libérés', ['reference' => $geniuspayRef]);

            return true;
        }

        try {
            // Aucun endpoint release dans la doc legacy/payout : seul l'authhelper
            // et la base sont alignés ; un 404 éventuel reste fail-closed (false).
            $response = Http::baseUrl(config('services.geniuspay.base_url'))
                ->withHeaders($this->headersAuth())
                ->connectTimeout(3)
                ->timeout(8)
                ->post('/payments/'.urlencode($geniuspayRef).'/release');

            return $response->successful();
        } catch (ConnectionException $e) {
            Log::error('[GeniusPay] Échec release', ['reference' => $geniuspayRef, 'error' => $e->getMessage()]);

            return false; // la transaction reste `held` — nouvelle tentative possible
        }
    }

    /**
     * Rembourse tout ou partie d'un paiement GeniusPay.
     *
     * `amount` est optionnel côté GeniusPay : fourni (en centimes), il limite le
     * remboursement à cette part. L'Idempotency-Key est obligatoire : un rejeu
     * de la même clé ne crée jamais un second remboursement.
     *
     * @return array{statut: string, reference: ?string, message: ?string}
     *   statut : succeeded | failed | inconnu (timeout ou réponse incertaine :
     *   ne jamais rejouer à l'aveugle, la clé d'idempotence protège le rejeu)
     */
    public function refund(string $geniuspayRef, float $montant, string $idempotencyKey, ?string $reason = null): array
    {
        if ($this->isMock()) {
            $ref = 'GP-FAKE-REFUND-'.strtoupper(bin2hex(random_bytes(4)));
            Log::info('[GeniusPay:MOCK] Remboursement simulé', ['reference' => $geniuspayRef, 'montant' => $montant]);

            return ['statut' => 'succeeded', 'reference' => $ref, 'message' => null];
        }

        try {
            $response = Http::baseUrl(config('services.geniuspay.base_url'))
                ->withHeaders($this->headersAuth(['Idempotency-Key' => $idempotencyKey]))
                ->connectTimeout(3)
                ->timeout(8)
                ->post('/payments/'.urlencode($geniuspayRef).'/refund', array_filter([
                    // Doc : amount XOF entier optionnel (partiel), reason libre.
                    'amount' => (int) round($montant),
                    'reason' => $reason,
                ], fn ($v) => $v !== null));
        } catch (ConnectionException $e) {
            Log::error('[GeniusPay] Remboursement : réponse inconnue', ['reference' => $geniuspayRef, 'error' => $e->getMessage()]);

            return ['statut' => 'inconnu', 'reference' => null, 'message' => 'Connexion interrompue : état du remboursement inconnu.'];
        }

        return $this->resultatMouvement($response, 'remboursement');
    }

    /**
     * Verse un montant à un bénéficiaire Mobile Money (payout GeniusPay).
     *
     * @param array{operateur: string, numero: string, titulaire?: string} $recipient
     * @return array{statut: string, reference: ?string, message: ?string}
     */
    public function payout(float $montant, array $recipient, string $referenceLocale, string $idempotencyKey): array
    {
        if ($this->isMock()) {
            $ref = 'GP-FAKE-PAYOUT-'.strtoupper(bin2hex(random_bytes(4)));
            Log::info('[GeniusPay:MOCK] Reversement simulé', ['reference' => $referenceLocale, 'montant' => $montant]);

            return ['statut' => 'succeeded', 'reference' => $ref, 'message' => null];
        }

        // Doc payout officielle (pay.genius.ci/docs/payout-api) : base propre,
        // auth Bearer (clé marchande), wallet_id requis, recipient{name,phone},
        // destination{type,provider,account}, amount XOF entier, idempotency_key
        // dans le corps. Divergence assumée vs l'auth §1 (X-API-*) : la doc payout
        // fait foi pour ce périmètre ; wallet absent = l'API refusera (fail-closed).
        $provider = match (strtolower((string) ($recipient['operateur'] ?? ''))) {
            'wave' => 'wave',
            'orange' => 'orange_money',
            'mtn' => 'mtn_money',
            'card' => 'card',
            default => (string) ($recipient['operateur'] ?? ''),
        };
        $payloadPayout = array_filter([
            'wallet_id' => config('services.geniuspay.payout_wallet_id') ?: null,
            'recipient' => array_filter([
                'name' => $recipient['titulaire'] ?? null,
                'phone' => $recipient['numero'] ?? null,
            ], fn ($v) => $v !== null),
            'destination' => array_filter([
                'type' => 'mobile_money',
                'provider' => $provider !== '' ? $provider : null,
                'account' => $recipient['numero'] ?? null,
            ], fn ($v) => $v !== null),
            'amount' => (int) round($montant),
            'currency' => 'XOF',
            'idempotency_key' => $idempotencyKey,
        ], fn ($v) => $v !== null);

        try {
            $response = Http::baseUrl(config('services.geniuspay.payout_base_url'))
                ->withHeaders([
                    'Authorization' => 'Bearer '.config('services.geniuspay.api_key'),
                    'Content-Type' => 'application/json',
                    'Idempotency-Key' => $idempotencyKey,
                ])
                ->connectTimeout(3)
                ->timeout(8)
                ->post('/payouts', $payloadPayout);
        } catch (ConnectionException $e) {
            Log::error('[GeniusPay] Reversement : réponse inconnue', ['reference' => $referenceLocale, 'error' => $e->getMessage()]);

            return ['statut' => 'inconnu', 'reference' => null, 'message' => 'Connexion interrompue : état du reversement inconnu.'];
        }

        return $this->resultatMouvement($response, 'reversement');
    }

    /**
     * Consulte l'état d'une opération chez GeniusPay par sa référence
     * (paiement, remboursement ou reversement) — lecture seule, aucun mouvement.
     *
     * Gabarits doc officielle (legacy + payout) dans
     * `services.geniuspay.consultation.{type}` (env prioritaire) : paiement et
     * remboursement relisent le paiement d'origine (référence MTX, jamais la
     * refund_reference TXN — aucun GET refund dans la doc), reversement lit le
     * payout (PYT-…). Sans gabarit, aucune requête et résultat `indisponible`.
     *
     * @param  string  $type  paiement | remboursement | reversement
     * @return array{statut: string, statut_distant: ?string, reference: string, montant: ?float, message: ?string}
     *   statut normalisé : en_attente | retenu | libere | rembourse | reussi |
     *   echoue | inconnu | introuvable | indisponible
     */
    public function consulterOperation(string $type, string $reference): array
    {
        if ($this->isMock()) {
            return [
                'statut' => 'indisponible',
                'statut_distant' => null,
                'reference' => $reference,
                'montant' => null,
                'message' => 'Mode MOCK : aucune consultation distante possible.',
            ];
        }

        $gabarit = trim((string) config('services.geniuspay.consultation.'.$type, ''));
        if ($gabarit === '') {
            return [
                'statut' => 'indisponible',
                'statut_distant' => null,
                'reference' => $reference,
                'montant' => null,
                'message' => 'Chemin de consultation non configuré ('.$type.').',
            ];
        }

        try {
            // Auth par périmètre doc : payout (reversement) en Bearer sur sa
            // propre base, paiement/remboursement en X-API-Key/Secret legacy.
            $requete = $type === 'reversement'
                ? Http::baseUrl(config('services.geniuspay.payout_base_url'))
                    ->withHeaders(['Authorization' => 'Bearer '.config('services.geniuspay.api_key'), 'Content-Type' => 'application/json'])
                : Http::baseUrl(config('services.geniuspay.base_url'))
                    ->withHeaders($this->headersAuth());
            $response = $requete
                ->connectTimeout(3)
                ->timeout(8)
                ->get(str_replace('{reference}', rawurlencode($reference), $gabarit));
        } catch (ConnectionException $e) {
            Log::error('[GeniusPay] Consultation indisponible', ['type' => $type, 'reference' => $reference, 'error' => $e->getMessage()]);

            return [
                'statut' => 'indisponible',
                'statut_distant' => null,
                'reference' => $reference,
                'montant' => null,
                'message' => 'Connexion interrompue.',
            ];
        }

        if ($response->status() === 404) {
            return [
                'statut' => 'introuvable',
                'statut_distant' => null,
                'reference' => $reference,
                'montant' => null,
                'message' => 'Opération inconnue chez GeniusPay.',
            ];
        }

        if (! $response->successful()) {
            Log::error('[GeniusPay] Échec consultation', ['type' => $type, 'reference' => $reference, 'status' => $response->status()]);

            return [
                'statut' => 'indisponible',
                'statut_distant' => null,
                'reference' => $reference,
                'montant' => null,
                'message' => 'HTTP '.$response->status().' à la consultation.',
            ];
        }

        $body = $response->json() ?: [];
        $data = isset($body['data']) && is_array($body['data']) ? $body['data'] : $body;
        $brut = strtolower(trim((string) ($body['status'] ?? $body['state'] ?? $data['status'] ?? $data['payout']['status'] ?? '')));
        // Montants doc : XOF entiers tels quels (plus de conversion centimes).
        // Remboursement (relecture du paiement) : amount_refunded prioritaire.
        $montant = null;
        if ($type === 'remboursement') {
            $montant = $data['amount_refunded'] ?? $body['amount_refunded'] ?? null;
        }
        $montant ??= $data['amount'] ?? $data['payout']['amount'] ?? $body['amount'] ?? null;

        return [
            'statut' => $this->normaliserStatutDistant($type, $brut),
            'statut_distant' => $brut !== '' ? $brut : null,
            'reference' => (string) ($data['payout']['reference'] ?? $data['reference'] ?? $body['reference'] ?? $reference),
            'montant' => is_numeric($montant) ? (float) $montant : null,
            'message' => null,
        ];
    }

    /**
     * Normalise un statut distant brut en un vocabulaire commun au rapport de
     * réconciliation. Un statut inconnu reste `inconnu` : jamais deviné.
     */
    private function normaliserStatutDistant(string $type, string $brut): string
    {
        if ($brut === '') {
            return 'inconnu';
        }

        if (in_array($brut, ['failed', 'failure', 'cancelled', 'canceled', 'expired', 'declined', 'error'], true)) {
            return 'echoue';
        }

        if ($type === 'paiement') {
            return match (true) {
                str_contains($brut, 'refund') => 'rembourse',
                str_contains($brut, 'releas') => 'libere',
                str_contains($brut, 'pending'), str_contains($brut, 'processing'),
                in_array($brut, ['initiated', 'created', 'waiting'], true) => 'en_attente',
                in_array($brut, ['held', 'authorized', 'paid', 'succeeded', 'success', 'completed', 'captured'], true) => 'retenu',
                default => 'inconnu',
            };
        }

        // Remboursement ou reversement : seuls succès, attente et échec comptent.
        return match (true) {
            in_array($brut, ['succeeded', 'success', 'completed', 'paid', 'refunded'], true) => 'reussi',
            str_contains($brut, 'pending'), str_contains($brut, 'processing'),
            in_array($brut, ['initiated', 'created', 'waiting'], true) => 'en_attente',
            default => 'inconnu',
        };
    }

    /**
     * Normalise la réponse GeniusPay d'un mouvement d'argent.
     * Un 5xx est traité comme incertain : le mouvement a peut-être été exécuté.
     *
     * @return array{statut: string, reference: ?string, message: ?string}
     */
    private function resultatMouvement(\Illuminate\Http\Client\Response $response, string $mouvement): array
    {
        if ($response->successful()) {
            $body = $response->json() ?: [];
            $data = isset($body['data']) && is_array($body['data']) ? $body['data'] : $body;
            // Ordres doc : refund → refund_reference (TXN-…) d'abord ; payout →
            // data.payout.reference (PYT-…) ; sinon reference puis id.
            $reference = null;
            if ($mouvement === 'remboursement') {
                $reference = $data['refund_reference'] ?? $body['refund_reference'] ?? $data['reference'] ?? $body['reference'] ?? $data['id'] ?? $body['id'] ?? null;
            } elseif ($mouvement === 'reversement') {
                $reference = $data['payout']['reference'] ?? $data['reference'] ?? $body['reference'] ?? $data['id'] ?? $body['id'] ?? null;
            } else {
                $reference = $data['reference'] ?? $body['reference'] ?? $data['id'] ?? $body['id'] ?? null;
            }

            return [
                'statut' => 'succeeded',
                'reference' => $reference !== null ? (string) $reference : null,
                'message' => null,
            ];
        }

        Log::error('[GeniusPay] Échec '.$mouvement, ['status' => $response->status(), 'body' => $response->body()]);

        $message = (string) ($response->json('message') ?? ('HTTP '.$response->status()));

        return [
            'statut' => $response->serverError() ? 'inconnu' : 'failed',
            'reference' => null,
            'message' => mb_substr($message, 0, 255),
        ];
    }
}
