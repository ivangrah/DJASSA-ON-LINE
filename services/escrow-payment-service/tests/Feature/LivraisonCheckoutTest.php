<?php

namespace Tests\Feature;

use App\Models\Transaction;
use App\Services\EscrowService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Livraison facturée au checkout : montant optionnel (>= 0, défaut 0 =
 * comportement historique inchangé), parts via FraisService, et part du
 * livreur distribuée par le chemin de libération existant quand un livreur
 * est désigné. Sans livreur désigné, la livraison est refusée (422) pour
 * préserver l'invariant N = vendeur + livreur + commission.
 */
class LivraisonCheckoutTest extends TestCase
{
    use RefreshDatabase;

    private const PEPPER = 'pepper-de-test-pour-les-tests-0123456789';
    private const ACHETEUR = '11111111-1111-4111-8111-111111111111';

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.security.pin_pepper', self::PEPPER);
        $this->internal->article['prix_actuel'] = 20000;
    }

    public function test_checkout_avec_livraison_et_livreur_designe(): void
    {
        $livreurId = (string) Str::uuid();

        $this->withHeader('X-User-Id', self::ACHETEUR)
            ->postJson('/api/v1/escrow/checkout', [
                'type' => 'achat',
                'article_id' => (string) Str::uuid(),
                'livraison_fcfa' => 2000,
                'livreur_id' => $livreurId,
            ])
            ->assertOk();

        $tx = Transaction::firstOrFail();
        // N = prix (20 000) + livraison acheteur (2 000) ; C = 0 (particulier).
        $this->assertSame('22000.00', $tx->montant);
        $this->assertSame('2000.00', $tx->part_livraison_acheteur);
        $this->assertSame('0.00', $tx->part_livraison_vendeur);
        $this->assertSame('20000.00', $tx->part_vendeur);
        $this->assertNull($tx->part_livreur);
        $this->assertSame($livreurId, $tx->livreur_id);
        $this->assertSame('22000.00', number_format((float) $tx->part_vendeur + 2000, 2, '.', ''));
    }

    public function test_checkout_sans_livraison_reste_inchange(): void
    {
        $this->withHeader('X-User-Id', self::ACHETEUR)
            ->postJson('/api/v1/escrow/checkout', [
                'type' => 'achat',
                'article_id' => (string) Str::uuid(),
            ])
            ->assertOk();

        $tx = Transaction::firstOrFail();
        $this->assertSame('20000.00', $tx->montant);
        $this->assertSame('0.00', $tx->part_livraison_acheteur);
        $this->assertSame('0.00', $tx->part_livreur);
        $this->assertNull($tx->livreur_id);
    }

    public function test_livraison_sans_livreur_designe_refusee_en_422(): void
    {
        $this->withHeader('X-User-Id', self::ACHETEUR)
            ->postJson('/api/v1/escrow/checkout', [
                'type' => 'achat',
                'article_id' => (string) Str::uuid(),
                'livraison_fcfa' => 2000,
            ])
            ->assertStatus(422);

        $this->assertSame(0, Transaction::count());
    }

    public function test_liberation_distribue_la_part_livreur(): void
    {
        $livreurId = (string) Str::uuid();
        $vendeurId = (string) Str::uuid();
        $tx = Transaction::create([
            'acheteur_id' => self::ACHETEUR,
            'vendeur_id' => $vendeurId,
            'article_id' => (string) Str::uuid(),
            'type' => Transaction::TYPE_ACHAT,
            'prix_produit' => 20000,
            'montant' => 22000,
            'commission' => 0,
            'part_vendeur' => 20000,
            'part_livraison_acheteur' => 2000,
            'part_livraison_vendeur' => 0,
            'part_livreur' => null,
            'livreur_id' => $livreurId,
            'escrow_status' => Transaction::ESCROW_HELD,
            'pin_hash' => Hash::make('1234'.self::PEPPER),
        ]);

        // Convention actuelle du service (cf. RemiseLivraisonTest) : l'appelant
        // vérifie le PIN avec l'identifiant du vendeur — l'écart avec FR-57
        // (PIN saisi par l'acheteur) est documenté en résiduel, hors ce lot.
        app(EscrowService::class)->verifierPin($tx, $vendeurId, '1234');

        $this->assertSame(Transaction::ESCROW_RELEASED, $tx->fresh()->escrow_status);
        $this->assertSame(20000.0, $this->internal->soldes[$vendeurId] ?? null);
        $this->assertSame(2000.0, $this->internal->soldes[$livreurId] ?? null);
    }
}
