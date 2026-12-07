<?php

namespace Tests\Feature;

use App\Models\Transaction;
use App\Services\EscrowService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

/**
 * Lot 7 partie 2 : preuve de remise avant libération. Une transaction avec
 * mission livreur n'est libérable qu'après `remise-confirmee` ; le livreur ne
 * valide jamais le PIN et la confirmation est idempotente.
 */
class RemiseLivraisonTest extends TestCase
{
    use RefreshDatabase;

    private const PEPPER = 'pepper-de-test-pour-les-tests-0123456789';

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.security.pin_pepper', self::PEPPER);
    }

    private function transaction(array $overrides = []): Transaction
    {
        return Transaction::create($overrides + [
            'acheteur_id' => (string) Str::uuid(),
            'vendeur_id' => (string) Str::uuid(),
            'article_id' => (string) Str::uuid(),
            'montant' => 20000,
            'prix_produit' => 20000,
            'part_vendeur' => 20000,
            'part_livreur' => 0,
            'escrow_status' => Transaction::ESCROW_HELD,
            'pin_hash' => Hash::make('1234'.self::PEPPER),
        ]);
    }

    private function signature(string $path, string $body): string
    {
        return hash_hmac('sha256', "POST\n".$path."\n".$body, (string) config('services.internal.signing_key'));
    }

    // ---------------------------------------------------------------------
    // Libération conditionnée à la remise
    // ---------------------------------------------------------------------

    public function test_pin_refuse_tant_que_la_remise_n_est_pas_confirmee(): void
    {
        $tx = $this->transaction(['remise_requise' => true, 'livreur_id' => (string) Str::uuid()]);

        try {
            app(EscrowService::class)->verifierPin($tx, $tx->vendeur_id, '1234');
            $this->fail('La libération devait être refusée sans preuve de remise.');
        } catch (RuntimeException $e) {
            $this->assertSame(409, $e->getCode());
            $this->assertStringContainsString('Remise non confirmée', $e->getMessage());
        }

        $this->assertSame(Transaction::ESCROW_HELD, $tx->fresh()->escrow_status);
        $this->assertSame(0, $tx->fresh()->pin_attempts);
        $this->assertNotContains('creditWallet', array_column($this->internal->calls, 0));
    }

    public function test_pin_libere_apres_confirmation_de_la_remise(): void
    {
        $tx = $this->transaction([
            'remise_requise' => true,
            'remise_confirmee_at' => now(),
            'livreur_id' => (string) Str::uuid(),
            'part_livreur' => 0,
        ]);

        $result = app(EscrowService::class)->verifierPin($tx, $tx->vendeur_id, '1234');

        $this->assertSame(Transaction::ESCROW_RELEASED, $result->escrow_status);
        $this->assertContains('escrow.released', array_column($this->events->events, 'event'));
    }

    public function test_sans_mission_le_pin_suffit(): void
    {
        $tx = $this->transaction(['remise_requise' => false]);

        $result = app(EscrowService::class)->verifierPin($tx, $tx->vendeur_id, '1234');

        $this->assertSame(Transaction::ESCROW_RELEASED, $result->escrow_status);
    }

    // ---------------------------------------------------------------------
    // Rôle livreur
    // ---------------------------------------------------------------------

    public function test_livreur_ne_peut_pas_valider_le_pin(): void
    {
        $tx = $this->transaction(['remise_requise' => true, 'remise_confirmee_at' => now()]);

        $this->withHeaders(['X-User-Id' => $tx->vendeur_id, 'X-User-Role' => 'livreur'])
            ->postJson('/api/v1/escrow/transactions/'.$tx->id.'/verify-pin', ['pin' => '1234'])
            ->assertForbidden();

        $this->assertSame(Transaction::ESCROW_HELD, $tx->fresh()->escrow_status);
    }

    public function test_livreur_ne_peut_pas_declencher_une_liberation_interne(): void
    {
        $tx = $this->transaction(['remise_confirmee_at' => now()]);
        $body = json_encode(['vendeur_id' => $tx->vendeur_id, 'pin' => '1234']);
        $path = '/internal/escrow/transactions/'.$tx->id.'/release';

        $this->postJson($path, ['vendeur_id' => $tx->vendeur_id, 'pin' => '1234'], [
            'X-User-Role' => 'livreur',
            'X-Djassa-Signature' => $this->signature($path, $body),
        ])->assertForbidden();

        $this->assertSame(Transaction::ESCROW_HELD, $tx->fresh()->escrow_status);
    }

    // ---------------------------------------------------------------------
    // Endpoints internes signés
    // ---------------------------------------------------------------------

    public function test_endpoint_interne_remise_requise_marque_la_transaction(): void
    {
        $tx = $this->transaction();
        $path = '/internal/escrow/transactions/'.$tx->id.'/remise-requise';

        $this->postJson($path, [], ['X-Djassa-Signature' => $this->signature($path, '[]')])
            ->assertOk()
            ->assertJsonPath('remise_requise', true);

        $this->assertTrue($tx->fresh()->remise_requise);
    }

    public function test_endpoint_interne_remise_confirmee_enregistre_et_publie(): void
    {
        $tx = $this->transaction(['remise_requise' => true]);
        $path = '/internal/escrow/transactions/'.$tx->id.'/remise-confirmee';

        $this->postJson($path, [], ['X-Djassa-Signature' => $this->signature($path, '[]')])
            ->assertOk()
            ->assertJsonPath('remise_confirmee', true);

        $this->assertNotNull($tx->fresh()->remise_confirmee_at);
        $this->assertSame(['escrow.delivery_confirmed'], array_column($this->events->events, 'event'));
    }

    public function test_endpoints_internes_exigent_la_signature(): void
    {
        $tx = $this->transaction();

        $this->postJson('/internal/escrow/transactions/'.$tx->id.'/remise-requise')->assertUnauthorized();
        $this->postJson('/internal/escrow/transactions/'.$tx->id.'/remise-confirmee')->assertUnauthorized();

        $this->assertFalse($tx->fresh()->remise_requise);
        $this->assertNull($tx->fresh()->remise_confirmee_at);
    }

    public function test_endpoint_interne_remise_confirmee_404_si_transaction_inconnue(): void
    {
        $id = (string) Str::uuid();
        $path = '/internal/escrow/transactions/'.$id.'/remise-confirmee';

        $this->postJson($path, [], ['X-Djassa-Signature' => $this->signature($path, '[]')])
            ->assertNotFound();
    }

    // ---------------------------------------------------------------------
    // Idempotence et états terminaux
    // ---------------------------------------------------------------------

    public function test_double_confirmation_est_idempotente(): void
    {
        $tx = $this->transaction(['remise_requise' => true]);
        $service = app(EscrowService::class);

        $premiere = $service->confirmerRemise($tx);
        $seconde = $service->confirmerRemise($tx->fresh());

        $this->assertEquals($premiere->remise_confirmee_at, $seconde->remise_confirmee_at);
        $this->assertSame(1, count(array_filter(
            $this->events->events,
            fn (array $e) => $e['event'] === 'escrow.delivery_confirmed'
        )));
    }

    public function test_remise_non_confirmable_si_remboursee_ou_annulee(): void
    {
        foreach ([Transaction::ESCROW_REFUNDED, Transaction::ESCROW_FAILED] as $statut) {
            $tx = $this->transaction(['escrow_status' => $statut]);

            try {
                app(EscrowService::class)->confirmerRemise($tx);
                $this->fail('La remise devait être refusée pour le statut '.$statut.'.');
            } catch (RuntimeException $e) {
                $this->assertSame(409, $e->getCode());
            }

            $this->assertNull($tx->fresh()->remise_confirmee_at);
        }
    }
}
