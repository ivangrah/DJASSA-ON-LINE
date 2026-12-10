<?php

namespace Tests\Feature;

use App\Models\Transaction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Lot livreur auto — checkout plateforme : commune seule (sans livreur_id
 * client) → désignation auto AVANT création de TX, tarif snapshoté facturé,
 * mission créée avec le même livreur. Aucun candidat → 422, zéro TX.
 */
class LivraisonAutoTest extends TestCase
{
    use RefreshDatabase;

    private const ACHETEUR = '11111111-1111-4111-8111-111111111111';
    private const VENDEUR = '22222222-2222-4222-8222-222222222222';
    private const LIVREUR_DESIGNE = '33333333-3333-4333-8333-333333333333';

    protected function setUp(): void
    {
        parent::setUp();

        $this->internal->article['prix_actuel'] = 20000;
        $this->internal->article['utilisateur_id'] = self::VENDEUR;
        $this->internal->article['ville'] = 'Yopougon';
        config([
            'services.geniuspay.api_key' => '',
            'services.geniuspay.api_secret' => '',
        ]);
    }

    private function checkoutCommuneSeule()
    {
        return $this->withGatewayIdentity(self::ACHETEUR)
            ->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson('/api/v1/escrow/checkout', [
                'type' => 'achat',
                'article_id' => (string) Str::uuid(),
                'commune_destination' => 'Plateau',
            ]);
    }

    public function test_commune_seule_designation_ok_tarif_et_mission_meme_livreur(): void
    {
        $this->internal->livreurDesigneAuto = [
            'livreur_id' => self::LIVREUR_DESIGNE,
            'tarif_snapshot_fcfa' => 2500,
        ];

        // Le chemin plateforme existant répond 200 (pas 201) : contrat inchangé.
        $this->checkoutCommuneSeule()->assertOk();

        // Désignation appelée avant création, avec la commune d'enlèvement lue de l'article.
        $this->assertSame(
            [['commune_destination' => 'Plateau', 'commune_enlevement' => 'Yopougon']],
            $this->internal->designeAutoAppels
        );
        // Le bloc tarif par livreur fourni n'a pas été appelé dans le cas auto.
        $appelsTarif = array_filter($this->internal->calls, fn ($c) => $c[0] === 'getLivreurTarif');
        $this->assertCount(0, $appelsTarif);

        $tx = Transaction::firstOrFail();
        $this->assertSame('2500.00', $tx->part_livraison_acheteur);
        $this->assertSame('0.00', $tx->part_livraison_vendeur);
        $this->assertSame('2500.00', $tx->part_livreur);
        $this->assertSame(self::LIVREUR_DESIGNE, $tx->livreur_id);
        $this->assertSame('22500.00', $tx->montant); // prix + tarif snapshoté

        // Mission déclenchée avec le MÊME livreur_id que la TX.
        $this->assertCount(1, $this->internal->missionsCreees);
        $this->assertSame(
            [$tx->id, 'Yopougon', 'Plateau', self::LIVREUR_DESIGNE],
            $this->internal->missionsCreees[0]
        );
    }

    public function test_commune_seule_aucun_candidat_422_zero_transaction(): void
    {
        $this->internal->livreurDesigneAuto = null; // 422 aucun candidat côté auth

        $this->checkoutCommuneSeule()
            ->assertStatus(422)
            ->assertJsonPath('erreur', 'livreur_auto_introuvable')
            ->assertJsonPath('message', 'Aucun livreur disponible pour livrer vers cette commune.');

        $this->assertSame(0, Transaction::count());
        $this->assertCount(0, $this->internal->missionsCreees);
    }

    public function test_commune_seule_designe_indisponible_502_zero_transaction(): void
    {
        $this->internal->livreurDesigneAutoException = new \RuntimeException('Service auth injoignable.', 502);

        $this->checkoutCommuneSeule()
            ->assertStatus(502)
            ->assertJsonPath('erreur', 'tarif_livreur_indisponible');

        $this->assertSame(0, Transaction::count());
    }

    public function test_sans_commune_aucune_designation_regression(): void
    {
        $this->withGatewayIdentity(self::ACHETEUR)
            ->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson('/api/v1/escrow/checkout', [
                'type' => 'achat',
                'article_id' => (string) Str::uuid(),
            ])
            ->assertOk();

        $this->assertCount(0, $this->internal->designeAutoAppels);
        $tx = Transaction::firstOrFail();
        $this->assertNull($tx->livreur_id);
        $this->assertSame('0.00', $tx->part_livraison_acheteur);
        $this->assertSame('20000.00', $tx->montant);
        $this->assertCount(0, $this->internal->missionsCreees);
    }
}
