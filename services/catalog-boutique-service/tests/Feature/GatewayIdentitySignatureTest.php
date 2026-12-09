<?php

namespace Tests\Feature;

use App\Models\Boutique;
use App\Services\MaintenanceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** A2 : l'identité X-User-* n'est crue que signée Ed25519 par la gateway (auth). */
class GatewayIdentitySignatureTest extends TestCase
{
    use RefreshDatabase;

    private const ID = '11111111-1111-4111-8111-111111111111';
    private const ROUTE = '/api/v1/products';

    public function test_identite_forgee_sans_signature_refusee_en_401(): void
    {
        $this->withHeaders(['X-User-Id' => self::ID, 'X-User-Role' => 'particulier'])
            ->getJson(self::ROUTE)
            ->assertStatus(401)
            ->assertJsonPath('message', 'Identité gateway invalide.');
    }

    public function test_identite_partielle_refusee_en_401(): void
    {
        $this->withHeader('X-User-Id', self::ID)
            ->getJson(self::ROUTE)
            ->assertStatus(401)
            ->assertJsonPath('message', 'Identité gateway invalide.');
    }

    public function test_identite_signee_valide_conserve_le_comportement_metier(): void
    {
        $this->withGatewayIdentity(self::ID, 'particulier')
            ->getJson(self::ROUTE)
            ->assertOk();
    }

    public function test_ts_expire_refuse_en_401(): void
    {
        $this->withGatewayIdentity(self::ID, 'particulier', time() - 3600)
            ->getJson(self::ROUTE)
            ->assertStatus(401)
            ->assertJsonPath('message', 'Identité gateway invalide.');
    }

    public function test_route_publique_et_up_sans_identite_restent_accessibles(): void
    {
        $this->getJson(self::ROUTE)->assertOk();
        $this->get('/up')->assertOk();
    }

    public function test_route_internal_inchangee_hors_identite_gateway(): void
    {
        Boutique::create([
            'utilisateur_id' => '77777777-7777-4777-8777-777777777777',
            'nom_boutique' => 'Interne', 'slug' => 'interne', 'telephone' => '+2250700000000', 'categorie' => 'Mode',
        ]);
        $path = '/internal/catalog/boutiques/by-user/77777777-7777-4777-8777-777777777777';
        $this->withHeaders(['X-Djassa-Signature' => hash_hmac('sha256', "GET\n{$path}\n[]", 'test-internal-key')])
            ->getJson($path)->assertOk()->assertJsonPath('boutique.slug', 'interne');
    }

    public function test_maintenance_admin_forge_bloque_avant_maintenance_admin_signe_passe(): void
    {
        $this->app->instance(MaintenanceService::class, new class extends MaintenanceService
        {
            public function __construct() {}
            public function state(): array { return ['enabled' => true, 'message' => 'Maintenance test']; }
        });

        $this->withHeaders(['X-User-Id' => self::ID, 'X-User-Role' => 'admin'])
            ->getJson(self::ROUTE)
            ->assertStatus(401)
            ->assertJsonPath('message', 'Identité gateway invalide.');

        $this->withGatewayIdentity(self::ID, 'admin')
            ->getJson(self::ROUTE)
            ->assertOk();
    }
}
