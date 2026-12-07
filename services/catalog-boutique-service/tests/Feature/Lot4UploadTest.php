<?php
namespace Tests\Feature;
use App\Models\Article;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

/** Lot 4bis P1-3 — uploads produits : allowlist stricte, échec explicite 422. */
class Lot4UploadTest extends TestCase
{
    use RefreshDatabase;
    private const PRO = '66666666-6666-4666-8666-666666666666';

    private function fichierTemporaire(string $contenu, string $nom, string $mime): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'lot4').'_'.$nom;
        file_put_contents($path, $contenu);
        $this->tracked[] = $path;

        return new UploadedFile($path, $nom, $mime, null, true);
    }

    private array $tracked = [];

    protected function tearDown(): void
    {
        foreach ($this->tracked as $path) {
            @unlink($path);
        }
        parent::tearDown();
    }

    private function posterProduit(UploadedFile $image)
    {
        return $this->withHeaders(['X-User-Id' => self::PRO, 'X-User-Role' => 'vendeur_pro', 'Accept' => 'application/json'])
            ->post('/api/v1/products', [
                'titre' => 'Produit Lot4', 'prix' => 5000, 'categorie' => 'Mode',
                'images' => [$image],
            ]);
    }

    public function test_svg_refuse_422(): void
    {
        $svg = $this->fichierTemporaire('<?xml version="1.0"?><svg xmlns="http://www.w3.org/2000/svg"><rect width="1" height="1"/></svg>', 'x.svg', 'image/svg+xml');
        $this->posterProduit($svg)->assertStatus(422)->assertJsonValidationErrors('images.0');
        $this->assertSame(0, Article::count());
    }

    public function test_gif_refuse_422(): void
    {
        $gif = $this->fichierTemporaire('GIF89a'.str_repeat("\0", 100), 'x.gif', 'image/gif');
        $this->posterProduit($gif)->assertStatus(422)->assertJsonValidationErrors('images.0');
        $this->assertSame(0, Article::count());
    }

    /** PNG 1x1 réel (détectable par finfo) + remplissage optionnel. */
    private function pngValide(int $remplissage = 0): string
    {
        return base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==')
            .str_repeat('B', $remplissage);
    }

    public function test_image_superieure_a_2mo_refusee_422(): void
    {
        $png = $this->fichierTemporaire($this->pngValide(2100000), 'gros.png', 'image/png');
        $this->posterProduit($png)->assertStatus(422)->assertJsonValidationErrors('images.0');
        $this->assertSame(0, Article::count());
    }

    public function test_png_valide_accepte_et_stocke(): void
    {
        $png = $this->fichierTemporaire($this->pngValide(5000), 'ok.png', 'image/png');
        $this->posterProduit($png)->assertStatus(201);
        $article = Article::firstOrFail();
        $this->assertNotEmpty($article->images);
        $this->assertFileExists(public_path($article->images[0]));
        @unlink(public_path($article->images[0]));
    }
}
