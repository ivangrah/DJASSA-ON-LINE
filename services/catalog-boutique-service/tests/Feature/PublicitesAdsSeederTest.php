<?php

namespace Tests\Feature;

use App\Models\Publicite;
use Database\Seeders\PublicitesAdsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Seeder des 7 visuels de pub de l'accueil : idempotent, sans écraser d'autres publicités. */
class PublicitesAdsSeederTest extends TestCase
{
    use RefreshDatabase;

    private const IMAGES = [
        '/images/ads/pub-01-panier-shopping.webp',
        '/images/ads/pub-02-ordinateur-podcast.webp',
        '/images/ads/pub-03-casque-audio.webp',
        '/images/ads/pub-04-cle-securite.webp',
        '/images/ads/pub-05-ambiance-fete.webp',
        '/images/ads/pub-06-pere-noel-actu.webp',
        '/images/ads/pub-07-noel-abidjan.webp',
    ];

    public function test_seeder_insere_les_7_pubs_avec_les_visuels_du_frontend(): void
    {
        $this->seed(PublicitesAdsSeeder::class);

        $pubs = Publicite::query()->where('type', Publicite::TYPE_PUB)->orderBy('ordre')->get();
        $this->assertCount(7, $pubs);
        $this->assertSame(self::IMAGES, $pubs->pluck('image_url')->all());
        $this->assertSame(range(1, 7), $pubs->pluck('ordre')->all());
        $this->assertTrue($pubs->every(fn (Publicite $p) => $p->actif
            && $p->cta_url === '#feed'
            && $p->cta_label === 'Voir les annonces'
            && $p->titre !== ''));
    }

    public function test_seeder_idempotent_et_ne_touche_pas_les_autres_publicites(): void
    {
        $autre = Publicite::create([
            'titre' => 'Promo boutique', 'type' => Publicite::TYPE_PROMO, 'ordre' => 42, 'actif' => true,
        ]);

        $this->seed(PublicitesAdsSeeder::class);
        $this->seed(PublicitesAdsSeeder::class);

        $this->assertSame(7, Publicite::query()->where('type', Publicite::TYPE_PUB)->count());
        $this->assertSame(1, Publicite::query()->where('type', Publicite::TYPE_PROMO)->count());
        $autre->refresh();
        $this->assertSame('Promo boutique', $autre->titre);
        $this->assertSame(42, $autre->ordre);
    }
}
