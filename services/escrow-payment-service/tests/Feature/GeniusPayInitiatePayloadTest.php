<?php

namespace Tests\Feature;

use App\Services\GeniusPayService;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Le payload de création de paiement doit être en centimes (contrat API GeniusPay). */
class GeniusPayInitiatePayloadTest extends TestCase
{
    public function test_le_payload_envoye_a_geniuspay_est_en_centimes(): void
    {
        config([
            'services.geniuspay.api_key' => 'test-api-key',
            'services.geniuspay.api_secret' => 'test-api-secret',
            'services.geniuspay.base_url' => 'https://geniuspay.test/v1',
        ]);
        Http::fake([
            'geniuspay.test/*' => Http::response([
                'reference' => 'GP-TEST-1',
                'checkout_url' => 'https://pay.test/1',
            ], 200),
        ]);

        $session = app(GeniusPayService::class)->initiate(1234.56, 'DJASSA-ACHAT-TEST');

        $this->assertSame('GP-TEST-1', $session['geniuspay_ref']);
        $this->assertFalse($session['mock']);

        Http::assertSent(function ($request): bool {
            return $request->url() === 'https://geniuspay.test/v1/payments'
                && $request['amount'] === 123456 // 1234,56 FCFA × 100
                && $request['currency'] === 'XOF'
                && $request['reference'] === 'DJASSA-ACHAT-TEST';
        });
    }
}
