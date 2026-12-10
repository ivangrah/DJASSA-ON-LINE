<?php

namespace Tests\Feature;

use App\Models\Remboursement;
use App\Models\Transaction;
use App\Services\BrevoNotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Parcours e2e HTTP du séquestre, sans aucun appel réel à GeniusPay :
 * checkout → webhook payment.completed → held + PIN → remise requise →
 * remise confirmée → verify PIN → released avec distribution ;
 * puis un remboursement partiel administrateur.
 */
class EscrowParcoursE2ETest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'test-webhook-secret';

    private object $brevo;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.security.pin_pepper' => 'pepper-de-test-pour-les-tests-0123456789',
            'services.geniuspay.api_key' => '', // mode MOCK : aucun appel réseau
            'services.geniuspay.webhook_secret' => self::SECRET,
        ]);
        Http::preventStrayRequests();

        // Capture du PIN généré, en mémoire de test uniquement (jamais journalisé).
        $this->brevo = new class extends BrevoNotificationService
        {
            public ?string $pin = null;

            public int $pinEmails = 0;

            public function pinEscrowEmail(object $acheteur, string $pin, float $montant, string $articleTitre): bool
            {
                $this->pin = $pin;
                $this->pinEmails++;

                return true;
            }
        };
        $this->app->instance(BrevoNotificationService::class, $this->brevo);
    }

    public function test_parcours_complet_checkout_webhook_remise_pin_release(): void
    {
        $this->internal->article['prix_actuel'] = 20000;
        $acheteurId = (string) Str::uuid();

        // 1. Création du paiement : T = 20 304 FCFA (N = 20 000 + frais 304).
        $checkout = $this->withGatewayIdentity($acheteurId)
            ->postJson('/api/v1/escrow/checkout', [
                'type' => 'achat',
                'article_id' => $this->internal->article['id'],
            ])->assertOk()
            ->assertJsonPath('montant', '20304')
            ->assertJsonPath('montant_bloque', '20000')
            ->assertJsonPath('frais.total', '304');

        $tx = Transaction::findOrFail($checkout->json('transaction_id'));
        $this->assertSame(Transaction::ESCROW_INITIATED, $tx->escrow_status);
        $this->assertSame('20304.00', $tx->montant_total);

        // 2. Webhook payment.completed : le montant GeniusPay est en centimes.
        $this->webhook([
            'event' => 'payment.completed', 'event_id' => 'evt-e2e-1',
            'reference' => $tx->geniuspay_ref,
            'amount' => (int) round((float) $tx->montant_total * 100),
            'currency' => 'XOF',
        ])->assertOk()->assertJsonPath('received', true);

        $tx->refresh();
        $this->assertSame(Transaction::ESCROW_HELD, $tx->escrow_status);
        $this->assertNotNull($tx->held_at);
        $this->assertNotNull($tx->pin_hash);
        $this->assertSame(0, $tx->pin_attempts);
        $this->assertNotNull($this->brevo->pin);
        $this->assertSame(1, $this->brevo->pinEmails);
        $this->assertContains('escrow.held', array_column($this->events->events, 'event'));
        // Le PIN ne sort jamais du service par événement.
        $this->assertStringNotContainsString((string) $this->brevo->pin, json_encode($this->events->events));

        // 3. Remise requise par l'attribution d'une mission livreur.
        $this->internalCall('/internal/escrow/transactions/'.$tx->id.'/remise-requise')->assertOk();
        $this->assertTrue($tx->fresh()->remise_requise);
        $this->assertNull($tx->fresh()->remise_confirmee_at);

        // 4. Le PIN ne peut pas libérer les fonds avant la preuve de remise.
        $this->withGatewayIdentity($tx->vendeur_id)
            ->postJson('/api/v1/escrow/transactions/'.$tx->id.'/verify-pin', ['pin' => $this->brevo->pin])
            ->assertStatus(409);
        $this->assertSame(Transaction::ESCROW_HELD, $tx->fresh()->escrow_status);

        // 5. Remise confirmée (mission livrée).
        $this->internalCall('/internal/escrow/transactions/'.$tx->id.'/remise-confirmee')->assertOk();
        $this->assertNotNull($tx->fresh()->remise_confirmee_at);

        // 6. Verify PIN : libération et distribution.
        $this->withGatewayIdentity($tx->vendeur_id)
            ->postJson('/api/v1/escrow/transactions/'.$tx->id.'/verify-pin', ['pin' => $this->brevo->pin])
            ->assertOk()
            ->assertJsonPath('transaction.escrow_status', Transaction::ESCROW_RELEASED);

        $tx->refresh();
        $this->assertSame(Transaction::ESCROW_RELEASED, $tx->escrow_status);
        $this->assertNotNull($tx->released_at);
        $this->assertContains(['creditWallet', $tx->vendeur_id, 20000.0], $this->internal->calls);
        $this->assertContains(['setArticleStatut', (string) $tx->article_id, 'sold'], $this->internal->calls);
        $this->assertContains('escrow.released', array_column($this->events->events, 'event'));
    }

    public function test_remboursement_partiel_admin_laisse_la_transaction_en_sequestre(): void
    {
        $tx = $this->paiementHeld(20000);

        $this->withGatewayIdentity((string) Str::uuid(), 'admin')->withHeaders(['Idempotency-Key' => 'e2e-refund-partiel'])->postJson('/api/v1/escrow/admin/transactions/'.$tx->id.'/refund', [
            'montant' => 5000,
            'motif' => 'Remboursement partiel e2e',
        ])->assertOk()->assertJsonPath('statut', 'reussi');

        $tx->refresh();
        $this->assertSame('5000.00', $tx->rembourse);
        $this->assertSame(Transaction::REMBOURSEMENT_PARTIEL, $tx->statut_remboursement);
        $this->assertSame(Transaction::ESCROW_HELD, $tx->escrow_status); // le solde reste séquestré
        $this->assertNull($tx->refunded_at);
        $this->assertSame(1, Remboursement::count());

        // Rejeu de la même clé : aucun second remboursement.
        $this->withGatewayIdentity((string) Str::uuid(), 'admin')->withHeaders(['Idempotency-Key' => 'e2e-refund-partiel'])->postJson('/api/v1/escrow/admin/transactions/'.$tx->id.'/refund', [
            'montant' => 5000,
            'motif' => 'Remboursement partiel e2e',
        ])->assertOk()->assertJsonPath('idempotent', true);

        $this->assertSame('5000.00', $tx->fresh()->rembourse);
        $this->assertSame(1, Remboursement::count());
    }

    // ---------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------

    /** Checkout HTTP puis webhook de succès : transaction en séquestre. */
    private function paiementHeld(int $prix): Transaction
    {
        $this->internal->article['prix_actuel'] = $prix;

        $checkout = $this->withGatewayIdentity((string) Str::uuid())
            ->postJson('/api/v1/escrow/checkout', [
                'type' => 'achat',
                'article_id' => $this->internal->article['id'],
            ])->assertOk();

        $tx = Transaction::findOrFail($checkout->json('transaction_id'));

        $this->webhook([
            'event' => 'payment.completed', 'event_id' => 'evt-'.$tx->id,
            'reference' => $tx->geniuspay_ref,
            'amount' => (int) round((float) $tx->montant_total * 100),
            'currency' => 'XOF',
        ])->assertOk();

        $tx->refresh();
        $this->assertSame(Transaction::ESCROW_HELD, $tx->escrow_status);

        return $tx;
    }

    /** Webhook GeniusPay signé HMAC-SHA256(timestamp + '.' + corps brut), formule doc legacy. */
    private function webhook(array $payload): TestResponse
    {
        $body = json_encode($payload);
        $horodatage = (string) time();

        return $this->call('POST', '/api/v1/escrow/webhooks/geniuspay', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_WEBHOOK_SIGNATURE' => hash_hmac('sha256', $horodatage.'.'.$body, self::SECRET),
            'HTTP_X_WEBHOOK_TIMESTAMP' => $horodatage,
        ], $body);
    }

    /** Appel interne signé (méthode + chemin + corps). */
    private function internalCall(string $path): TestResponse
    {
        $body = '[]';

        return $this->postJson($path, [], [
            'X-Djassa-Signature' => hash_hmac(
                'sha256',
                "POST\n".$path."\n".$body,
                (string) config('services.internal.signing_key'),
            ),
        ]);
    }
}
