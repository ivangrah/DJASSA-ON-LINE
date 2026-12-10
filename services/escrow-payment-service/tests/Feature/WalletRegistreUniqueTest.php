<?php

namespace Tests\Feature;

use App\Models\Reversement;
use App\Models\Transaction;
use App\Services\FraisService;
use App\Services\GeniusPayService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Lots 2-3 : le wallet est le registre unique de vérité.
 *
 * Le payout Mobile Money est un retrait du wallet : débit atomique avant
 * l'appel GeniusPay, compensation unique si le payout échoue définitivement,
 * jamais de double règlement wallet + payout pour le même droit.
 */
class WalletRegistreUniqueTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'test-webhook-secret';

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.security.pin_pepper', 'pepper-de-test-pour-les-tests-0123456789');
        // Sortir du mode MOCK : les appels GeniusPay sont réellement exercés (fakes HTTP).
        config()->set('services.geniuspay.api_key', 'clef-de-test');
        config()->set('services.geniuspay.api_secret', 'secret-de-test');
        config()->set('services.geniuspay.webhook_secret', self::SECRET);

        Http::preventStrayRequests();
    }

    public function test_payout_reussi_debite_wallet_une_fois_sans_double_reglement(): void
    {
        Http::fake(['*/payouts' => Http::response(['reference' => 'GP-PAYOUT-OK'])]);
        $tx = $this->transaction();
        $this->internal->definirSolde($tx->vendeur_id, 20000);

        $this->payout($tx, 'payout-wallet-ok')->assertOk()->assertJsonPath('statut', 'reussi');

        $reversement = Reversement::firstOrFail();
        $this->assertSame(Reversement::STATUT_REUSSI, $reversement->statut);
        $this->assertNotNull($reversement->wallet_debite_at);
        $this->assertNotNull($reversement->wallet_entry_ref);
        $this->assertNotNull($reversement->compensation_key);
        $this->assertNull($reversement->wallet_compense_at);
        $this->assertSame(0.0, $this->internal->soldes[$tx->vendeur_id]);

        // Rejeu même clé, puis tentative avec une autre clé : jamais un second
        // payout, jamais un second débit, jamais de recrédit.
        $this->payout($tx, 'payout-wallet-ok')->assertOk()->assertJsonPath('idempotent', true);
        $this->payout($tx, 'payout-wallet-autre-cle')->assertOk();

        $this->assertSame(1, Reversement::count());
        $this->assertSame(0.0, $this->internal->soldes[$tx->vendeur_id]);
        Http::assertSentCount(1);
    }

    public function test_solde_wallet_insuffisant_refuse_sans_appel_payout(): void
    {
        Http::fake(['*/payouts' => Http::response(['reference' => 'GP-PAYOUT-OK'])]);
        $tx = $this->transaction();
        // Le bénéficiaire a déjà dépensé une partie de son wallet.
        $this->internal->definirSolde($tx->vendeur_id, 5000);

        $this->payout($tx, 'payout-solde-insuffisant')->assertStatus(422);

        $reversement = Reversement::firstOrFail();
        $this->assertSame(Reversement::STATUT_ECHOUE, $reversement->statut);
        $this->assertNull($reversement->wallet_debite_at);
        $this->assertStringContainsString('insuffisant', mb_strtolower((string) $reversement->message));
        $this->assertSame(5000.0, $this->internal->soldes[$tx->vendeur_id]);
        Http::assertNothingSent();
    }

    public function test_payout_echoue_definitif_compense_wallet_une_seule_fois(): void
    {
        Http::fake(['*/payouts' => Http::response(['message' => 'Compte bénéficiaire invalide'], 422)]);
        $tx = $this->transaction();
        $this->internal->definirSolde($tx->vendeur_id, 20000);

        $this->payout($tx, 'payout-ko-compense')->assertStatus(422);

        $reversement = Reversement::firstOrFail();
        $this->assertSame(Reversement::STATUT_ECHOUE, $reversement->statut);
        $this->assertNotNull($reversement->wallet_debite_at);
        $this->assertNotNull($reversement->wallet_compense_at);
        // Le wallet est restauré exactement une fois.
        $this->assertSame(20000.0, $this->internal->soldes[$tx->vendeur_id]);

        // L'échec n'est pas recompté : le rejeu ne rappelle ni GeniusPay ni le wallet.
        $this->payout($tx, 'payout-ko-compense')->assertStatus(422);

        $this->assertSame(20000.0, $this->internal->soldes[$tx->vendeur_id]);
        $this->assertSame(1, Reversement::count());
        Http::assertSentCount(1);
    }

    public function test_payout_inconnu_garde_le_debit_et_webhook_failed_compense_une_fois(): void
    {
        // 5xx : le payout a peut-être été exécuté — aucun recrédit immédiat.
        Http::fake(['*/payouts' => Http::response(['message' => 'boom'], 500)]);
        $tx = $this->transaction();
        $this->internal->definirSolde($tx->vendeur_id, 20000);

        $this->payout($tx, 'payout-inconnu')->assertStatus(503);

        $reversement = Reversement::firstOrFail();
        $this->assertSame(Reversement::STATUT_INCONNU, $reversement->statut);
        $this->assertNotNull($reversement->wallet_debite_at);
        $this->assertNull($reversement->wallet_compense_at);
        $this->assertSame(0.0, $this->internal->soldes[$tx->vendeur_id]);

        // L'échec devient définitif par webhook : compensation unique.
        $reference = 'DJASSA-PAYOUT-VENDEUR-'.$tx->id;
        $this->callWebhook(['event' => 'payout.failed', 'event_id' => 'evt-payout-failed-1', 'reference' => $reference, 'amount' => 2000000, 'currency' => 'XOF'])
            ->assertOk()->assertJsonPath('statut', Reversement::STATUT_ECHOUE);

        $reversement->refresh();
        $this->assertNotNull($reversement->wallet_compense_at);
        $this->assertSame(20000.0, $this->internal->soldes[$tx->vendeur_id]);

        // Rejeu du même événement, puis second événement d'échec : jamais recompté.
        $this->callWebhook(['event' => 'payout.failed', 'event_id' => 'evt-payout-failed-1', 'reference' => $reference, 'amount' => 2000000, 'currency' => 'XOF'])->assertOk();
        $this->callWebhook(['event' => 'payout.failed', 'event_id' => 'evt-payout-failed-2', 'reference' => $reference, 'amount' => 2000000, 'currency' => 'XOF'])->assertOk();

        $this->assertSame(20000.0, $this->internal->soldes[$tx->vendeur_id]);
        $this->assertSame(1, Reversement::count());
    }

    public function test_webhook_payout_completed_apres_inconnu_ne_recredite_jamais(): void
    {
        Http::fake(['*/payouts' => Http::response(['message' => 'boom'], 500)]);
        $tx = $this->transaction();
        $this->internal->definirSolde($tx->vendeur_id, 20000);

        $this->payout($tx, 'payout-inconnu-ok')->assertStatus(503);
        $this->assertSame(0.0, $this->internal->soldes[$tx->vendeur_id]);

        $this->callWebhook([
            'event' => 'payout.completed', 'event_id' => 'evt-payout-ok-1',
            'reference' => 'DJASSA-PAYOUT-VENDEUR-'.$tx->id, 'payout_reference' => 'GP-PAYOUT-TARDIF',
            'amount' => 2000000, 'currency' => 'XOF',
        ])->assertOk()->assertJsonPath('statut', Reversement::STATUT_REUSSI);

        $reversement = Reversement::firstOrFail();
        $this->assertNull($reversement->wallet_compense_at);
        // L'argent Mobile Money a été reçu : le wallet reste débité.
        $this->assertSame(0.0, $this->internal->soldes[$tx->vendeur_id]);
    }

    public function test_ancien_taux_frais_escrow_absent_et_tarification_actuelle_verrouillee(): void
    {
        // L'ancien paramètre concurrent (défaut 3 %) ne pilote plus rien.
        $this->assertNull(config('services.geniuspay.frais_escrow_pct'));
        $this->assertFalse(method_exists(GeniusPayService::class, 'fraisEscrow'));

        $frais = app(FraisService::class);

        // Sans opérateur : 1 % + 100 FCFA → T = ceil(20 100 / 0,99) = 20 304, F = 304.
        $sansOperateur = $frais->calculer(20000);
        $this->assertSame(20304, $sansOperateur['montant_total']);
        $this->assertSame(304, $sansOperateur['frais_geniuspay'] + $sansOperateur['frais_operateur']);

        // Wave (+1,5 %) : T = ceil(20 100 / 0,975) = 20 616, F = 616 dont 309 opérateur.
        $wave = $frais->calculer(20000, 'wave');
        $this->assertSame(20616, $wave['montant_total']);
        $this->assertSame(309, $wave['frais_operateur']);
        $this->assertSame(307, $wave['frais_geniuspay']);
    }

    public function test_payload_payout_doc_et_conversions_internes_conservees(): void
    {
        Http::fake(['*/payouts' => Http::response(['reference' => 'GP-PAYOUT-PAYLOAD'])]);
        $geniusPay = app(GeniusPayService::class);

        $resultat = $geniusPay->payout(
            1234.56,
            ['operateur' => 'wave', 'numero' => '+2250102030405', 'titulaire' => 'Awa Koné'],
            'DJASSA-PAYOUT-VENDEUR-TEST',
            'cle-payout-payload',
        );

        $this->assertSame('succeeded', $resultat['statut']);
        $this->assertSame('GP-PAYOUT-PAYLOAD', $resultat['reference']);
        // Doc payout officielle : amount XOF entier, recipient{name,phone},
        // destination{type,provider,account}, idempotency_key dans le corps.
        Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/payouts')
            && $r['amount'] === 1235
            && $r['currency'] === 'XOF'
            && ! isset($r['reference'])
            && $r['idempotency_key'] === 'cle-payout-payload'
            && $r['recipient']['phone'] === '+2250102030405'
            && $r['recipient']['name'] === 'Awa Koné'
            && $r['destination']['type'] === 'mobile_money'
            && $r['destination']['provider'] === 'wave'
            && $r['destination']['account'] === '+2250102030405'
            && $r->hasHeader('Idempotency-Key', 'cle-payout-payload'));

        $this->assertSame(1, $geniusPay->fcfaVersCentimes(0.01));
        $this->assertSame(2000000, $geniusPay->fcfaVersCentimes(20000));
        $this->assertSame(123456, $geniusPay->fcfaVersCentimes(1234.56));
        $this->assertEqualsWithDelta(3.04, $geniusPay->centimesVersFcfa(304), 0.0001);
        $this->assertEqualsWithDelta(20000.0, $geniusPay->centimesVersFcfa(2000000), 0.0001);
    }

    // ---------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------

    private function payout(Transaction $tx, string $key): TestResponse
    {
        return $this->withGatewayIdentity((string) Str::uuid(), 'admin')->withHeaders(['Idempotency-Key' => $key])->postJson('/api/v1/escrow/admin/transactions/'.$tx->id.'/payout', [
            'beneficiaires' => [['role' => 'vendeur', 'operateur' => 'wave', 'numero' => '+2250102030405']],
        ]);
    }

    private function callWebhook(array $payload): TestResponse
    {
        $body = json_encode($payload);
        $horodatage = (string) time();
        $signature = hash_hmac('sha256', $horodatage.'.'.$body, self::SECRET);

        return $this->call('POST', '/api/v1/escrow/webhooks/geniuspay', [], [], [],
            ['CONTENT_TYPE' => 'application/json', 'HTTP_X_WEBHOOK_SIGNATURE' => $signature, 'HTTP_X_WEBHOOK_TIMESTAMP' => $horodatage], $body);
    }

    private function transaction(array $overrides = []): Transaction
    {
        return Transaction::create($overrides + [
            'acheteur_id' => (string) Str::uuid(),
            'vendeur_id' => (string) Str::uuid(),
            'article_id' => (string) Str::uuid(),
            'type' => Transaction::TYPE_ACHAT,
            'prix_produit' => 20000,
            'montant' => 20000,
            'frais_escrow' => 304,
            'montant_total' => 20304,
            'commission' => 0,
            'part_vendeur' => 20000,
            'part_livreur' => 0,
            'escrow_status' => Transaction::ESCROW_RELEASED,
            'released_at' => now(),
            'geniuspay_ref' => 'DJASSA-ACHAT-'.Str::uuid(),
        ]);
    }
}
