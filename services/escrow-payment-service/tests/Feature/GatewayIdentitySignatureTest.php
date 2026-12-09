<?php

namespace Tests\Feature;

use App\Services\MaintenanceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** A2 : l'identité X-User-* n'est crue que signée Ed25519 par la gateway (auth). */
class GatewayIdentitySignatureTest extends TestCase
{
    use RefreshDatabase;

    private const ID = '11111111-1111-4111-8111-111111111111';
    private const ROUTE = '/api/v1/escrow/transactions';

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
            ->assertOk()
            ->assertJsonPath('meta.total', 0);
    }

    public function test_ts_expire_refuse_en_401(): void
    {
        $this->withGatewayIdentity(self::ID, 'particulier', time() - 3600)
            ->getJson(self::ROUTE)
            ->assertStatus(401)
            ->assertJsonPath('message', 'Identité gateway invalide.');
    }

    public function test_up_sans_identite_reste_accessible(): void
    {
        $this->get('/up')->assertOk();
    }

    public function test_route_internal_inchangee_hors_identite_gateway(): void
    {
        // Vérifié par la signature interne HMAC du contrôleur, jamais par VerifyGatewayIdentity.
        $response = $this->getJson('/internal/escrow/stats');
        $response->assertStatus(401);
        $this->assertNotSame('Identité gateway invalide.', $response->json('message'));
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
