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
 *  - vérification de signature HMAC-SHA256 des webhooks (X-GeniusPay-Signature) ;
 *  - libération des fonds séquestrés vers le portefeuille vendeur (release) ;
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
     * Convertit un montant FCFA en centimes, unité attendue par l'API GeniusPay.
     * 1 FCFA = 100 centimes.
     *
     * Double arrondi volontaire : round($montant, 2) corrige d'abord la
     * représentation binaire (1.005 × 100 = 100.4999…), puis on arrondit au
     * centime le plus proche.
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
        return $this->initiateAvecCentimes($this->fcfaVersCentimes($montant), (string) $montant, $referenceLocale, $meta);
    }

    /** Même initiation, montant décimal exact en chaîne (bcmath, aucun cast flottant). */
    public function initiateExact(string $montant, string $referenceLocale, array $meta = []): array
    {
        return $this->initiateAvecCentimes($this->fcfaVersCentimesExact($montant), $montant, $referenceLocale, $meta);
    }

    private function initiateAvecCentimes(int $centimes, string $montantLog, string $referenceLocale, array $meta): array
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

        try {
            $response = Http::baseUrl(config('services.geniuspay.base_url'))
                ->withToken(config('services.geniuspay.api_key'))
                ->withHeaders(['X-Api-Secret' => config('services.geniuspay.api_secret')])
                ->acceptJson()
                ->connectTimeout(3)
                ->timeout(8)
                ->post('/payments', [
                    // GeniusPay attend des centimes : 1 FCFA = 100 centimes.
                    'amount' => $centimes,
                    'currency' => 'XOF',
                    'reference' => $referenceLocale,
                    'description' => $meta['description'] ?? 'Paiement Djassa Online',
                    'callback_url' => rtrim(config('app.url'), '/').'/api/v1/escrow/webhooks/geniuspay',
                    'customer' => $meta['customer'] ?? [],
                    'metadata' => $meta,
                ]);
        } catch (ConnectionException $e) {
            Log::error('[GeniusPay] Indisponible', ['error' => $e->getMessage()]);

            throw new RuntimeException('Le service de paiement GeniusPay est momentanément indisponible. Réessayez dans quelques instants.');
        }

        if (! $response->successful()) {
            Log::error('[GeniusPay] Échec initialisation', ['status' => $response->status(), 'body' => $response->body()]);

            throw new RuntimeException('GeniusPay a refusé l’initialisation du paiement (HTTP '.$response->status().').');
        }

        $body = $response->json();

        return [
            'geniuspay_ref' => (string) ($body['reference'] ?? $body['id'] ?? $referenceLocale),
            'payment_url' => (string) ($body['payment_url'] ?? $body['checkout_url'] ?? ''),
            'mock' => false,
        ];
    }

    /**
     * Vérifie la signature HMAC-SHA256 d'un webhook GeniusPay.
     */
    public function verifyWebhookSignature(string $rawBody, ?string $signature): bool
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

        $computed = hash_hmac('sha256', $rawBody, $secret);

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
            $response = Http::baseUrl(config('services.geniuspay.base_url'))
                ->withToken(config('services.geniuspay.api_key'))
                ->withHeaders(['X-Api-Secret' => config('services.geniuspay.api_secret')])
                ->acceptJson()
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
                ->withToken(config('services.geniuspay.api_key'))
                ->withHeaders([
                    'X-Api-Secret' => config('services.geniuspay.api_secret'),
                    'Idempotency-Key' => $idempotencyKey,
                ])
                ->acceptJson()
                ->connectTimeout(3)
                ->timeout(8)
                ->post('/payments/'.urlencode($geniuspayRef).'/refund', array_filter([
                    // Toujours en centimes, jamais en FCFA flottant.
                    'amount' => $this->fcfaVersCentimes($montant),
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

        try {
            $response = Http::baseUrl(config('services.geniuspay.base_url'))
                ->withToken(config('services.geniuspay.api_key'))
                ->withHeaders([
                    'X-Api-Secret' => config('services.geniuspay.api_secret'),
                    'Idempotency-Key' => $idempotencyKey,
                ])
                ->acceptJson()
                ->connectTimeout(3)
                ->timeout(8)
                ->post('/payouts', [
                    'amount' => $this->fcfaVersCentimes($montant),
                    'currency' => 'XOF',
                    'reference' => $referenceLocale,
                    'recipient' => array_filter([
                        'type' => 'mobile_money',
                        'operator' => $recipient['operateur'] ?? null,
                        'phone' => $recipient['numero'] ?? null,
                        'name' => $recipient['titulaire'] ?? null,
                    ], fn ($v) => $v !== null),
                ]);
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
     * L'endpoint de consultation par référence n'est pas documenté dans notre
     * intégration : aucun chemin n'est donc codé en dur. Il est fourni par la
     * configuration `services.geniuspay.consultation.{type}` (gabarit d'URL
     * contenant `{reference}`). Sans chemin configuré, aucune requête n'est
     * émise et le résultat est `indisponible` (non vérifiable) plutôt que de
     * deviner une URL.
     *
     * TODO : renseigner les gabarits dès que la documentation Marchand les
     * confirme, puis couvrir chaque réponse réelle par un test HTTP.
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
            $response = Http::baseUrl(config('services.geniuspay.base_url'))
                ->withToken(config('services.geniuspay.api_key'))
                ->withHeaders(['X-Api-Secret' => config('services.geniuspay.api_secret')])
                ->acceptJson()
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
        $brut = strtolower(trim((string) ($body['status'] ?? $body['state'] ?? data_get($body, 'data.status', ''))));
        $montant = $body['amount'] ?? data_get($body, 'data.amount');

        return [
            'statut' => $this->normaliserStatutDistant($type, $brut),
            'statut_distant' => $brut !== '' ? $brut : null,
            'reference' => (string) ($body['reference'] ?? data_get($body, 'data.reference') ?? $reference),
            // L'API GeniusPay exprime ses montants en centimes : 1 FCFA = 100 centimes.
            'montant' => is_numeric($montant) ? $this->centimesVersFcfa((int) $montant) : null,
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

            return [
                'statut' => 'succeeded',
                'reference' => isset($body['reference']) ? (string) $body['reference'] : (isset($body['id']) ? (string) $body['id'] : null),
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
