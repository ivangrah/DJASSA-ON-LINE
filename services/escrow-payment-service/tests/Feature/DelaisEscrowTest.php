<?php

namespace Tests\Feature;

use App\Models\Transaction;
use App\Services\BrevoNotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Support\FakeBrevoNotificationService;
use Tests\TestCase;

/**
 * Lot 9 : commande escrow:delais. Une transaction held trop ancienne passe en
 * litige, jamais en libération ; le PIN n'est jamais lu ni modifié.
 */
class DelaisEscrowTest extends TestCase
{
    use RefreshDatabase;

    private FakeBrevoNotificationService $brevo;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.escrow.delais.remise_heures' => 24,
            'services.escrow.delais.confirmation_heures' => 24,
            'services.escrow.delais.litige_heures' => 48,
        ]);

        $this->brevo = new FakeBrevoNotificationService();
        $this->app->instance(BrevoNotificationService::class, $this->brevo);
    }

    private function transaction(array $overrides = []): Transaction
    {
        return Transaction::create($overrides + [
            'acheteur_id' => (string) Str::uuid(),
            'vendeur_id' => (string) Str::uuid(),
            'article_id' => (string) Str::uuid(),
            'montant' => 20000,
            'escrow_status' => Transaction::ESCROW_HELD,
            'held_at' => now()->subHours(2),
            'pin_hash' => Hash::make('1234'),
        ]);
    }

    private function evenements(string $nom): int
    {
        return count(array_filter($this->events->events, fn (array $e) => $e['event'] === $nom));
    }

    public function test_lecture_seule_par_defaut_ne_change_rien(): void
    {
        $tx = $this->transaction(['remise_requise' => true, 'remise_confirmee_at' => now()->subHours(25)]);

        $this->artisan('escrow:delais')->assertSuccessful();

        $tx->refresh();
        $this->assertSame(Transaction::ESCROW_HELD, $tx->escrow_status);
        $this->assertNull($tx->disputed_at);
        $this->assertNull($tx->motif_litige);
        $this->assertSame([], $this->events->events);
        $this->assertSame([], $this->brevo->litiges);
    }

    public function test_remise_confirmee_depuis_plus_de_24h_sans_pin_passe_en_litige(): void
    {
        $tx = $this->transaction([
            'remise_requise' => true,
            'remise_confirmee_at' => now()->subHours(25),
            'pin_attempts' => 2,
        ]);
        $pinHash = $tx->pin_hash;

        $this->artisan('escrow:delais', ['--appliquer' => true])->assertSuccessful();

        $tx->refresh();
        $this->assertSame(Transaction::ESCROW_DISPUTED, $tx->escrow_status);
        $this->assertNotNull($tx->disputed_at);
        $this->assertSame('pin_non_saisi', $tx->motif_litige);
        $this->assertSame($pinHash, $tx->pin_hash); // le PIN n'est jamais touché
        $this->assertNull($tx->released_at);          // aucune libération automatique
        $this->assertSame(1, $this->evenements('escrow.disputed'));
        $this->assertCount(2, $this->brevo->litiges); // acheteur + vendeur
        $this->assertSame(['acheteur', 'vendeur'], array_column($this->brevo->litiges, 'role'));
    }

    public function test_sans_remise_ni_pin_apres_48h_passe_en_litige(): void
    {
        $tx = $this->transaction(['held_at' => now()->subHours(49)]);

        $this->artisan('escrow:delais', ['--appliquer' => true])->assertSuccessful();

        $tx->refresh();
        $this->assertSame(Transaction::ESCROW_DISPUTED, $tx->escrow_status);
        $this->assertSame('delai_depasse', $tx->motif_litige);
        $this->assertNull($tx->released_at);
    }

    public function test_remise_requise_non_confirmee_apres_24h_passe_en_litige(): void
    {
        $tx = $this->transaction(['remise_requise' => true, 'held_at' => now()->subHours(25)]);

        $this->artisan('escrow:delais', ['--appliquer' => true])->assertSuccessful();

        $tx->refresh();
        $this->assertSame(Transaction::ESCROW_DISPUTED, $tx->escrow_status);
        $this->assertSame('remise_non_confirmee', $tx->motif_litige);
    }

    public function test_transactions_recentes_non_touchees(): void
    {
        $sansRemise = $this->transaction(['held_at' => now()->subHours(47)]);
        $remiseRecente = $this->transaction(['remise_requise' => true, 'remise_confirmee_at' => now()->subHours(23)]);

        $this->artisan('escrow:delais', ['--appliquer' => true])->assertSuccessful();

        $this->assertSame(Transaction::ESCROW_HELD, $sansRemise->fresh()->escrow_status);
        $this->assertSame(Transaction::ESCROW_HELD, $remiseRecente->fresh()->escrow_status);
    }

    public function test_statuts_terminal_et_deja_en_litige_non_touches(): void
    {
        $disputed = $this->transaction(['escrow_status' => Transaction::ESCROW_DISPUTED, 'held_at' => now()->subDays(5)]);
        $released = $this->transaction(['escrow_status' => Transaction::ESCROW_RELEASED, 'held_at' => now()->subDays(5)]);
        $refunded = $this->transaction(['escrow_status' => Transaction::ESCROW_REFUNDED, 'held_at' => now()->subDays(5)]);

        $this->artisan('escrow:delais', ['--appliquer' => true])->assertSuccessful();

        $this->assertSame(Transaction::ESCROW_DISPUTED, $disputed->fresh()->escrow_status);
        $this->assertSame(Transaction::ESCROW_RELEASED, $released->fresh()->escrow_status);
        $this->assertSame(Transaction::ESCROW_REFUNDED, $refunded->fresh()->escrow_status);
        $this->assertSame([], $this->events->events);
    }

    public function test_second_passage_idempotent(): void
    {
        $tx = $this->transaction(['held_at' => now()->subHours(49)]);

        $this->artisan('escrow:delais', ['--appliquer' => true])->assertSuccessful();
        $disputedAt = $tx->fresh()->disputed_at;

        $this->artisan('escrow:delais', ['--appliquer' => true])->assertSuccessful();

        $this->assertSame(1, $this->evenements('escrow.disputed'));
        $this->assertCount(2, $this->brevo->litiges);
        $this->assertEquals($disputedAt, $tx->fresh()->disputed_at);
    }

    public function test_options_remplacent_les_delais_par_defaut(): void
    {
        $tx = $this->transaction(['held_at' => now()->subHours(5)]);

        $this->artisan('escrow:delais', ['--appliquer' => true])->assertSuccessful();
        $this->assertSame(Transaction::ESCROW_HELD, $tx->fresh()->escrow_status);

        $this->artisan('escrow:delais', ['--litige' => 4, '--appliquer' => true])->assertSuccessful();
        $this->assertSame(Transaction::ESCROW_DISPUTED, $tx->fresh()->escrow_status);
    }

    public function test_notification_indisponible_ne_bloque_pas_le_litige(): void
    {
        $tx = $this->transaction(['held_at' => now()->subHours(49)]);
        $this->internal->userException = new RuntimeException('timeout auth');

        $this->artisan('escrow:delais', ['--appliquer' => true])->assertSuccessful();

        $this->assertSame(Transaction::ESCROW_DISPUTED, $tx->fresh()->escrow_status);
        $this->assertSame([], $this->brevo->litiges);
        $this->assertSame(1, $this->evenements('escrow.disputed'));
    }

    public function test_held_at_absent_utilise_created_at(): void
    {
        $tx = $this->transaction(['held_at' => now()->subHours(1)]);
        \Illuminate\Support\Facades\DB::table('transactions')->where('id', $tx->id)->update([
            'held_at' => null,
            'created_at' => now()->subHours(49),
        ]);

        $this->artisan('escrow:delais', ['--appliquer' => true])->assertSuccessful();

        $this->assertSame(Transaction::ESCROW_DISPUTED, $tx->fresh()->escrow_status);
        $this->assertSame('delai_depasse', $tx->fresh()->motif_litige);
    }

    public function test_limite_borne_le_nombre_de_transactions_examinees(): void
    {
        $this->transaction(['held_at' => now()->subHours(49)]);
        $this->transaction(['held_at' => now()->subHours(49)]);

        $this->artisan('escrow:delais', ['--appliquer' => true, '--limite' => 1])->assertSuccessful();

        $this->assertSame(1, Transaction::where('escrow_status', Transaction::ESCROW_DISPUTED)->count());
        $this->assertSame(1, Transaction::where('escrow_status', Transaction::ESCROW_HELD)->count());
    }
}
