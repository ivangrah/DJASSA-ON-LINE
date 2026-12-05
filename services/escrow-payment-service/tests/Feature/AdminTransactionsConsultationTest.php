<?php

namespace Tests\Feature;

use App\Models\Transaction;
use App\Services\TransactionConsultationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Support\FakeTransactionConsultationService;
use Tests\TestCase;

/**
 * Lot 9 : consultation admin des transactions robuste. L'administration voit
 * toutes les transactions, une partie seulement les siennes, et une dépendance
 * indisponible renvoie 503 (jamais 500).
 */
class AdminTransactionsConsultationTest extends TestCase
{
    use RefreshDatabase;

    private function transaction(array $overrides = []): Transaction
    {
        return Transaction::create($overrides + [
            'acheteur_id' => (string) Str::uuid(),
            'vendeur_id' => (string) Str::uuid(),
            'article_id' => (string) Str::uuid(),
            'montant' => 15000,
            'escrow_status' => Transaction::ESCROW_HELD,
        ]);
    }

    private function entetes(string $userId, string $role): array
    {
        return ['X-User-Id' => $userId, 'X-User-Role' => $role];
    }

    public function test_admin_voit_toutes_les_transactions_et_peut_filtrer(): void
    {
        $admin = (string) Str::uuid();
        $this->transaction(['escrow_status' => Transaction::ESCROW_HELD]);
        $this->transaction(['escrow_status' => Transaction::ESCROW_DISPUTED]);

        $this->withHeaders($this->entetes($admin, 'admin'))
            ->getJson('/api/v1/escrow/transactions')
            ->assertOk()
            ->assertJsonPath('meta.total', 2);

        $this->withHeaders($this->entetes($admin, 'admin'))
            ->getJson('/api/v1/escrow/transactions?escrow_status=disputed')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.escrow_status', Transaction::ESCROW_DISPUTED);
    }

    public function test_partie_ne_voit_que_ses_transactions(): void
    {
        $user = (string) Str::uuid();
        $sienne = $this->transaction(['acheteur_id' => $user]);
        $this->transaction(); // autre partie

        $response = $this->withHeaders($this->entetes($user, 'particulier'))
            ->getJson('/api/v1/escrow/transactions')
            ->assertOk()
            ->assertJsonPath('meta.total', 1);

        $this->assertSame($sienne->id, $response->json('data.0.id'));
    }

    public function test_admin_consulte_n_importe_quelle_transaction(): void
    {
        $tx = $this->transaction(['escrow_status' => Transaction::ESCROW_DISPUTED, 'motif_litige' => 'delai_depasse']);

        $this->withHeaders($this->entetes((string) Str::uuid(), 'admin'))
            ->getJson('/api/v1/escrow/transactions/'.$tx->id)
            ->assertOk()
            ->assertJsonPath('data.id', $tx->id)
            ->assertJsonPath('data.motif_litige', 'delai_depasse')
            ->assertJsonPath('data.pin_visible', false);
    }

    public function test_etranger_recoit_403_et_transaction_inconnue_404(): void
    {
        $tx = $this->transaction();

        $this->withHeaders($this->entetes((string) Str::uuid(), 'particulier'))
            ->getJson('/api/v1/escrow/transactions/'.$tx->id)
            ->assertForbidden();

        $this->withHeaders($this->entetes((string) Str::uuid(), 'admin'))
            ->getJson('/api/v1/escrow/transactions/'.Str::uuid())
            ->assertNotFound();
    }

    public function test_liste_indisponible_renvoie_503_jamais_500(): void
    {
        $fake = new FakeTransactionConsultationService();
        $fake->exception = new RuntimeException('Timeout PostgreSQL simulé.');
        $this->app->instance(TransactionConsultationService::class, $fake);

        $this->withHeaders($this->entetes((string) Str::uuid(), 'admin'))
            ->getJson('/api/v1/escrow/transactions')
            ->assertStatus(503)
            ->assertJsonPath('message', 'Service escrow indisponible.');
    }

    public function test_detail_indisponible_renvoie_503_jamais_500(): void
    {
        $tx = $this->transaction();
        $fake = new FakeTransactionConsultationService();
        $fake->exception = new RuntimeException('Timeout PostgreSQL simulé.');
        $this->app->instance(TransactionConsultationService::class, $fake);

        $this->withHeaders($this->entetes((string) Str::uuid(), 'admin'))
            ->getJson('/api/v1/escrow/transactions/'.$tx->id)
            ->assertStatus(503)
            ->assertJsonPath('message', 'Service escrow indisponible.');
    }

    public function test_reponse_ne_divulgue_jamais_le_pin(): void
    {
        $tx = $this->transaction(['pin_hash' => bcrypt('1234'), 'pin_attempts' => 1]);

        $response = $this->withHeaders($this->entetes((string) Str::uuid(), 'admin'))
            ->getJson('/api/v1/escrow/transactions/'.$tx->id)
            ->assertOk();

        $this->assertArrayNotHasKey('pin_hash', $response->json('data'));
        $this->assertFalse($response->json('data.pin_visible'));
    }
}
