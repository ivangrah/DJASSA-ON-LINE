<?php

namespace Tests\Feature;

use App\Models\Transaction;
use App\Services\EscrowService;
use App\Services\FraisService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Flux financier du séquestre (Lot 3) : frais GeniusPay payés par l'acheteur,
 * commission Pro, répartition unique à la libération et invariant d'argent.
 */
class EscrowFinancialFlowTest extends TestCase
{
    use RefreshDatabase;

    private const PEPPER = 'pepper-de-test-pour-les-tests-0123456789';

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.security.pin_pepper', self::PEPPER);
    }

    // ---------------------------------------------------------------------
    // Checkout : frais, total et commission
    // ---------------------------------------------------------------------

    public function test_checkout_particulier_affiche_le_total_et_une_commission_nulle(): void
    {
        $this->internal->article['prix_actuel'] = 20000;

        $response = $this->checkout()->assertOk();

        // N = 20 000 ; 1 % + 100 FCFA : T = ceil(20 100 / 0,99) = 20 304 ; F = 304.
        $response->assertJsonPath('montant', '20304')
            ->assertJsonPath('montant_total', '20304')
            ->assertJsonPath('montant_bloque', '20000')
            ->assertJsonPath('frais.total', '304')
            ->assertJsonPath('frais.operateur', '0')
            ->assertJsonPath('commission', '0')
            ->assertJsonPath('vendeur_pro', false);

        $tx = Transaction::firstOrFail();
        $this->assertSame('20000.00', $tx->montant);       // N en base
        $this->assertSame('304.00', $tx->frais_escrow);    // F en base
        $this->assertSame('20304.00', $tx->montant_total); // T
        $this->assertSame('0.00', $tx->commission);
        $this->assertSame('20000.00', $tx->part_vendeur);
    }

    public function test_checkout_pro_prend_une_commission_de_5_pourcent(): void
    {
        $this->internal->article['prix_actuel'] = 20000;
        $this->internal->article['boutique_id'] = (string) Str::uuid();

        $this->checkout()->assertOk()
            ->assertJsonPath('commission', '1000')
            ->assertJsonPath('vendeur_pro', true);

        $tx = Transaction::firstOrFail();
        $this->assertSame('1000.00', $tx->commission);
        // P − C = 20 000 − 1 000.
        $this->assertSame('19000.00', $tx->part_vendeur);
    }

    public function test_checkout_avec_operateur_wave_ajoute_ses_frais(): void
    {
        $this->internal->article['prix_actuel'] = 20000;

        // 1 % + 1,5 % = 2,5 % : T = ceil(20 100 / 0,975) = 20 616 ; F = 616.
        $this->checkout(['operateur' => 'wave'])->assertOk()
            ->assertJsonPath('montant_total', '20616')
            ->assertJsonPath('operateur', 'wave')
            ->assertJsonPath('frais.operateur', '309') // round(20 616 × 1,5 %)
            ->assertJsonPath('frais.total', '616');
    }

    public function test_le_total_affiche_est_le_prix_plus_les_frais(): void
    {
        $this->internal->article['prix_actuel'] = 20000;

        $json = $this->checkout()->assertOk()->json();

        $this->assertSame(
            (int) $json['montant_bloque'] + (int) $json['frais']['total'],
            (int) $json['montant'],
        );
        $this->assertSame('20000', $json['montant_bloque']);
    }

    // ---------------------------------------------------------------------
    // Libération : répartition et idempotence
    // ---------------------------------------------------------------------

    public function test_liberation_particulier_verse_le_prix_sans_frais_deduits_deux_fois(): void
    {
        $tx = $this->transaction();

        $result = app(EscrowService::class)->verifierPin($tx, $tx->vendeur_id, '1234');

        $this->assertSame(Transaction::ESCROW_RELEASED, $result->escrow_status);
        $credits = $this->credits();
        $this->assertCount(1, $credits);
        $this->assertSame(20000.0, $credits[$tx->vendeur_id]); // jamais 20 000 − 304
        $this->assertSame('0.00', $result->commission_encaissee);
    }

    public function test_liberation_pro_avec_livreur_respecte_l_invariant(): void
    {
        $livreurId = (string) Str::uuid();
        $tx = $this->transaction([
            'vendeur_pro' => true,
            'commission' => 1000,
            'part_livraison_acheteur' => 500,
            'part_livraison_vendeur' => 500,
            'montant' => 20500,          // N = P + La
            'montant_total' => 20809,    // T = N + F
            'frais_escrow' => 309,
            'part_vendeur' => 18500,     // P − C − Lv
            'part_livreur' => 1000,      // L = La + Lv
            'livreur_id' => $livreurId,
        ]);

        $result = app(EscrowService::class)->verifierPin($tx, $tx->vendeur_id, '1234');

        $credits = $this->credits();
        $this->assertSame(18500.0, $credits[$tx->vendeur_id]);
        $this->assertSame(1000.0, $credits[$livreurId]);
        $this->assertSame('1000.00', $result->commission_encaissee);

        $this->assertTrue(app(FraisService::class)->invariantRespecte(
            (int) round((float) $result->montant),
            (int) round($credits[$tx->vendeur_id]),
            (int) round($credits[$livreurId]),
            (int) round((float) $result->commission_encaissee),
            (int) round((float) $result->rembourse),
        ), 'N = versé vendeur + versé livreur + commission + remboursé');
    }

    public function test_liberation_est_idempotente(): void
    {
        $tx = $this->transaction();
        $service = app(EscrowService::class);

        $service->verifierPin($tx, $tx->vendeur_id, '1234');
        $creditsApresPremiere = $this->credits();

        $again = $service->verifierPin($tx->fresh(), $tx->vendeur_id, '1234');

        $this->assertSame(Transaction::ESCROW_RELEASED, $again->escrow_status);
        $this->assertSame($creditsApresPremiere, $this->credits());
    }

    public function test_sans_mission_livreur_aucun_versement_au_livreur(): void
    {
        $tx = $this->transaction([
            'part_livreur' => 1000,
            'part_livraison_acheteur' => 500,
            'part_livraison_vendeur' => 500,
            'montant' => 20500,
            'montant_total' => 20809,
            'part_vendeur' => 18500,
            'livreur_id' => null,
        ]);

        app(EscrowService::class)->verifierPin($tx, $tx->vendeur_id, '1234');

        $this->assertSame([$tx->vendeur_id => 18500.0], $this->credits());
    }

    // ---------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------

    private function checkout(array $payload = []): \Illuminate\Testing\TestResponse
    {
        return $this->withHeader('X-User-Id', (string) Str::uuid())
            ->postJson('/api/v1/escrow/checkout', $payload + [
                'type' => 'achat',
                'article_id' => (string) Str::uuid(),
            ]);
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
            'commission' => 0,
            'part_vendeur' => 20000,
            'part_livreur' => 0,
            'escrow_status' => Transaction::ESCROW_HELD,
            'pin_hash' => Hash::make('1234'.self::PEPPER),
        ]);
    }

    /**
     * Montants effectivement crédités par destinataire : les opérations du
     * fake sont dédupliquées par clé d'idempotence, comme le ledger auth —
     * un rejeu du crédit (réponse perdue) ne compte qu'une fois.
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
