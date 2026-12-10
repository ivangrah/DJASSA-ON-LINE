<?php

namespace Tests\Feature;

use App\Models\Transaction;
use App\Services\InternalApiClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Support\FakeInternalApiClient;
use Tests\TestCase;
use Throwable;

/**
 * Correctif checkout escrow (2026-12-10) — article/offre introuvables ou
 * catalogue/troc indisponibles au moment du checkout :
 *  - 404 du client interne  → 404 métier propre (« Article introuvable. » /
 *    « Offre de troc introuvable. »), jamais le message interne
 *    « Appel interne … » ni d’exception brute remontée au client ;
 *  - toute autre erreur (5xx du client interne, connexion) → 502 propre,
 *    message catalogue/troc générique, aucune écriture de transaction.
 *
 * Patron de simulation : le fake interne déjà bindé par la suite
 * (FakeInternalApiClient via TestCase), étendu ici en classe anonyme avec
 * les mêmes propriétés `*Exception` que `livreurTarifException` /
 * `userException` — le fake partagé n’a pas de levier d’exception pour
 * getArticle()/getOffre() et ne doit pas être modifié pour ce lot.
 */
class CheckoutArticleIntrouvableTest extends TestCase
{
    use RefreshDatabase;

    private const ACHETEUR = '11111111-1111-4111-8111-111111111111';
    private const ARTICLE_INEXISTANT = '44444444-4444-4444-8444-444444444409';

    /** @var FakeInternalApiClient&object{articleException:?Throwable, offreException:?Throwable} */
    private FakeInternalApiClient $clientDefaillant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->clientDefaillant = new class extends FakeInternalApiClient
        {
            public ?Throwable $articleException = null;
            public ?Throwable $offreException = null;

            public function getArticle(string $articleId): array
            {
                $this->calls[] = ['getArticle', $articleId];
                if ($this->articleException !== null) {
                    throw $this->articleException;
                }

                return $this->article + ['id' => $articleId];
            }

            public function getOffre(string $offreId): array
            {
                $this->calls[] = ['getOffre', $offreId];
                if ($this->offreException !== null) {
                    throw $this->offreException;
                }

                return ['acheteur_id' => $offreId, 'vendeur_id' => '22222222-2222-4222-8222-222222222222', 'montant_soulte_fcfa' => 2000, 'article_cible_id' => '11111111-1111-4111-8111-111111111111'];
            }
        };

        $this->app->instance(InternalApiClient::class, $this->clientDefaillant);
        $this->internal = $this->clientDefaillant;
    }

    private function checkoutAchat(): \Illuminate\Testing\TestResponse
    {
        return $this->withGatewayIdentity(self::ACHETEUR)
            ->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson('/api/v1/escrow/checkout', [
                'type' => 'achat',
                'article_id' => self::ARTICLE_INEXISTANT,
            ]);
    }

    private function checkoutTroc(): \Illuminate\Testing\TestResponse
    {
        return $this->withGatewayIdentity(self::ACHETEUR)
            ->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson('/api/v1/escrow/checkout', [
                'type' => 'troc_mixte',
                'offre_troc_id' => (string) Str::uuid(),
            ]);
    }

    public function test_checkout_achat_article_introuvable_404_propre(): void
    {
        // Message exact levé par InternalApiClient::request() sur un 404
        // catalogue sans champ message (findOrFail HTML côté catalogue).
        $this->clientDefaillant->articleException = new RuntimeException(
            'Appel interne get /catalog/articles/'.self::ARTICLE_INEXISTANT.' échoué (404).',
            404,
        );

        $response = $this->checkoutAchat();

        $response->assertStatus(404)
            ->assertJsonPath('message', 'Article introuvable.');
        $this->assertStringNotContainsString('Appel interne', $response->getContent());
        $this->assertSame(0, Transaction::count());
    }

    public function test_checkout_achat_catalogue_erreur_500_502_propre(): void
    {
        $this->clientDefaillant->articleException = new RuntimeException(
            'Appel interne get /catalog/articles/'.self::ARTICLE_INEXISTANT.' échoué (500).',
            500,
        );

        $response = $this->checkoutAchat();

        $response->assertStatus(502)
            ->assertJsonPath('message', 'Catalogue momentanément indisponible. Réessayez dans quelques instants.');
        $this->assertStringNotContainsString('Appel interne', $response->getContent());
        $this->assertSame(0, Transaction::count());
    }

    public function test_checkout_achat_catalogue_connexion_502_propre(): void
    {
        $this->clientDefaillant->articleException = new ConnectionException('cURL error 7: Failed to connect');

        $response = $this->checkoutAchat();

        $response->assertStatus(502)
            ->assertJsonPath('message', 'Catalogue momentanément indisponible. Réessayez dans quelques instants.');
        $this->assertStringNotContainsString('Appel interne', $response->getContent());
        $this->assertSame(0, Transaction::count());
    }

    public function test_checkout_troc_offre_introuvable_404_propre(): void
    {
        $this->clientDefaillant->offreException = new RuntimeException(
            'Appel interne get /troc/offres/introuvable échoué (404).',
            404,
        );

        $response = $this->checkoutTroc();

        $response->assertStatus(404)
            ->assertJsonPath('message', 'Offre de troc introuvable.');
        $this->assertStringNotContainsString('Appel interne', $response->getContent());
        $this->assertSame(0, Transaction::count());
    }

    public function test_checkout_troc_service_erreur_500_502_propre(): void
    {
        $this->clientDefaillant->offreException = new RuntimeException(
            'Appel interne get /troc/offres/introuvable échoué (503).',
            503,
        );

        $response = $this->checkoutTroc();

        $response->assertStatus(502)
            ->assertJsonPath('message', 'Service de troc momentanément indisponible. Réessayez dans quelques instants.');
        $this->assertStringNotContainsString('Appel interne', $response->getContent());
        $this->assertSame(0, Transaction::count());
    }
}
