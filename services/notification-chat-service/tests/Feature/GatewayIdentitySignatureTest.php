<?php

namespace Tests\Feature;

use App\Services\MaintenanceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** A2 : l'identité X-User-* n'est crue que signée Ed25519 par la gateway (auth). */
class GatewayIdentitySignatureTest extends TestCase
{
    use RefreshDatabase;

    private const ROUTE = '/api/v1/messages/conversations';

    public function test_identite_forgee_sans_signature_refusee_en_401(): void
    {
        $this->withHeaders(['X-User-Id' => self::USER, 'X-User-Role' => 'particulier'])
            ->getJson(self::ROUTE)
            ->assertStatus(401)
            ->assertJsonPath('message', 'Identité gateway invalide.');
    }

    public function test_identite_partielle_refusee_en_401(): void
    {
        $this->withHeader('X-User-Id', self::USER)
            ->getJson(self::ROUTE)
            ->assertStatus(401)
            ->assertJsonPath('message', 'Identité gateway invalide.');
    }

    public function test_identite_signee_valide_conserve_le_comportement_metier(): void
    {
        $this->withGatewayIdentity(self::USER, 'particulier')
            ->getJson(self::ROUTE)
            ->assertOk()
            ->assertJsonPath('meta.total', 0);
    }

    public function test_ts_expire_refuse_en_401(): void
    {
        $this->withGatewayIdentity(self::USER, 'particulier', time() - 3600)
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
        $path = '/internal/chat/notifications';
        $payload = ['user_id' => self::USER, 'type' => 'systeme', 'titre' => 'Test', 'canal' => 'in_app'];
        $this->withHeaders($this->signed('POST', $path, $payload))->postJson($path, $payload)
            ->assertStatus(201)->assertJsonPath('titre', 'Test');
    }

    public function test_maintenance_admin_forge_bloque_avant_maintenance_admin_signe_passe(): void
    {
        $this->app->instance(MaintenanceService::class, new class extends MaintenanceService
        {
            public function __construct() {}
            public function state(): array { return ['enabled' => true, 'message' => 'Maintenance test']; }
        });

        $this->withHeaders(['X-User-Id' => self::USER, 'X-User-Role' => 'admin'])
            ->getJson(self::ROUTE)
            ->assertStatus(401)
            ->assertJsonPath('message', 'Identité gateway invalide.');

        $this->withGatewayIdentity(self::USER, 'admin')
            ->getJson(self::ROUTE)
            ->assertOk();
    }
}
