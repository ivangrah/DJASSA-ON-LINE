<?php

namespace Tests\Feature;

use App\Models\WebhookLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Journal des webhooks exposé en admin (page Sécurité du dashboard) :
 * projection minimale du journal d'idempotence, paginée, réservée au rôle
 * admin injecté par le gateway — aucun payload brut ni secret.
 */
class AdminWebhooksTest extends TestCase
{
    use RefreshDatabase;

    private function log(array $overrides = []): WebhookLog
    {
        return WebhookLog::create($overrides + [
            'fournisseur' => 'geniuspay',
            'reference' => 'DJASSA-ACHAT-'.Str::upper(Str::random(8)),
            'event_id' => 'evt-'.Str::uuid(),
            'payload_hash' => hash('sha256', Str::random(32)),
        ]);
    }

    public function test_admin_liste_paginee_sans_payload(): void
    {
        $this->log();
        $this->log();

        $response = $this->withHeaders([
            'X-User-Id' => (string) Str::uuid(),
            'X-User-Role' => 'admin',
        ])->getJson('/api/v1/escrow/admin/webhooks')
            ->assertOk()
            ->assertJsonStructure(['data', 'meta' => ['current_page', 'last_page', 'total']])
            ->assertJsonPath('meta.total', 2);

        $this->assertArrayHasKey('fournisseur', $response->json('data.0'));
        $this->assertArrayHasKey('event_id', $response->json('data.0'));
        $this->assertArrayHasKey('payload_hash', $response->json('data.0'));
        $this->assertArrayNotHasKey('payload', $response->json('data.0'));
    }

    public function test_non_admin_refuse_en_403(): void
    {
        $this->withHeaders([
            'X-User-Id' => (string) Str::uuid(),
            'X-User-Role' => 'particulier',
        ])->getJson('/api/v1/escrow/admin/webhooks')
            ->assertStatus(403);
    }

    public function test_sans_role_refuse_en_403(): void
    {
        // Convention escrow : le JWT est validé en amont par le gateway, le
        // service vérifie le rôle injecté — absent ⇒ refus (403), pas de 401 local.
        $this->getJson('/api/v1/escrow/admin/webhooks')
            ->assertStatus(403);
    }
}
