<?php

namespace Tests\Feature;

use App\Models\Remboursement;
use App\Models\Reversement;
use App\Models\Transaction;
use App\Services\EscrowService;
use App\Services\FraisService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Lot 4 : remboursements (séquestre puis trésorerie) et reversements Mobile
 * Money. Idempotence, contrôle des fonds disponibles et invariant vérifiés.
 */
class RemboursementReversementTest extends TestCase
{
    use RefreshDatabase;

    private const PEPPER = 'pepper-de-test-pour-les-tests-0123456789';

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.security.pin_pepper', self::PEPPER);
        // Sortir du mode MOCK : les appels GeniusPay sont réellement exercés (fakes HTTP).
        config()->set('services.geniuspay.api_key', 'clef-de-test');
        config()->set('services.geniuspay.api_secret', 'secret-de-test');

        Http::preventStrayRequests();
    }

    // ---------------------------------------------------------------------
    // Remboursements
    // ---------------------------------------------------------------------

    public function test_remboursement_total_avant_livraison(): void
    {
        $this->fakeGeniusPay();
        $tx = $this->transaction();

        $this->rembourser($tx, ['montant' => 20000], 'refund-total')
            ->assertOk()
            ->assertJsonPath('statut', 'reussi')
            ->assertJsonPath('idempotent', false);

        $tx->refresh();
        $this->assertSame(Transaction::ESCROW_REFUNDED, $tx->escrow_status);
        $this->assertSame('20000.00', $tx->rembourse);
        $this->assertSame(Transaction::REMBOURSEMENT_TOTAL, $tx->statut_remboursement);
        $this->assertNotNull($tx->refunded_at);

        $remboursement = Remboursement::firstOrFail();
        $this->assertSame(Remboursement::STATUT_REUSSI, $remboursement->statut);
        $this->assertSame(Remboursement::SOURCE_SEQUESTRE, $remboursement->source);
        $this->assertSame('GP-REFUND-OK', $remboursement->geniuspay_refund_ref);

        Http::assertSent(fn (HttpRequest $request) => str_contains($request->url(), '/refund')
            && $request['amount'] === 20000 // XOF entier (doc legacy), plus de centimes
            && $request->hasHeader('Idempotency-Key', 'refund-total'));
    }

    public function test_remboursement_partiel_50_pourcent_laisse_la_commande_en_cours(): void
    {
        $this->fakeGeniusPay();
        $tx = $this->transaction();

        $this->rembourser($tx, ['montant' => 10000], 'refund-partiel')->assertOk();

        $tx->refresh();
        $this->assertSame(Transaction::ESCROW_HELD, $tx->escrow_status);
        $this->assertSame('10000.00', $tx->rembourse);
        $this->assertSame(Transaction::REMBOURSEMENT_PARTIEL, $tx->statut_remboursement);
        $this->assertNull($tx->refunded_at);
        // Le solde restant est toujours disponible en séquestre.
        $this->assertSame(10000.0, (float) $tx->montant - (float) $tx->rembourse);
    }

    public function test_remboursement_apres_distribution_est_finance_par_la_tresorerie(): void
    {
        $this->fakeGeniusPay();
        $tx = $this->transaction([
            'escrow_status' => Transaction::ESCROW_RELEASED,
            'released_at' => now(),
            'commission' => 1000,
            'commission_encaissee' => 1000,
            'part_vendeur' => 19000,
        ]);

        $this->rembourser($tx, ['montant' => 600], 'refund-tresorerie')->assertOk();

        $tx->refresh();
        // Aucun solde négatif fictif : l'état distribué ne change pas.
        $this->assertSame(Transaction::ESCROW_RELEASED, $tx->escrow_status);
        $this->assertSame('0.00', $tx->rembourse);
        $this->assertSame(Transaction::REMBOURSEMENT_TRESORERIE, $tx->statut_remboursement);
        $this->assertSame(Remboursement::SOURCE_TRESORERIE, Remboursement::firstOrFail()->source);

        // Trésorerie restante : 1 000 − 600 = 400.
        $this->rembourser($tx, ['montant' => 500], 'refund-tresorerie-trop')
            ->assertStatus(422);
        $this->assertSame(1, Remboursement::count());
    }

    public function test_remboursement_au_dela_du_solde_est_refuse(): void
    {
        $this->fakeGeniusPay();
        $tx = $this->transaction();

        $this->rembourser($tx, ['montant' => 25000], 'refund-trop')->assertStatus(422);

        $this->assertSame('0.00', $tx->fresh()->rembourse);
        $this->assertSame(0, Remboursement::count());
        Http::assertNothingSent();
    }

    public function test_double_appel_est_idempotent(): void
    {
        $this->fakeGeniusPay();
        $tx = $this->transaction();

        $this->rembourser($tx, ['montant' => 10000], 'refund-idem')->assertOk();
        $this->rembourser($tx, ['montant' => 10000], 'refund-idem')
            ->assertOk()
            ->assertJsonPath('idempotent', true);

        $this->assertSame('10000.00', $tx->fresh()->rembourse);
        $this->assertSame(1, Remboursement::count());
        Http::assertSentCount(1);
    }

    public function test_les_frais_ne_sont_jamais_deduits_deux_fois(): void
    {
        $this->fakeGeniusPay();
        // N = 20 000, F = 304, T = 20 304.
        $tx = $this->transaction();

        $this->rembourser($tx, ['montant' => 5000], 'frais-1')->assertOk();
        $this->rembourser($tx, ['montant' => 15000], 'frais-2')->assertOk();

        $montants = [];
        Http::assertSent(function (HttpRequest $request) use (&$montants): bool {
            if (str_contains($request->url(), '/refund')) {
                $montants[] = $request['amount'];
            }

            return true;
        });
        sort($montants);

        // Le remboursement porte sur le séquestre N uniquement : ni N − F, ni T.
        $this->assertSame([5000, 15000], $montants);
        $this->assertSame(20000, array_sum($montants));
        $this->assertSame('20000.00', $tx->fresh()->rembourse);
    }

    public function test_invariant_respecte_apres_remboursement_partiel_puis_liberation(): void
    {
        $this->fakeGeniusPay();
        $tx = $this->transaction();

        $this->rembourser($tx, ['montant' => 5000], 'partiel-avant-release')->assertOk();

        $result = app(EscrowService::class)->verifierPin($tx->fresh(), $tx->vendeur_id, '1234');

        $credits = $this->credits();
        $this->assertSame(15000.0, $credits[$tx->vendeur_id]); // 20 000 − 5 000
        $this->assertTrue(app(FraisService::class)->invariantRespecte(
            20000,
            (int) round($credits[$tx->vendeur_id]),
            0,
            (int) round((float) $result->commission_encaissee),
            (int) round((float) $result->rembourse),
        ), 'N = versé vendeur + versé livreur + commission + remboursé');
    }

    public function test_remboursement_refuse_sur_transaction_initiee(): void
    {
        $this->fakeGeniusPay();
        $tx = $this->transaction(['escrow_status' => Transaction::ESCROW_INITIATED]);

        $this->rembourser($tx, ['montant' => 1000], 'refund-init')->assertStatus(422);

        $this->assertSame(0, Remboursement::count());
        Http::assertNothingSent();
    }

    // ---------------------------------------------------------------------
    // Reversements
    // ---------------------------------------------------------------------

    public function test_payout_vendeur_et_livreur(): void
    {
        $this->fakeGeniusPay();
        $livreurId = (string) Str::uuid();
        $tx = $this->transaction([
            'escrow_status' => Transaction::ESCROW_RELEASED,
            'released_at' => now(),
            'commission' => 500,
            'commission_encaissee' => 500,
            'part_vendeur' => 18500,
            'part_livreur' => 1000,
            'livreur_id' => $livreurId,
        ]);

        $this->payout($tx, [
            ['role' => 'vendeur', 'operateur' => 'wave', 'numero' => '+2250102030405'],
            ['role' => 'livreur', 'operateur' => 'orange', 'numero' => '+2250506070809'],
        ], 'payout-1')->assertOk()->assertJsonPath('statut', 'reussi');

        $this->assertSame(2, Reversement::count());
        $this->assertSame([Reversement::STATUT_REUSSI], Reversement::pluck('statut')->unique()->values()->all());

        $vendeur = Reversement::where('role_beneficiaire', Reversement::ROLE_VENDEUR)->firstOrFail();
        $this->assertSame('18500.00', $vendeur->montant);
        $this->assertSame('****0405', $vendeur->destination);
        $this->assertSame('GP-PAYOUT-OK-1', $vendeur->payout_ref);

        $livreur = Reversement::where('role_beneficiaire', Reversement::ROLE_LIVREUR)->firstOrFail();
        $this->assertSame('1000.00', $livreur->montant);
        $this->assertSame($livreurId, $livreur->beneficiaire_id);

        Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/payouts') && $r['amount'] === 18500);
        Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/payouts') && $r['amount'] === 1000);
    }

    public function test_echec_payout_est_trace_sans_changer_la_transaction(): void
    {
        Http::fake(['*/payouts' => Http::response(['message' => 'Compte bénéficiaire invalide'], 422)]);
        $tx = $this->transaction([
            'escrow_status' => Transaction::ESCROW_RELEASED,
            'released_at' => now(),
            'part_vendeur' => 20000,
        ]);

        $this->payout($tx, [
            ['role' => 'vendeur', 'operateur' => 'wave', 'numero' => '+2250102030405'],
        ], 'payout-ko')->assertStatus(422);

        $this->assertSame(Transaction::ESCROW_RELEASED, $tx->fresh()->escrow_status);

        $reversement = Reversement::firstOrFail();
        $this->assertSame(Reversement::STATUT_ECHOUE, $reversement->statut);
        $this->assertStringContainsString('invalide', (string) $reversement->message);
    }

    public function test_payout_idempotent(): void
    {
        $this->fakeGeniusPay();
        $tx = $this->transaction([
            'escrow_status' => Transaction::ESCROW_RELEASED,
            'released_at' => now(),
            'part_vendeur' => 20000,
        ]);
        $beneficiaires = [['role' => 'vendeur', 'operateur' => 'wave', 'numero' => '+2250102030405']];

        $this->payout($tx, $beneficiaires, 'payout-idem')->assertOk();
        $this->payout($tx, $beneficiaires, 'payout-idem')
            ->assertOk()
            ->assertJsonPath('idempotent', true);

        $this->assertSame(1, Reversement::count());
        Http::assertSentCount(1);
    }

    public function test_payout_refuse_avant_liberation(): void
    {
        $this->fakeGeniusPay();
        $tx = $this->transaction();

        $this->payout($tx, [
            ['role' => 'vendeur', 'operateur' => 'wave', 'numero' => '+2250102030405'],
        ], 'payout-held')->assertStatus(422);

        $this->assertSame(0, Reversement::count());
        Http::assertNothingSent();
    }

    // ---------------------------------------------------------------------
    // Protection des routes
    // ---------------------------------------------------------------------

    public function test_seul_un_admin_peut_rembourser(): void
    {
        $this->fakeGeniusPay();
        $tx = $this->transaction();

        $this->withGatewayIdentity('11111111-1111-4111-8111-111111111111', 'particulier')->withHeaders(['Idempotency-Key' => 'refund-non-admin'])
            ->postJson('/api/v1/escrow/admin/transactions/'.$tx->id.'/refund', ['montant' => 1000, 'motif' => 'Test'])
            ->assertForbidden();

        Http::assertNothingSent();
    }

    public function test_acteur_gateway_prioritaire_sur_l_acteur_id_du_corps(): void
    {
        // Sur refund/payout admin, l'acteur lu dans le header X-User-Id
        // vérifié de la gateway prime sur acteur_id du corps.
        $this->fakeGeniusPay();
        $tx = $this->transaction();
        $acteurGateway = (string) Str::uuid();
        $acteurCorps = (string) Str::uuid();

        $this->rembourser($tx, ['acteur_id' => $acteurCorps, 'montant' => 1000], 'refund-acteur-header', ['X-User-Id' => $acteurGateway])
            ->assertOk();
        $this->assertSame($acteurGateway, Remboursement::where('idempotency_key', 'refund-acteur-header')->firstOrFail()->acteur_id);
    }

    public function test_acteur_id_du_corps_ignore_acteur_vient_des_en_tetes_signes(): void
    {
        // LOT2 A2 : le repli acteur_id du corps est supprimé côté
        // TransactionController — seul X-User-Id vérifié fait foi.
        $this->fakeGeniusPay();
        $tx = $this->transaction();
        $acteurCorps = (string) Str::uuid();
        $acteurSigne = (string) Str::uuid();

        $this->withGatewayIdentity($acteurSigne, 'admin')->withHeaders(['Idempotency-Key' => 'refund-acteur-corps'])
            ->postJson('/api/v1/escrow/admin/transactions/'.$tx->id.'/refund', [
                'montant' => 1000, 'motif' => 'Test', 'acteur_id' => $acteurCorps,
            ])->assertOk();
        $acteurEnregistre = Remboursement::where('idempotency_key', 'refund-acteur-corps')->firstOrFail()->acteur_id;
        $this->assertSame($acteurSigne, $acteurEnregistre);
        $this->assertNotSame($acteurCorps, $acteurEnregistre);
    }

    public function test_route_interne_refund_exige_la_signature(): void
    {
        $tx = $this->transaction();

        $this->postJson(
            '/internal/escrow/transactions/'.$tx->id.'/refund',
            ['montant' => 1000, 'motif' => 'Test'],
            ['Idempotency-Key' => 'interne-sans-signature'],
        )->assertUnauthorized();
    }

    public function test_route_interne_refund_signee(): void
    {
        $this->fakeGeniusPay();
        $tx = $this->transaction();
        $body = ['montant' => 1000, 'motif' => 'Remboursement interne'];
        $path = '/internal/escrow/transactions/'.$tx->id.'/refund';
        $signature = hash_hmac('sha256', "POST\n".$path."\n".json_encode($body), (string) config('services.internal.signing_key'));

        $this->postJson($path, $body, [
            'Idempotency-Key' => 'interne-ok',
            'X-Djassa-Signature' => $signature,
        ])->assertOk();

        $this->assertSame('1000.00', $tx->fresh()->rembourse);
    }

    // ---------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------

    /** @param array<string, mixed> $overrides stubs HTTP prioritaires */
    private function fakeGeniusPay(array $overrides = []): void
    {
        // Références uniques par mouvement (comme GeniusPay) : payout_ref
        // et geniuspay_refund_ref sont uniques en base, jamais partagées.
        $sequencePayout = 0;
        $sequenceRefund = 0;
        Http::fake($overrides + [
            '*/payments/*/refund' => function (HttpRequest $request) use (&$sequenceRefund) {
                $sequenceRefund++;

                return Http::response(['reference' => $sequenceRefund === 1 ? 'GP-REFUND-OK' : 'GP-REFUND-OK-'.$sequenceRefund]);
            },
            '*/payouts' => function (HttpRequest $request) use (&$sequencePayout) {
                $sequencePayout++;

                return Http::response(['reference' => 'GP-PAYOUT-OK-'.$sequencePayout]);
            },
            '*/payments/*/release' => Http::response(['ok' => true]),
        ]);
    }

    private function rembourser(Transaction $tx, array $payload = [], string $key = 'refund-1', array $headers = []): TestResponse
    {
        $id = (string) ($headers['X-User-Id'] ?? Str::uuid());
        $role = (string) ($headers['X-User-Role'] ?? 'admin');
        unset($headers['X-User-Id'], $headers['X-User-Role']);

        return $this->withGatewayIdentity($id, $role)->withHeaders($headers + [
            'Idempotency-Key' => $key,
        ])->postJson('/api/v1/escrow/admin/transactions/'.$tx->id.'/refund', $payload + [
            'montant' => 20000,
            'motif' => 'Test remboursement',
        ]);
    }

    private function payout(Transaction $tx, array $beneficiaires, string $key = 'payout-1', array $headers = []): TestResponse
    {
        $id = (string) ($headers['X-User-Id'] ?? Str::uuid());
        $role = (string) ($headers['X-User-Role'] ?? 'admin');
        unset($headers['X-User-Id'], $headers['X-User-Role']);

        return $this->withGatewayIdentity($id, $role)->withHeaders($headers + [
            'Idempotency-Key' => $key,
        ])->postJson('/api/v1/escrow/admin/transactions/'.$tx->id.'/payout', [
            'beneficiaires' => $beneficiaires,
        ]);
    }

    private function transaction(array $overrides = []): Transaction
    {
        $tx = Transaction::create($overrides + [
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
            'escrow_status' => Transaction::ESCROW_HELD,
            'geniuspay_ref' => 'DJASSA-ACHAT-'.Str::uuid(),
            'pin_hash' => Hash::make('1234'.self::PEPPER),
        ]);

        // Wallet déjà crédité à la libération : le payout en est un retrait.
        $this->internal->definirSolde($tx->vendeur_id, (float) $tx->part_vendeur);
        if ($tx->livreur_id !== null) {
            $this->internal->definirSolde((string) $tx->livreur_id, (float) $tx->part_livreur);
        }

        return $tx;
    }

    /**
     * Montants effectivement crédités par destinataire : les opérations du
     * fake sont dédupliquées par clé d'idempotence, comme le ledger auth.
     *
     * @return array<string, float>
     */
    private function credits(): array
    {
        $credits = [];
        foreach ($this->internal->operations as $operation) {
            if (in_array($operation['type'], ['credit', 'compensation'], true)) {
                $credits[$operation['user_id']] = ($credits[$operation['user_id']] ?? 0) + $operation['montant'];
            }
        }

        return $credits;
    }
}
