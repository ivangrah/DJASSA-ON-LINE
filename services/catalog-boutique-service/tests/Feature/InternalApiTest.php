<?php
namespace Tests\Feature;
use App\Models\Article;
use App\Models\Boutique;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
class InternalApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_appel_sans_signature_est_refuse(): void
    {
        $this->getJson('/internal/catalog/articles/'.(string) \Illuminate\Support\Str::uuid())->assertStatus(401);
    }

    public function test_lecture_article_signe(): void
    {
        $article = $this->article();
        $path = '/internal/catalog/articles/'.$article->id;
        // getJson transmet le corps « [] » : signature sur ce corps réel.
        $this->withHeaders(['X-Djassa-Signature' => hash_hmac('sha256', "GET\n{$path}\n[]", 'test-internal-key')])
            ->getJson($path)->assertStatus(200)->assertJsonPath('id', $article->id);
    }

    public function test_maj_statut_invalide_cache(): void
    {
        $article = $this->article();
        $path = '/internal/catalog/articles/'.$article->id.'/statut';
        $this->withHeaders($this->signed('POST', $path, ['statut' => Article::STATUT_RESERVED]))
            ->postJson($path, ['statut' => Article::STATUT_RESERVED])->assertStatus(200);
        $this->assertSame(Article::STATUT_RESERVED, $article->fresh()->statut);
    }

    public function test_signature_sur_corps_vide_ou_variante_rejetee_sur_payload_reel(): void
    {
        $article = $this->article();
        $path = '/internal/catalog/articles/'.$article->id.'/statut';
        foreach (['', '[]', '{}'] as $forgedBody) {
            $signature = hash_hmac('sha256', "POST\n{$path}\n{$forgedBody}", 'test-internal-key');
            $this->withHeaders(['X-Djassa-Signature' => $signature])
                ->postJson($path, ['statut' => Article::STATUT_RESERVED])
                ->assertStatus(401);
            $this->assertSame(Article::STATUT_PUBLISHED, $article->fresh()->statut);
        }
    }

    public function test_decrement_stock_idempotent_sur_rejeu_meme_cle(): void
    {
        $article = $this->article(['stock' => 3]);
        $path = '/internal/catalog/articles/'.$article->id.'/stock/decrement';
        $payload = ['source' => 'test-interne'];
        $headers = array_merge($this->signed('POST', $path, $payload), ['Idempotency-Key' => 'decrement-cle-1']);
        $this->withHeaders($headers)->postJson($path, $payload)
            ->assertStatus(200)->assertJsonPath('ok', true)->assertJsonPath('stock', 2);
        $this->withHeaders($headers)->postJson($path, $payload)
            ->assertStatus(200)->assertJsonPath('ok', true)->assertJsonPath('idempotent', true);
        $this->assertSame(2, (int) $article->fresh()->stock);
    }

    public function test_decrement_stock_sans_cle_idempotence_refuse(): void
    {
        $article = $this->article(['stock' => 3]);
        $path = '/internal/catalog/articles/'.$article->id.'/stock/decrement';
        $payload = ['source' => 'test-interne'];
        $this->withHeaders($this->signed('POST', $path, $payload))
            ->postJson($path, $payload)->assertStatus(422);
        $this->assertSame(3, (int) $article->fresh()->stock);
    }

    public function test_decrement_stock_produit_absent_erreur_explicite(): void
    {
        $path = '/internal/catalog/articles/'.(string) \Illuminate\Support\Str::uuid().'/stock/decrement';
        $payload = ['source' => 'test-interne'];
        $headers = array_merge($this->signed('POST', $path, $payload), ['Idempotency-Key' => 'decrement-absent-1']);
        $this->withHeaders($headers)->postJson($path, $payload)
            ->assertStatus(404)->assertJsonMissing(['ok' => true]);
    }

    public function test_decrement_stock_epuise_conflit_explicite(): void
    {
        $article = $this->article(['stock' => 0]);
        $path = '/internal/catalog/articles/'.$article->id.'/stock/decrement';
        $payload = ['source' => 'test-interne'];
        $headers = array_merge($this->signed('POST', $path, $payload), ['Idempotency-Key' => 'decrement-epuise-1']);
        $this->withHeaders($headers)->postJson($path, $payload)
            ->assertStatus(409)->assertJsonMissing(['ok' => true]);
        $this->assertSame(0, (int) $article->fresh()->stock);
    }

    public function test_boutique_par_utilisateur(): void
    {
        Boutique::create([
            'utilisateur_id' => '77777777-7777-4777-8777-777777777777',
            'nom_boutique' => 'Interne', 'slug' => 'interne', 'telephone' => '+2250700000000', 'categorie' => 'Mode',
        ]);
        $path = '/internal/catalog/boutiques/by-user/77777777-7777-4777-8777-777777777777';
        $this->withHeaders(['X-Djassa-Signature' => hash_hmac('sha256', "GET\n{$path}\n[]", 'test-internal-key')])
            ->getJson($path)->assertStatus(200)->assertJsonPath('boutique.slug', 'interne');
    }
}
