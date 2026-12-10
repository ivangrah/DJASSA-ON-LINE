<?php

namespace Tests\Feature;

use App\Models\Transaction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Arbitrage admin d'un litige escrow : libération forcée (disputed → released)
 * au vendeur, motif + clé d'idempotence obligatoires, rejeu sans second appel
 * GeniusPay ni double crédit wallet.
 */
class AdminForceReleaseTest extends TestCase
{
    use RefreshDatabase;

    private const PEPPER = 'pepper-de-test-pour-les-tests-0123456789';
    private const ADMIN_ID = '99999999-9999-4999-8999-999999999999';

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.security.pin_pepper', self::PEPPER);
        config()->set('services.geniuspay.api_key', 'clef-de-test');
        config()->set('services.geniuspay.api_secret', 'secret-de-test');

        Http::preventStrayRequests();
    }

    public function test_admin_libere_un_sequestre_dispute(): void
    {
        $this->fakeGeniusPay();
        $tx = $this->transaction();

        $response = $this->forceRelease($tx, 'force-release-1')
            ->assertOk()
            ->assertJsonPath('statut', 'released')
            ->assertJsonPath('idempotent', false)
            ->assertJsonPath('transaction.escrow_status', 'released');

        // m2 : transaction sérialisée par TransactionResource, jamais toArray() brut.
        $this->assertSame('20000.00', $response->json('transaction.montant_fcfa'));
        $this->assertArrayNotHasKey('montant', $response->json('transaction'));

        $tx->refresh();
        $this->assertSame(Transaction::ESCROW_RELEASED, $tx->escrow_status);
        $this->assertNotNull($tx->released_at);
        $this->assertSame('500.00', $tx->commission_encaissee);
        $this->assertSame('Article jamais recu signale par acheteur', $tx->motif_litige);
        $this->assertSame(1, $this->releaseCalls());

        // Crédit wallet du vendeur, dédupliqué par la clé escrow-release.
        $this->assertSame(19500.0, $this->internal->soldes[$tx->vendeur_id] ?? null);
        $this->assertArrayHasKey('escrow-release:'.$tx->id.':vendeur', $this->internal->operations);

        // Événement de libération avec la marque d'arbitrage admin.
        $released = collect($this->events->events)->where('event', 'escrow.released');
        $this->assertCount(1, $released);
        $this->assertSame('arbitrage_admin', $released->first()['payload']['liberation'] ?? null);
        $this->assertSame(self::ADMIN_ID, $released->first()['payload']['admin_id'] ?? null);

        // m1 : le motif d'arbitrage ne sort jamais dans l'événement diffusé ;
        // il reste confiné au seul SecurityLog.
        $this->assertArrayNotHasKey('motif_arbitrage', $released->first()['payload']);
    }

    public function test_rejeu_meme_cle_est_idempotent_sans_second_appel_geniuspay(): void
    {
        $this->fakeGeniusPay();
        $tx = $this->transaction();

        $this->forceRelease($tx, 'force-release-rejeu')->assertOk()->assertJsonPath('idempotent', false);
        $releasedAt = $tx->fresh()->released_at?->toIso8601String();

        $this->forceRelease($tx, 'force-release-rejeu')
            ->assertOk()
            ->assertJsonPath('statut', 'released')
            ->assertJsonPath('idempotent', true);

        $tx->refresh();
        $this->assertSame($releasedAt, $tx->released_at?->toIso8601String());
        $this->assertSame(1, $this->releaseCalls());
        $this->assertSame(19500.0, $this->internal->soldes[$tx->vendeur_id] ?? null);
        $this->assertCount(1, collect($this->events->events)->where('event', 'escrow.released'));
    }

    public function test_seul_un_admin_peut_forcer_la_liberation(): void
    {
        $this->fakeGeniusPay();
        $tx = $this->transaction();

        $this->withGatewayIdentity((string) Str::uuid(), 'particulier')
            ->withHeaders(['Idempotency-Key' => 'force-release-non-admin'])
            ->postJson('/api/v1/escrow/admin/transactions/'.$tx->id.'/force-release', [
                'motif' => 'Arbitrage admin',
            ])->assertForbidden();

        $this->assertSame(Transaction::ESCROW_DISPUTED, $tx->fresh()->escrow_status);
        $this->assertSame(0, $this->releaseCalls());
    }

    public function test_motif_absent_est_refuse(): void
    {
        $this->fakeGeniusPay();
        $tx = $this->transaction();

        $this->withGatewayIdentity(self::ADMIN_ID, 'admin')
            ->withHeaders(['Idempotency-Key' => 'force-release-sans-motif'])
            ->postJson('/api/v1/escrow/admin/transactions/'.$tx->id.'/force-release', [])
            ->assertUnprocessable();

        $this->assertSame(Transaction::ESCROW_DISPUTED, $tx->fresh()->escrow_status);
        $this->assertSame(0, $this->releaseCalls());
    }

    public function test_cle_idempotence_absente_est_refusee(): void
    {
        $this->fakeGeniusPay();
        $tx = $this->transaction();

        // Ni corps ni header Idempotency-Key.
        $this->withGatewayIdentity(self::ADMIN_ID, 'admin')
            ->postJson('/api/v1/escrow/admin/transactions/'.$tx->id.'/force-release', [
                'motif' => 'Arbitrage admin',
            ])->assertUnprocessable();

        $this->assertSame(Transaction::ESCROW_DISPUTED, $tx->fresh()->escrow_status);
        $this->assertSame(0, $this->releaseCalls());
    }

    public function test_sequestre_held_est_refuse_en_409(): void
    {
        $this->fakeGeniusPay();
        $tx = $this->transaction(['escrow_status' => Transaction::ESCROW_HELD]);

        $this->forceRelease($tx, 'force-release-held')->assertStatus(409);

        $this->assertSame(Transaction::ESCROW_HELD, $tx->fresh()->escrow_status);
        $this->assertSame(0, $this->releaseCalls());
    }

    public function test_remise_requise_non_confirmee_est_refusee_en_409(): void
    {
        $this->fakeGeniusPay();
        $tx = $this->transaction([
            'remise_requise' => true,
            'remise_confirmee_at' => null,
        ]);

        $this->forceRelease($tx, 'force-release-remise')->assertStatus(409);

        $tx->refresh();
        $this->assertSame(Transaction::ESCROW_DISPUTED, $tx->escrow_status);
        $this->assertNull($tx->released_at);
        $this->assertSame(0, $this->releaseCalls());
    }

    public function test_dispute_avec_livreur_credite_vendeur_et_livreur(): void
    {
        $this->fakeGeniusPay();
        $livreurId = (string) Str::uuid();
        $tx = $this->transaction([
            'commission' => 500,
            'part_vendeur' => 18500,
            'part_livreur' => 1000,
            'livreur_id' => $livreurId,
        ]);

        $this->forceRelease($tx, 'force-release-livreur')
            ->assertOk()
            ->assertJsonPath('statut', 'released');

        $this->assertSame(Transaction::ESCROW_RELEASED, $tx->fresh()->escrow_status);
        $this->assertSame(18500.0, $this->internal->soldes[$tx->vendeur_id] ?? null);
        $this->assertSame(1000.0, $this->internal->soldes[$livreurId] ?? null);
        $this->assertArrayHasKey('escrow-release:'.$tx->id.':vendeur', $this->internal->operations);
        $this->assertArrayHasKey('escrow-release:'.$tx->id.':livreur', $this->internal->operations);
        $this->assertSame(1, $this->releaseCalls());
    }

    public function test_geniuspay_refuse_la_liberation_422_aucun_effet(): void
    {
        // M3 : GeniusPay refuse (500) => 422, aucun changement d'état, aucun
        // crédit wallet, aucun événement escrow.released.
        Http::fake([
            '*/payments/*/release' => Http::response(['message' => 'GeniusPay refuse'], 500),
        ]);
        $tx = $this->transaction();
        $commissionAvant = $tx->commission_encaissee;

        $this->forceRelease($tx, 'force-release-geniuspay-ko')->assertStatus(422);

        $tx->refresh();
        $this->assertSame(Transaction::ESCROW_DISPUTED, $tx->escrow_status);
        $this->assertNull($tx->released_at);
        $this->assertSame($commissionAvant, $tx->commission_encaissee);

        // Zéro crédit wallet : aucune opération du fake interne, aucun solde.
        $this->assertEmpty($this->internal->operations);
        $this->assertEmpty($this->internal->soldes);
        $this->assertNotContains('creditWallet', array_column($this->internal->calls, 0));

        // Zéro événement de libération ; un seul appel HTTP (le /release refusé).
        $this->assertCount(0, collect($this->events->events)->where('event', 'escrow.released'));
        $this->assertSame(1, $this->releaseCalls());
        $this->assertCount(1, Http::recorded());
    }

    public function test_acteur_id_du_corps_ignore_admin_du_header_fait_foi(): void
    {
        $this->fakeGeniusPay();
        $tx = $this->transaction();
        $acteurCorps = (string) Str::uuid();

        $this->withGatewayIdentity(self::ADMIN_ID, 'admin')
            ->withHeaders(['Idempotency-Key' => 'force-release-acteur-spoofe'])
            ->postJson('/api/v1/escrow/admin/transactions/'.$tx->id.'/force-release', [
                'motif' => 'Arbitrage apres examen des preuves',
                'acteur_id' => $acteurCorps,
            ])->assertOk();

        $released = collect($this->events->events)->where('event', 'escrow.released');
        $this->assertCount(1, $released);
        $this->assertSame(self::ADMIN_ID, $released->first()['payload']['admin_id'] ?? null);
        $this->assertNotSame($acteurCorps, $released->first()['payload']['admin_id'] ?? null);
    }

    public function test_m1_actuel_nouvelle_cle_sur_transaction_deja_liberee_reste_idempotente(): void
    {
        // M1 (comportement actuel) : l'idempotence repose sur l'état released,
        // pas sur la clé client. Une NOUVELLE clé sur une transaction déjà
        // libérée répond 200 idempotent, sans second appel GeniusPay au total.
        $this->fakeGeniusPay();
        $tx = $this->transaction();

        $this->forceRelease($tx, 'force-release-cle-1')->assertOk()->assertJsonPath('idempotent', false);
        $releasedAt = $tx->fresh()->released_at?->toIso8601String();

        $this->forceRelease($tx, 'force-release-cle-2-NOUVELLE')
            ->assertOk()
            ->assertJsonPath('statut', 'released')
            ->assertJsonPath('idempotent', true);

        $this->assertSame(1, $this->releaseCalls());
        $this->assertSame($releasedAt, $tx->fresh()->released_at?->toIso8601String());
        $this->assertSame(19500.0, $this->internal->soldes[$tx->vendeur_id] ?? null);
    }

    public function test_m1_actuel_meme_cle_reutilisee_sur_seconde_transaction_libere_aussi(): void
    {
        // M1 (comportement actuel, figé en attendant le lot DBA de stockage
        // dédié) : la clé client n'est ni persistée ni détectée en réemploi
        // cross-transaction. La même clé sur une seconde transaction disputed
        // libère donc la seconde aussi — aucun refus cross-transaction.
        $this->fakeGeniusPay();
        $tx1 = $this->transaction();
        $tx2 = $this->transaction();

        $this->forceRelease($tx1, 'force-release-cle-partagee')->assertOk();
        $this->forceRelease($tx2, 'force-release-cle-partagee')
            ->assertOk()
            ->assertJsonPath('statut', 'released');

        $this->assertSame(Transaction::ESCROW_RELEASED, $tx1->fresh()->escrow_status);
        $this->assertSame(Transaction::ESCROW_RELEASED, $tx2->fresh()->escrow_status);
        $this->assertSame(2, $this->releaseCalls());
        $this->assertSame(19500.0, $this->internal->soldes[$tx1->vendeur_id] ?? null);
        $this->assertSame(19500.0, $this->internal->soldes[$tx2->vendeur_id] ?? null);
    }

    // ---------------------------------------------------------------------
    // Helpers (patrons de RemboursementReversementTest)
    // ---------------------------------------------------------------------

    private function fakeGeniusPay(): void
    {
        Http::fake([
            '*/payments/*/release' => Http::response(['ok' => true]),
        ]);
    }

    private function forceRelease(Transaction $tx, string $key): TestResponse
    {
        return $this->withGatewayIdentity(self::ADMIN_ID, 'admin')
            ->withHeaders(['Idempotency-Key' => $key])
            ->postJson('/api/v1/escrow/admin/transactions/'.$tx->id.'/force-release', [
                'motif' => 'Preuves examinees : liberation au vendeur',
            ]);
    }

    private function releaseCalls(): int
    {
        $count = 0;
        foreach (Http::recorded() as [$request]) {
            if (str_contains($request->url(), '/release')) {
                $count++;
            }
        }

        return $count;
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
            'commission' => 500,
            'part_vendeur' => 19500,
            'part_livreur' => 0,
            'escrow_status' => Transaction::ESCROW_DISPUTED,
            'disputed_at' => now(),
            'motif_litige' => 'Article jamais recu signale par acheteur',
            'geniuspay_ref' => 'DJASSA-ACHAT-'.Str::uuid(),
            'pin_hash' => Hash::make('1234'.self::PEPPER),
        ]);
    }
}
