<?php

namespace Tests\Feature;

use App\Services\GeniusPayService;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Bankai Tour 2 §2/§4 — refund et payout au format doc legacy (Http::fake uniquement). */
class GeniusPayMouvementsDocTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.geniuspay.api_key' => 'pk_test',
            'services.geniuspay.api_secret' => 'sk_test',
            'services.geniuspay.base_url' => 'https://geniuspay.ci/api/v1/merchant',
            'services.geniuspay.payout_base_url' => 'https://pay.genius.ci/api/v1/merchant',
            'services.geniuspay.payout_wallet_id' => 'wallet-test-1',
        ]);
        Http::preventStrayRequests();
    }

    public function test_refund_doc_montant_entier_et_reference_txn(): void
    {
        Http::fake([
            'geniuspay.ci/*' => Http::response([
                'success' => true,
                'message' => 'Refund processed',
                'data' => [
                    'reference' => 'MTX-A1B2C3D4E5',
                    'status' => 'refunded',
                    'refund_reference' => 'TXN-R9F8E7D6C5',
                    'amount_refunded' => 15000,
                    'currency' => 'XOF',
                ],
            ], 200),
        ]);

        $resultat = app(GeniusPayService::class)->refund('MTX-A1B2C3D4E5', 15000.0, 'remb-key-1', 'Initiative acheteur');

        $this->assertSame('succeeded', $resultat['statut']);
        $this->assertSame('TXN-R9F8E7D6C5', $resultat['reference']);

        Http::assertSent(fn (HttpRequest $request) => $request->url() === 'https://geniuspay.ci/api/v1/merchant/payments/MTX-A1B2C3D4E5/refund'
            && $request->hasHeader('X-API-Key', 'pk_test')
            && $request->hasHeader('X-API-Secret', 'sk_test')
            && $request->hasHeader('Idempotency-Key', 'remb-key-1')
            && $request['amount'] === 15000
            && $request['reason'] === 'Initiative acheteur');
    }

    public function test_payout_doc_bearer_destination_et_reference_pyt(): void
    {
        Http::fake([
            'pay.genius.ci/*' => Http::response([
                'success' => true,
                'message' => 'Payout initié avec succès',
                'data' => ['payout' => [
                    'id' => 'uuid-payout',
                    'reference' => 'PYT-260209-XYZ789',
                    'status' => 'pending',
                    'amount' => 50000,
                ]],
            ], 201),
        ]);

        $resultat = app(GeniusPayService::class)->payout(50000.0, [
            'operateur' => 'orange', 'numero' => '+2250709876543', 'titulaire' => 'Jean Kouassi',
        ], 'DJASSA-PAYOUT-VENDEUR-tx1', 'payout-key-1');

        $this->assertSame('succeeded', $resultat['statut']);
        $this->assertSame('PYT-260209-XYZ789', $resultat['reference']);

        Http::assertSent(fn (HttpRequest $request) => $request->url() === 'https://pay.genius.ci/api/v1/merchant/payouts'
            && $request->hasHeader('Authorization', 'Bearer pk_test')
            && $request['wallet_id'] === 'wallet-test-1'
            && $request['amount'] === 50000
            && $request['currency'] === 'XOF'
            && $request['idempotency_key'] === 'payout-key-1'
            && $request['recipient']['phone'] === '+2250709876543'
            && $request['recipient']['name'] === 'Jean Kouassi'
            && $request['destination']['type'] === 'mobile_money'
            && $request['destination']['provider'] === 'orange_money'
            && $request['destination']['account'] === '+2250709876543');
    }

    public function test_release_rest_fail_closed_sur_404_avec_auth_doc(): void
    {
        Http::fake([
            'geniuspay.ci/*' => Http::response(['success' => false, 'message' => 'Not Found'], 404),
        ]);

        $this->assertFalse(app(GeniusPayService::class)->releaseFunds('MTX-A1B2C3D4E5'));

        Http::assertSent(fn (HttpRequest $request) => $request->hasHeader('X-API-Key', 'pk_test')
            && $request->hasHeader('X-API-Secret', 'sk_test')
            && ! $request->hasHeader('Authorization')
            && str_ends_with($request->url(), '/payments/MTX-A1B2C3D4E5/release'));
    }
}
