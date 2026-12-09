<?php
namespace Tests\Feature;

use App\Models\Publicite;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PubliciteTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): static
    {
        return $this->withGatewayIdentity('11111111-1111-4111-8111-111111111111', 'admin')->withHeaders(['Accept' => 'application/json']);
    }

    private function publicite(array $attrs = []): Publicite
    {
        return Publicite::create(array_replace([
            'titre' => 'Promo Djassa', 'type' => Publicite::TYPE_PROMO,
            'actif' => true, 'ordre' => 0,
        ], $attrs));
    }

    public function test_acces_admin_refuse_sans_role_admin(): void
    {
        $this->withGatewayIdentity('11111111-1111-4111-8111-111111111111', 'particulier')->withHeaders(['Accept' => 'application/json'])
            ->getJson('/api/v1/admin/publicites')->assertStatus(403);
        $this->withGatewayIdentity('11111111-1111-4111-8111-111111111111', 'vendeur_pro')->withHeaders(['Accept' => 'application/json'])
            ->postJson('/api/v1/admin/publicites', ['titre' => 'Intrus', 'type' => 'pub'])
            ->assertStatus(403);
        $this->getJson('/api/v1/admin/publicites')->assertStatus(403);
    }

    public function test_creation_admin(): void
    {
        $this->admin()->postJson('/api/v1/admin/publicites', [
            'titre' => 'Nouvelle pub', 'sous_titre' => 'Sous-titre', 'type' => 'pub',
            'image_url' => '/uploads/pub.webp', 'cta_label' => 'Voir', 'cta_url' => '/boutiques',
            'ordre' => 2, 'date_debut' => '2026-12-01T08:00:00Z',
        ])->assertStatus(201)
            ->assertJsonPath('data.titre', 'Nouvelle pub')
            ->assertJsonPath('data.type', 'pub')
            ->assertJsonPath('data.actif', true)
            ->assertJsonPath('data.ordre', 2);

        $this->assertDatabaseHas('publicites', ['titre' => 'Nouvelle pub', 'type' => 'pub', 'actif' => true]);
    }

    public function test_validation_stricte_a_la_creation(): void
    {
        $this->admin()->postJson('/api/v1/admin/publicites', [])
            ->assertStatus(422)->assertJsonValidationErrors(['titre', 'type']);

        $this->admin()->postJson('/api/v1/admin/publicites', ['titre' => 'Pub', 'type' => 'video'])
            ->assertStatus(422)->assertJsonValidationErrors(['type']);

        $this->admin()->postJson('/api/v1/admin/publicites', ['titre' => 'Pub', 'type' => 'pub', 'ordre' => -1])
            ->assertStatus(422)->assertJsonValidationErrors(['ordre']);

        $this->admin()->postJson('/api/v1/admin/publicites', [
            'titre' => 'Dates inversées', 'type' => 'promo',
            'date_debut' => '2026-12-10T00:00:00Z', 'date_fin' => '2026-12-01T00:00:00Z',
        ])->assertStatus(422)->assertJsonValidationErrors(['date_fin']);
    }

    public function test_lecture_modification_et_suppression_admin(): void
    {
        $publicite = $this->publicite();

        $this->admin()->getJson("/api/v1/admin/publicites/{$publicite->id}")
            ->assertOk()->assertJsonPath('data.id', $publicite->id);
        $this->admin()->getJson('/api/v1/admin/publicites/00000000-0000-4000-8000-000000000000')
            ->assertNotFound();

        $this->admin()->putJson("/api/v1/admin/publicites/{$publicite->id}", ['titre' => 'Promo modifiée', 'ordre' => 5])
            ->assertOk()->assertJsonPath('data.titre', 'Promo modifiée')->assertJsonPath('data.ordre', 5);

        // La cohérence des dates est vérifiée aussi en modification, contre la valeur existante.
        $publicite->update(['date_debut' => now()->addDays(5)]);
        $this->admin()->putJson("/api/v1/admin/publicites/{$publicite->id}", ['date_fin' => now()->addDay()->toISOString()])
            ->assertStatus(422)->assertJsonValidationErrors(['date_fin']);

        $this->admin()->deleteJson("/api/v1/admin/publicites/{$publicite->id}")
            ->assertOk()->assertJsonPath('deleted', true);
        $this->assertDatabaseMissing('publicites', ['id' => $publicite->id]);
    }

    public function test_toggle_active_desactive_et_retire_du_public(): void
    {
        $publicite = $this->publicite(['actif' => true]);
        $this->getJson('/api/v1/publicites')->assertOk()->assertJsonCount(1, 'data');

        $this->admin()->postJson("/api/v1/admin/publicites/{$publicite->id}/toggle")
            ->assertOk()->assertJsonPath('data.actif', false);
        $this->getJson('/api/v1/publicites')->assertOk()->assertJsonCount(0, 'data');

        $this->admin()->postJson("/api/v1/admin/publicites/{$publicite->id}/toggle")
            ->assertOk()->assertJsonPath('data.actif', true);
        $this->getJson('/api/v1/publicites')->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_index_admin_filtre_par_type(): void
    {
        $this->publicite(['titre' => 'Pub admin', 'type' => Publicite::TYPE_PUB]);
        $this->publicite(['titre' => 'Promo admin', 'type' => Publicite::TYPE_PROMO]);

        $this->admin()->getJson('/api/v1/admin/publicites?type=promo')
            ->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.titre', 'Promo admin')
            ->assertJsonStructure(['data', 'meta' => ['current_page', 'last_page', 'total']]);

        $this->admin()->getJson('/api/v1/admin/publicites?type=video')
            ->assertStatus(422)->assertJsonValidationErrors(['type']);
    }

    public function test_liste_publique_uniquement_actives_et_dates_valides(): void
    {
        $this->publicite(['titre' => 'Active', 'ordre' => 1]);
        $this->publicite(['titre' => 'Inactive', 'actif' => false, 'ordre' => 2]);
        $this->publicite(['titre' => 'Pas encore', 'date_debut' => now()->addDay(), 'ordre' => 3]);
        $this->publicite(['titre' => 'Expirée', 'date_fin' => now()->subDay(), 'ordre' => 4]);
        $this->publicite([
            'titre' => 'En cours', 'date_debut' => now()->subDay(), 'date_fin' => now()->addDay(), 'ordre' => 5,
        ]);

        $r = $this->getJson('/api/v1/publicites')->assertOk();
        $this->assertSame(['Active', 'En cours'], collect($r->json('data'))->pluck('titre')->all());
        $r->assertJsonStructure(['data' => [[
            'id', 'titre', 'sous_titre', 'image_url', 'cta_label', 'cta_url', 'type', 'ordre',
        ]]]);
        // Projection minimale : aucun champ administratif ne sort côté public.
        $this->assertArrayNotHasKey('actif', $r->json('data.0'));
        $this->assertArrayNotHasKey('date_debut', $r->json('data.0'));
    }

    public function test_liste_publique_filtree_par_type_et_type_inconnu_refuse(): void
    {
        $this->publicite(['titre' => 'Une pub', 'type' => Publicite::TYPE_PUB]);
        $this->publicite(['titre' => 'Une promo', 'type' => Publicite::TYPE_PROMO]);

        $this->getJson('/api/v1/publicites?type=promo')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.titre', 'Une promo');
        $this->getJson('/api/v1/publicites?type=video')
            ->assertStatus(422)->assertJsonValidationErrors(['type']);
    }

    public function test_liste_publique_ordonnee_par_ordre_puis_created_at_desc(): void
    {
        $ancienne = $this->publicite(['titre' => 'Ancienne', 'ordre' => 1]);
        $ancienne->forceFill(['created_at' => now()->subHour()])->save();
        $this->publicite(['titre' => 'Récente', 'ordre' => 1]);
        $this->publicite(['titre' => 'Prioritaire', 'ordre' => 0]);

        $titres = collect($this->getJson('/api/v1/publicites')->assertOk()->json('data'))->pluck('titre')->all();
        $this->assertSame(['Prioritaire', 'Récente', 'Ancienne'], $titres);
    }
}
