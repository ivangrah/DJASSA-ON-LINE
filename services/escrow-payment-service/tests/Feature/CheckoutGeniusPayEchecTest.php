<?php

namespace Tests\Feature;

use App\Models\Transaction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * MOYENNE-2 (pentest local) — checkout plateforme : si l'initiation
 * GeniusPay échoue, la transaction créée en amont doit passer `failed`
 * et la réponse être un 502 JSON structuré — jamais un 500 HTML, jamais
 * une transaction orpheline `initiated` sans référence GeniusPay, et
 * jamais un faux succès idempotent (200, payment_url null) au rejeu de
 * la même Idempotency-Key.
 *
 * Choix de rejeu après échec : la transaction `failed` est TERMINALE
 * (Transaction::TRANSITIONS, `failed => []`) et sa clé d'idempotence est
 * unique en base. Le rejeu libère donc la clé de la tx échouée (qui reste
 * en base comme trace `failed`) et repart dans le flux de création
 * normal : nouvelle transaction `initiated`, nouvelle référence
 * GeniusPay propre. Aucune résurrection failed → initiated.
 */
class CheckoutGeniusPayEchecTest extends TestCase
{
    use RefreshDatabase;

    private const ACHETEUR = '11111111-1111-4111-8111-111111111111';

    protected function setUp(): void
    {
        parent::setUp();

        $this->internal->article['prix_actuel'] = 20000;
    }

    /** Bascule GeniusPay en mode réel faké HTTP (pattern GeniusPayInitiatePayloadTest). */
    private function activerGeniusPayReel(): void
    {
        config([
            'services.geniuspay.api_key' => 'test-api-key',
            'services.geniuspay.api_secret' => 'test-api-secret',
            'services.geniuspay.base_url' => 'https://geniuspay.test/v1',
        ]);
    }

    private function checkout(string $cleIdempotence): TestResponse
    {
        return $this->withGatewayIdentity(self::ACHETEUR)
            ->withHeader('Idempotency-Key', $cleIdempotence)
            ->postJson('/api/v1/escrow/checkout', [
                'type' => 'achat',
                'article_id' => (string) Str::uuid(),
            ]);
    }

    public function test_echec_initiation_geniuspay_502_json_et_transaction_failed(): void
    {
        $this->activerGeniusPayReel();
        // Le 404 prouvé en local : GeniusPay refuse l'initialisation.
        Http::fake([
            'geniuspay.test/*' => Http::sequence()
                ->push(['message' => 'not found'], 404),
        ]);

        $reponse = $this->checkout('checkout-geniuspay-ko');

        $reponse->assertStatus(502)
            ->assertJsonStructure(['message', 'erreur', 'transaction_id'])
            ->assertJsonPath('erreur', 'geniuspay_indisponible');
        $this->assertNotEmpty($reponse->json('message'));
        $this->assertArrayNotHasKey('payment_url', $reponse->json());

        $this->assertSame(1, Transaction::count());
        $tx = Transaction::firstOrFail();
        $this->assertSame(Transaction::ESCROW_FAILED, $tx->escrow_status);
        $this->assertNull($tx->geniuspay_ref);
        $this->assertSame($tx->id, $reponse->json('transaction_id'));
    }

    public function test_retry_meme_cle_apres_echec_puis_geniuspay_ok_nouvelle_transaction(): void
    {
        $this->activerGeniusPayReel();
        Http::fake([
            'geniuspay.test/*' => Http::sequence()
                ->push(['message' => 'not found'], 404)
                ->push(['reference' => 'GP-RETRY-1', 'payment_url' => 'https://pay.test/retry'], 200),
        ]);
        $cle = 'checkout-retry-apres-echec';

        $this->checkout($cle)->assertStatus(502);
        $txEchouee = Transaction::firstOrFail();
        $this->assertSame(Transaction::ESCROW_FAILED, $txEchouee->escrow_status);

        // Même clé, GeniusPay revenu OK : jamais le faux succès idempotent
        // 200/payment_url null — une vraie session sur une nouvelle tx.
        $reponse = $this->checkout($cle);

        $reponse->assertOk()
            ->assertJsonPath('payment_url', 'https://pay.test/retry')
            ->assertJsonPath('geniuspay_ref', 'GP-RETRY-1');
        $this->assertFalse((bool) $reponse->json('idempotent'));

        $this->assertSame(2, Transaction::count());
        $ancienne = $txEchouee->fresh();
        $this->assertSame(Transaction::ESCROW_FAILED, $ancienne->escrow_status);
        $this->assertNotSame($cle, $ancienne->idempotency_key); // clé libérée pour la relance

        $nouvelle = Transaction::where('idempotency_key', $cle)->firstOrFail();
        $this->assertNotSame($ancienne->id, $nouvelle->id);
        $this->assertSame(Transaction::ESCROW_INITIATED, $nouvelle->escrow_status);
        $this->assertSame('GP-RETRY-1', $nouvelle->geniuspay_ref);
        $this->assertSame($nouvelle->id, $reponse->json('transaction_id'));
        Http::assertSentCount(2);
    }

    public function test_retry_meme_cle_apres_double_echec_reste_502_sans_faux_succes(): void
    {
        $this->activerGeniusPayReel();
        Http::fake([
            'geniuspay.test/*' => Http::sequence()
                ->push(['message' => 'not found'], 404)
                ->push(['message' => 'not found'], 404),
        ]);
        $cle = 'checkout-double-echec';

        $this->checkout($cle)->assertStatus(502);
        $seconde = $this->checkout($cle);

        $seconde->assertStatus(502)->assertJsonPath('erreur', 'geniuspay_indisponible');
        $this->assertArrayNotHasKey('payment_url', $seconde->json());
        $this->assertFalse((bool) $seconde->json('idempotent'));

        $this->assertSame(2, Transaction::count());
        $this->assertSame(0, Transaction::where('escrow_status', Transaction::ESCROW_INITIATED)->count());
        $this->assertSame(2, Transaction::where('escrow_status', Transaction::ESCROW_FAILED)->count());
        $this->assertSame(0, Transaction::whereNotNull('geniuspay_ref')->count());
    }

    public function test_retry_meme_cle_apres_succes_idempotent_payment_url_inchangee(): void
    {
        // Mode mock du harnais (api_key vide) : session déterministe par référence.
        $cle = 'checkout-succes-idempotent';

        $premiere = $this->checkout($cle)->assertOk();
        $paymentUrl = $premiere->json('payment_url');
        $this->assertNotEmpty($paymentUrl);
        $this->assertNotEmpty($premiere->json('geniuspay_ref'));

        $seconde = $this->checkout($cle);

        $seconde->assertOk()
            ->assertJsonPath('idempotent', true)
            ->assertJsonPath('payment_url', $paymentUrl)
            ->assertJsonPath('geniuspay_ref', $premiere->json('geniuspay_ref'))
            ->assertJsonPath('transaction_id', $premiere->json('transaction_id'));

        $this->assertSame(1, Transaction::count());
    }
}
