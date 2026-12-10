<?php

namespace Tests\Feature;

use App\Services\GeniusPayService;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Bankai Tour 2 §1 — contrat doc legacy : XOF entiers, X-API-Key/Secret, external_reference + Idempotency-Key. */
class GeniusPayInitiatePayloadTest extends TestCase
{
    private function configurer(): void
    {
        config([
            'services.geniuspay.api_key' => 'pk_test',
            'services.geniuspay.api_secret' => 'sk_test',
            'services.geniuspay.base_url' => 'https://geniuspay.ci/api/v1/merchant',
        ]);
    }

    public function test_payload_doc_montant_entier_auth_headers_et_reponse_mtx(): void
    {
        $this->configurer();
        Http::fake([
            'geniuspay.ci/*' => Http::response([
                'success' => true,
                'data' => [
                    'id' => 456,
                    'reference' => 'MTX-A1B2C3D4E5',
                    'amount' => 20000,
                    'status' => 'pending',
                    'checkout_url' => 'https://geniuspay.ci/checkout/MTX-A1B2C3D4E5',
                    'payment_url' => 'https://wave.com/x',
                ],
            ], 201),
        ]);

        $session = app(GeniusPayService::class)->initiate(20000.0, 'DJASSA-ACHAT-TEST', [
            'description' => 'Séquestre Djassa Online',
            'operateur' => 'orange',
            'metadata' => ['transaction_id' => 'tx-1'],
        ]);

        $this->assertSame('MTX-A1B2C3D4E5', $session['geniuspay_ref']);
        $this->assertSame('https://geniuspay.ci/checkout/MTX-A1B2C3D4E5', $session['payment_url']);
        $this->assertFalse($session['mock']);

        Http::assertSent(function (HttpRequest $request): bool {
            return $request->url() === 'https://geniuspay.ci/api/v1/merchant/payments'
                && $request->hasHeader('X-API-Key', 'pk_test')
                && $request->hasHeader('X-API-Secret', 'sk_test')
                && ! $request->hasHeader('Authorization')
                && $request->hasHeader('Idempotency-Key', 'DJASSA-ACHAT-TEST')
                && $request['amount'] === 20000
                && $request['currency'] === 'XOF'
                && $request['external_reference'] === 'DJASSA-ACHAT-TEST'
                && ! isset($request['reference'])
                && ! isset($request['callback_url'])
                && $request['payment_method'] === 'orange_money'
                && ($request['metadata']['transaction_id'] ?? null) === 'tx-1';
        });
    }

    public function test_operateur_moov_omet_payment_method_et_arrondi_entier(): void
    {
        $this->configurer();
        Http::fake([
            'geniuspay.ci/*' => Http::response(['success' => true, 'data' => ['reference' => 'MTX-2', 'checkout_url' => 'https://pay.test/2']], 201),
        ]);

        app(GeniusPayService::class)->initiate(1234.56, 'DJASSA-ACHAT-TEST', ['operateur' => 'moov']);

        Http::assertSent(fn (HttpRequest $request) => $request['amount'] === 1235
            && ! isset($request['payment_method']));
    }

    public function test_initiate_exact_envoie_un_entier_xof(): void
    {
        $this->configurer();
        Http::fake([
            'geniuspay.ci/*' => Http::response(['success' => true, 'data' => ['reference' => 'MTX-3', 'checkout_url' => 'https://pay.test/3']], 201),
        ]);

        app(GeniusPayService::class)->initiateExact('2500.00', 'DJASSA-PRO-TEST');

        Http::assertSent(fn (HttpRequest $request) => $request['amount'] === 2500
            && $request['external_reference'] === 'DJASSA-PRO-TEST');
    }
}
