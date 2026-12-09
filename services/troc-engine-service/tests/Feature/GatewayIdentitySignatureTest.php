<?php

namespace Tests\Feature;

use App\Models\OffreTroc;
use App\Services\MaintenanceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** A2 : l'identité X-User-* n'est crue que signée Ed25519 par la gateway (auth). */
class GatewayIdentitySignatureTest extends TestCase
{
    use RefreshDatabase;

    private const ROUTE = '/api/v1/trocs';

    public function test_identite_forgee_sans_signature_refusee_en_401(): void
    {
        $this->withHeaders(['X-User-Id' => self::ACHETEUR, 'X-User-Role' => 'particulier'])
            ->getJson(self::ROUTE)
            ->assertStatus(401)
            ->assertJsonPath('message', 'Identité gateway invalide.');
    }

    public function test_identite_partielle_refusee_en_401(): void
    {
        $this->withHeader('X-User-Id', self::ACHETEUR)
            ->getJson(self::ROUTE)
            ->assertStatus(401)
            ->assertJsonPath('message', 'Identité gateway invalide.');
    }

    public function test_identite_signee_valide_conserve_le_comportement_metier(): void
    {
        $this->withGatewayIdentity(self::ACHETEUR, 'particulier')
            ->getJson(self::ROUTE)
            ->assertOk()
            ->assertJsonPath('meta.total', 0);
    }

    public function test_ts_expire_refuse_en_401(): void
    {
        $this->withGatewayIdentity(self::ACHETEUR, 'particulier', time() - 3600)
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
        $offre = OffreTroc::create([
            'article_cible_id' => self::CIBLE, 'acheteur_id' => self::ACHETEUR, 'vendeur_id' => self::VENDEUR,
            'montant_soulte_fcfa' => 0, 'statut' => OffreTroc::STATUT_ACCEPTED,
            'reference' => 'DJASSA-TROC-A2',
        ]);
        $path = '/internal/troc/offres/'.$offre->id;
        $this->withHeaders(['X-Djassa-Signature' => hash_hmac('sha256', "GET\n{$path}\n[]", 'test-internal-key')])
            ->getJson($path)->assertOk()->assertJsonPath('reference', 'DJASSA-TROC-A2');
    }

    public function test_maintenance_admin_forge_bloque_avant_maintenance_admin_signe_passe(): void
    {
        $this->app->instance(MaintenanceService::class, new class extends MaintenanceService
        {
            public function __construct() {}
            public function state(): array { return ['enabled' => true, 'message' => 'Maintenance test']; }
        });

        $this->withHeaders(['X-User-Id' => self::ACHETEUR, 'X-User-Role' => 'admin'])
            ->getJson(self::ROUTE)
            ->assertStatus(401)
            ->assertJsonPath('message', 'Identité gateway invalide.');

        $this->withGatewayIdentity(self::ACHETEUR, 'admin')
            ->getJson(self::ROUTE)
            ->assertOk();
    }
}
