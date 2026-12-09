<?php
namespace Tests\Feature;

use App\Models\Boutique;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminBoutiqueTest extends TestCase
{
    use RefreshDatabase;

    public function test_acces_refuse_sans_role_admin(): void
    {
        $this->withGatewayIdentity('11111111-1111-4111-8111-111111111111', 'particulier')->withHeaders(['Accept' => 'application/json'])
            ->getJson('/api/v1/admin/catalog/boutiques')->assertStatus(403);
    }

    public function test_liste_boutiques_paginee(): void
    {
        Boutique::create([
            'utilisateur_id' => '22222222-2222-4222-8222-222222222222',
            'nom_boutique' => 'Test Shop', 'slug' => 'test-shop',
            'telephone' => '+2250700000000', 'categorie' => 'High-Tech', 'is_active' => true,
        ]);
        $this->withGatewayIdentity('11111111-1111-4111-8111-111111111111', 'admin')->withHeaders(['Accept' => 'application/json'])
            ->getJson('/api/v1/admin/catalog/boutiques')
            ->assertOk()->assertJsonStructure(['data', 'meta' => ['current_page', 'total']]);
    }

    public function test_finances_aggegees(): void
    {
        $this->withGatewayIdentity('11111111-1111-4111-8111-111111111111', 'admin')->withHeaders(['Accept' => 'application/json'])
            ->getJson('/api/v1/admin/catalog/boutiques/finances')
            ->assertOk()->assertJsonStructure(['data', 'totaux' => ['chiffre_affaires', 'fonds_held', 'fonds_released']]);
    }

    public function test_finances_resistent_a_une_indisponibilite_escrow(): void
    {
        Boutique::create([
            'utilisateur_id' => '22222222-2222-4222-8222-222222222223',
            'nom_boutique' => 'Shop Hors Ligne', 'slug' => 'shop-hors-ligne',
            'telephone' => '+2250700000001', 'categorie' => 'High-Tech', 'is_active' => true,
        ]);
        config()->set('services.internal.escrow_url', 'http://127.0.0.1:1');

        $response = $this->withGatewayIdentity('11111111-1111-4111-8111-111111111111', 'admin')->withHeaders(['Accept' => 'application/json'])
            ->getJson('/api/v1/admin/catalog/boutiques/finances');

        $response->assertOk()->assertJsonPath('data.0.chiffre_affaires', 0);
    }
}
