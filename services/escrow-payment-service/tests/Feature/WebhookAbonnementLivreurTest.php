<?php

namespace Tests\Feature;

use App\Models\Transaction;
use App\Services\GeniusPayService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Lot 2 — webhook GeniusPay : routage DJASSA-LIV- (abonnement livreur),
 * contrôle montant/devise OBLIGATOIRE avant toute publication d'activation
 * abonnement (pro et livreur), DJASSA-COD- ignoré, callback_url réel.
 */
class WebhookAbonnementLivreurTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'test-webhook-secret';
    private const ACHETEUR = '11111111-1111-4111-8111-111111111111';

    protected function setUp(): void
    {
        parent::setUp();
        // Hermétisme : mock GeniusPay déterministe même avec les clés du conteneur
        // (le test callback_url reconfigure explicitement les clés + Http::fake).
        config([
            'services.geniuspay.webhook_secret' => self::SECRET,
            'services.geniuspay.api_key' => '',
            'services.geniuspay.api_secret' => '',
        ]);
    }

    private function callWebhook(array $payload): \Illuminate\Testing\TestResponse
    {
        $body = json_encode($payload);
        $horodatage = (string) time();
        $signature = hash_hmac('sha256', $horodatage.'.'.$body, self::SECRET);

        return $this->call('POST', '/api/v1/escrow/webhooks/geniuspay', [], [], [],
            ['CONTENT_TYPE' => 'application/json', 'HTTP_X_WEBHOOK_SIGNATURE' => $signature, 'HTTP_X_WEBHOOK_TIMESTAMP' => $horodatage], $body);
    }

    private function creerTxAbonnement(string $reference, float $montantFcfa): Transaction
    {
        return Transaction::create([
            'acheteur_id' => self::ACHETEUR,
            'vendeur_id' => '00000000-0000-4000-8000-000000000000',
            'article_id' => (string) Str::uuid(),
            'type' => Transaction::TYPE_ACHAT,
            'montant' => $montantFcfa,
            'escrow_status' => Transaction::ESCROW_INITIATED,
            'idempotency_key' => $reference,
            'geniuspay_ref' => $reference,
        ]);
    }

    /** @return array<int, array{event: string, payload: array}> */
    private function evenementsSucceed(): array
    {
        return array_values(array_filter($this->events->events, fn ($e) => $e['event'] === 'payment.succeeded'));
    }

    public function test_webhook_livreur_route_avec_montant_et_devise_controles(): void
    {
        $reference = 'DJASSA-LIV-'.(string) Str::uuid();
        $this->creerTxAbonnement($reference, 5000);

        $this->callWebhook([
            'event_id' => 'evt-liv-1',
            'reference' => $reference,
            'status' => 'success',
            'amount' => 500000, // centimes = 5000 FCFA
            'currency' => 'XOF',
        ])->assertStatus(200)->assertJsonPath('abonnement', 'active');

        $events = $this->evenementsSucceed();
        $this->assertCount(1, $events);
        $this->assertSame('abonnement', $events[0]['payload']['type']);
        $this->assertSame('livreur', $events[0]['payload']['formule']);
        $this->assertSame('5000.00', $events[0]['payload']['montant']);
        $this->assertSame('XOF', $events[0]['payload']['devise']);
        $this->assertSame(self::ACHETEUR, $events[0]['payload']['acheteur_id']);
    }

    public function test_webhook_livreur_replay_idempotent_sans_second_evenement(): void
    {
        $reference = 'DJASSA-LIV-'.(string) Str::uuid();
        $this->creerTxAbonnement($reference, 5000);

        $payload = [
            'event_id' => 'evt-liv-replay',
            'reference' => $reference,
            'status' => 'success',
            'amount' => 500000,
            'currency' => 'XOF',
        ];

        $this->callWebhook($payload)->assertStatus(200);
        $this->callWebhook($payload)->assertStatus(200)->assertJsonPath('idempotent', true);

        $this->assertCount(1, $this->evenementsSucceed());
    }

    public function test_webhook_abonnement_sans_montant_ou_devise_rejete_sans_publication(): void
    {
        $reference = 'DJASSA-LIV-'.(string) Str::uuid();
        $this->creerTxAbonnement($reference, 5000);

        // Montant absent.
        $this->callWebhook([
            'event_id' => 'evt-liv-sans-montant',
            'reference' => $reference,
            'status' => 'success',
            'currency' => 'XOF',
        ])->assertStatus(422);

        // Devise absente.
        $this->callWebhook([
            'event_id' => 'evt-liv-sans-devise',
            'reference' => $reference,
            'status' => 'success',
            'amount' => 500000,
        ])->assertStatus(422);

        $this->assertCount(0, $this->evenementsSucceed());
    }

    public function test_webhook_abonnement_montant_divergent_ou_devise_incorrecte_rejete(): void
    {
        $reference = 'DJASSA-LIV-'.(string) Str::uuid();
        $this->creerTxAbonnement($reference, 5000);

        $this->callWebhook([
            'event_id' => 'evt-liv-montant-divergent',
            'reference' => $reference,
            'status' => 'success',
            'amount' => 499900,
            'currency' => 'XOF',
        ])->assertStatus(422);

        $this->callWebhook([
            'event_id' => 'evt-liv-devise-incorrecte',
            'reference' => $reference,
            'status' => 'success',
            'amount' => 500000,
            'currency' => 'EUR',
        ])->assertStatus(422);

        $this->assertCount(0, $this->evenementsSucceed());
    }

    public function test_webhook_pro_sans_montant_rejete_sans_publication(): void
    {
        $reference = 'DJASSA-PRO-'.(string) Str::uuid();
        $this->creerTxAbonnement($reference, 9900);

        $this->callWebhook([
            'event_id' => 'evt-pro-sans-montant',
            'reference' => $reference,
            'status' => 'success',
        ])->assertStatus(422);

        $this->assertCount(0, $this->evenementsSucceed());
    }

    public function test_webhook_cod_ignore_et_logge_sans_evenement(): void
    {
        $this->callWebhook([
            'event_id' => 'evt-cod-1',
            'reference' => 'DJASSA-COD-'.(string) Str::uuid(),
            'status' => 'success',
            'amount' => 2200000,
            'currency' => 'XOF',
        ])->assertStatus(200)->assertJsonPath('ignored', true);

        $this->assertCount(0, $this->evenementsSucceed());
    }

    public function test_payload_initiate_sans_callback_url_invente(): void
    {
        config([
            'app.url' => 'http://djassa.test',
            'services.geniuspay.api_key' => 'test-api-key',
            'services.geniuspay.api_secret' => 'test-api-secret',
            'services.geniuspay.base_url' => 'https://geniuspay.test/v1',
        ]);
        Http::fake([
            'geniuspay.test/*' => Http::response([
                'reference' => 'GP-TEST-CALLBACK',
                'checkout_url' => 'https://pay.test/1',
            ], 200),
        ]);

        $session = app(GeniusPayService::class)->initiate(1234.56, 'DJASSA-ACHAT-TEST');

        $this->assertSame('GP-TEST-CALLBACK', $session['geniuspay_ref']);
        // Doc legacy : aucun callback_url inventé (webhook configuré côté
        // dashboard), montant XOF entier et external_reference métier.
        Http::assertSent(function ($request): bool {
            return $request->url() === 'https://geniuspay.test/v1/payments'
                && ! isset($request['callback_url'])
                && $request['amount'] === 1235
                && $request['external_reference'] === 'DJASSA-ACHAT-TEST';
        });
    }
}
