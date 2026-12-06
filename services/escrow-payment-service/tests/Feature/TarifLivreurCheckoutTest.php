<?php

namespace Tests\Feature;

use App\Models\Transaction;
use App\Services\InternalApiClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

/**
 * Amendement Lot 2 — tarif forfaitaire livreur par commune snapshoté au
 * checkout plateforme (et signature interne réelle du client auth).
 * Le tarif publié par le livreur remplace la règle historique La+Lv
 * quand il est disponible ; absent/erreur → jamais de montant inventé.
 */
class TarifLivreurCheckoutTest extends TestCase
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

        // Hermétisme : mock GeniusPay déterministe même avec les clés du conteneur.
        config([
            'services.geniuspay.api_key' => '',
            'services.geniuspay.api_secret' => '',
        ]);
    }

    private function checkoutPlateforme(array $extra = []): \Illuminate\Testing\TestResponse
    {
        return $this->withHeader('X-User-Id', self::ACHETEUR)
            ->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson('/api/v1/escrow/checkout', array_merge([
                'type' => 'achat',
                'article_id' => (string) Str::uuid(),
                'livreur_id' => self::LIVREUR,
            ], $extra));
    }

    public function test_plateforme_avec_tarif_snapshot(): void
    {
        $this->internal->livreurTarif = [
            'livreur_id' => self::LIVREUR,
            'commune' => 'Yopougon',
            'montant_fcfa' => '2500.00',
        ];

        // livraison_fcfa historique (1000) remplacée par le tarif snapshoté.
        $this->checkoutPlateforme([
            'livraison_fcfa' => 1000,
            'commune_destination' => 'Yopougon',
        ])->assertOk();

        $tx = Transaction::firstOrFail();
        $this->assertSame('plateforme', $tx->mode_paiement);
        $this->assertSame('2500.00', $tx->part_livraison_acheteur);
        $this->assertSame('0.00', $tx->part_livraison_vendeur);
        $this->assertSame('2500.00', $tx->part_livreur); // alignée sur le tarif (plus null)
        $this->assertSame('22500.00', $tx->montant); // N = prix + tarif
        $this->assertSame('20000.00', $tx->part_vendeur);
    }

    public function test_plateforme_sans_tarif_regle_historique_inchangee(): void
    {
        $this->internal->livreurTarif = null; // 404 côté auth

        $this->checkoutPlateforme([
            'livraison_fcfa' => 2000,
            'commune_destination' => 'Yopougon',
        ])->assertOk();

        $tx = Transaction::firstOrFail();
        $this->assertSame('2000.00', $tx->part_livraison_acheteur);
        $this->assertNull($tx->part_livreur); // recalculée à la libération (comportement historique)
        $this->assertSame('22000.00', $tx->montant);
    }

    public function test_plateforme_sans_commune_aucun_appel_tarif(): void
    {
        $this->internal->livreurTarif = [
            'livreur_id' => self::LIVREUR,
            'commune' => 'Yopougon',
            'montant_fcfa' => '2500.00',
        ];

        $this->checkoutPlateforme(['livraison_fcfa' => 2000])->assertOk();

        $tx = Transaction::firstOrFail();
        $this->assertSame('2000.00', $tx->part_livraison_acheteur);
        $appels = array_filter($this->internal->calls, fn ($c) => $c[0] === 'getLivreurTarif');
        $this->assertCount(0, $appels);
    }

    public function test_signature_interne_reelle_sans_query_dans_la_signature(): void
    {
        $key = 'test-signing-key';
        $path = '/auth/livreur-tarifs/'.self::LIVREUR;
        Http::fake([
            'internal/*' => Http::response([
                'livreur_id' => self::LIVREUR,
                'commune' => 'Yopougon',
                'montant_fcfa' => '2500.00',
            ], 200),
        ]);

        $client = new InternalApiClient('http://internal', $key);
        $tarif = $client->getLivreurTarif(self::LIVREUR, 'Yopougon');

        $this->assertSame('2500.00', $tarif['montant_fcfa'] ?? null);

        // Canonical auth vérifiée côté serveur : METHOD \n pathInfo (sans
        // query string) \n corps ("[]" émis par le client existant).
        $attendu = hash_hmac('sha256', "GET\n/internal{$path}\n[]", $key);
        $avecQuery = hash_hmac('sha256', "GET\n/internal{$path}?commune=Yopougon\n[]", $key);

        Http::assertSent(function (HttpClientRequest $request) use ($attendu, $avecQuery, $path): bool {
            return $request->method() === 'GET'
                && $request->url() === 'http://internal'.$path.'?commune=Yopougon'
                && $request->header('X-Djassa-Signature')[0] === $attendu
                && $request->header('X-Djassa-Signature')[0] !== $avecQuery;
        });
    }

    public function test_client_reel_404_retourne_null_et_500_leve_proprement(): void
    {
        $client = new InternalApiClient('http://internal', 'test-signing-key');

        Http::fake([
            'internal/*' => Http::sequence()
                ->push(['code' => 'tarif_introuvable'], 404)
                ->push(['message' => 'boom'], 500),
        ]);
        $this->assertNull($client->getLivreurTarif(self::LIVREUR, 'Abobo'));

        try {
            $client->getLivreurTarif(self::LIVREUR, 'Abobo');
            $this->fail('Une erreur 500 du service auth doit lever, jamais retourner un tarif inventé.');
        } catch (RuntimeException $e) {
            $this->assertSame(500, $e->getCode(), 'Message reçu : '.$e->getMessage());
        }
    }
}
