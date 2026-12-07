<?php

namespace Tests\Feature;

use App\Models\Transaction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Lot 4bis P1-2 — montants décimaux bornés (decimal:0,2), aucun effet de bord sur rejet. */
class Lot4MontantsTest extends TestCase
{
    use RefreshDatabase;

    private const ACHETEUR = '11111111-1111-4111-8111-111111111111';
    private const VENDEUR = '22222222-2222-4222-8222-222222222222';
    private const LIVREUR = '33333333-3333-4333-8333-333333333333';

    protected function setUp(): void
    {
        parent::setUp();
        $this->internal->article['prix_actuel'] = 20000;
        $this->internal->article['utilisateur_id'] = self::VENDEUR;
        config(['services.geniuspay.api_key' => '', 'services.geniuspay.api_secret' => '']);
    }

    private function checkoutCod(): Transaction
    {
        $r = $this->withHeader('X-User-Id', self::ACHETEUR)
            ->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson('/api/v1/escrow/checkout', [
                'type' => 'achat', 'article_id' => (string) Str::uuid(),
                'mode_paiement' => 'livraison', 'livreur_id' => self::LIVREUR,
                'livraison_fcfa' => 2000,
            ])->assertOk();

        return Transaction::findOrFail($r->json('transaction_id'));
    }

    /** @dataProvider montantsInvalides */
    public function test_confirmer_paiement_montant_invalide_422_sans_effet(string $montant): void
    {
        $tx = $this->checkoutCod();

        $this->withHeader('X-User-Id', self::VENDEUR)
            ->postJson("/api/v1/escrow/transactions/{$tx->id}/cod/confirmer-paiement", ['montant_recue' => $montant])
            ->assertStatus(422)->assertJsonValidationErrors('montant_recue');
        $this->assertSame('assignee', $tx->encaissementCod()->firstOrFail()->statut);
    }

    public static function montantsInvalides(): array
    {
        return [
            'notation exposant' => ['1e3'],
            'trois decimales' => ['0.005'],
            'argument scientifique enorme' => ['1e20'],
            'negatif' => ['-5'],
        ];
    }

    public function test_refund_montant_invalide_422_sans_effet(): void
    {
        $tx = $this->checkoutCod();

        $this->withHeaders(['X-User-Id' => self::VENDEUR, 'X-User-Role' => 'admin'])
            ->postJson("/api/v1/escrow/admin/transactions/{$tx->id}/refund", [
                'montant' => '0.005', 'motif' => 'Test',
            ], ['Idempotency-Key' => 'lot4-refund-invalide'])
            ->assertStatus(422)->assertJsonValidationErrors('montant');
        $this->assertSame('0.00', (string) $tx->fresh()->rembourse);
    }

    public function test_checkout_interne_montant_invalide_422_sans_transaction(): void
    {
        $path = '/internal/escrow/checkout';
        $body = ['user_id' => self::ACHETEUR, 'reference' => 'DJASSA-LOT4-TEST', 'montant' => '1e3'];
        $bodyJson = json_encode($body);
        $signature = hash_hmac('sha256', "POST\n".$path."\n".$bodyJson, (string) config('services.internal.signing_key'));

        $this->postJson($path, $body, ['X-Djassa-Signature' => $signature])
            ->assertStatus(422)->assertJsonValidationErrors('montant');
        $this->assertSame(0, Transaction::where('idempotency_key', 'DJASSA-LOT4-TEST')->count());
    }
}
