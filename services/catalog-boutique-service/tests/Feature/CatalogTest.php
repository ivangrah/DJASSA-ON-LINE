<?php
namespace Tests\Feature;
use App\Models\Article;
use App\Models\Boutique;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
class CatalogTest extends TestCase
{
    use RefreshDatabase;

    public function test_feed_est_pagine_et_ne_selectionne_que_les_colonnes_utiles(): void
    {
        $this->article(['titre' => 'Vélo', 'description' => 'Description secrète']);
        $r = $this->getJson('/api/v1/products?q=Vélo')->assertStatus(200);
        $r->assertJsonStructure(['data', 'meta' => ['current_page','last_page','per_page','total']]);
        $this->assertSame('Vélo', $r->json('data.0.titre'));
        $r->assertJsonMissing(['description' => 'Description secrète']); // filtre foliage
    }

    public function test_cache_redis_sert_le_feed_sans_recalcul(): void
    {
        $this->article();
        $this->getJson('/api/v1/products')->assertStatus(200);
        $first = $this->cache->calls;
        $this->getJson('/api/v1/products')->assertStatus(200);
        $this->assertSame($first, $this->cache->calls);
    }

    public function test_invalidation_du_cache_a_la_creation(): void
    {
        $this->getJson('/api/v1/products')->assertStatus(200);
        $this->withGatewayIdentity('33333333-3333-4333-8333-333333333333', 'particulier')
            ->postJson('/api/v1/products', ['titre'=>'Nouveau','prix'=>500,'categorie'=>'Mode'])
            ->assertStatus(201);
        $this->assertSame([], $this->cache->store);
    }

    public function test_boutique_publique_par_slug(): void
    {
        Boutique::create([
            'utilisateur_id' => '44444444-4444-4444-8444-444444444444',
            'nom_boutique' => 'Boutique Cache', 'slug' => 'boutique-cache', 'telephone' => '+2250700000000', 'categorie' => 'Mode',
        ]);
        $this->getJson('/api/v1/boutiques/boutique-cache')->assertStatus(200)
            ->assertJsonPath('boutique.slug', 'boutique-cache')
            ->assertJsonStructure(['articles' => ['data', 'meta']])
            ->assertJsonPath('articles.meta.total', 0);
    }

    /** Le contrat `sort` est consommé par l'accueil : chaque mode doit réordonner. */
    public function test_le_tri_par_prix_est_applique_au_feed(): void
    {
        $this->article(['titre' => 'Cher', 'prix' => 90000]);
        $this->article(['titre' => 'Moyen', 'prix' => 30000]);
        $this->article(['titre' => 'Pas cher', 'prix' => 5000]);

        $r = $this->getJson('/api/v1/products?sort=price_asc')->assertStatus(200);
        $this->assertSame(
            ['Pas cher', 'Moyen', 'Cher'],
            array_column($r->json('data'), 'titre'),
        );

        $r = $this->getJson('/api/v1/products?sort=price_desc')->assertStatus(200);
        $this->assertSame(
            ['Cher', 'Moyen', 'Pas cher'],
            array_column($r->json('data'), 'titre'),
        );
    }

    /** Le tri par popularité se base sur les vues (décroissant). */
    public function test_le_tri_par_popularite_ordonne_par_vues_decroissantes(): void
    {
        $this->article(['titre' => 'Peu vu', 'vues' => 3]);
        $this->article(['titre' => 'Très vu', 'vues' => 900]);
        $this->article(['titre' => 'Moyen vu', 'vues' => 40]);

        $r = $this->getJson('/api/v1/products?sort=popular')->assertStatus(200);
        $this->assertSame(
            ['Très vu', 'Moyen vu', 'Peu vu'],
            array_column($r->json('data'), 'titre'),
        );
    }

    /** `per_page` doit être respecté et borné (règle 14). */
    public function test_la_pagination_per_page_est_respectee_et_bornee(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->article(['titre' => 'Article '.$i, 'prix' => 1000 + $i]);
        }

        $r = $this->getJson('/api/v1/products?per_page=2')->assertStatus(200);
        $this->assertCount(2, $r->json('data'));
        $this->assertSame(2, $r->json('meta.per_page'));
        $this->assertSame(5, $r->json('meta.total'));

        // Au-delà du plafond : 422 plutôt qu'une page géante.
        $this->getJson('/api/v1/products?per_page=500')->assertStatus(422);
    }

    /** Un `sort` inconnu est rejeté (422) : pas de tri silencieusement ignoré. */
    public function test_un_tri_inconnu_est_rejete(): void
    {
        $this->article();
        $this->getJson('/api/v1/products?sort=pirate')->assertStatus(422);
    }

    /** La route /products/flash ne doit renvoyer QUE des ventes flash. */
    public function test_la_route_flash_ne_renvoie_que_des_ventes_flash(): void
    {
        $this->article(['titre' => 'Normal', 'vente_flash' => false]);
        $this->article(['titre' => 'Promo', 'vente_flash' => true, 'prix_flash' => 5000]);

        $r = $this->getJson('/api/v1/products/flash')->assertStatus(200);
        $this->assertSame(['Promo'], array_column($r->json('data'), 'titre'));
        $this->assertTrue($r->json('data.0.vente_flash'));
    }

    /** Le nom de la boutique doit remonter dans le feed (badge Pro + vendeur). */
    public function test_le_feed_expose_le_nom_de_la_boutique_vendeuse(): void
    {
        $boutique = Boutique::create([
            'utilisateur_id' => '44444444-4444-4444-8444-444444444444',
            'nom_boutique' => 'Boutique Feed', 'slug' => 'boutique-feed',
            'telephone' => '+2250700000000', 'categorie' => 'Mode', 'verifie' => true,
        ]);
        $this->article(['titre' => 'Article Pro', 'boutique_id' => $boutique->id]);

        $r = $this->getJson('/api/v1/products')->assertStatus(200);
        $this->assertSame('Boutique Feed', $r->json('data.0.boutique.nom_boutique'));
        $this->assertTrue($r->json('data.0.boutique.verifie'));
    }

    /** Un article sans boutique expose `boutique: null` (contrat stable, pas de champ absent). */
    public function test_le_feed_expose_boutique_null_sans_boutique(): void
    {
        $this->article(['titre' => 'Article Particulier']);
        $r = $this->getJson('/api/v1/products')->assertStatus(200);
        $this->assertNull($r->json('data.0.boutique'));
    }
}
