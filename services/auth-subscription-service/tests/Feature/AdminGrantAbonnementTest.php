<?php

namespace Tests\Feature;

use App\Models\Abonnement;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

class AdminGrantAbonnementTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(array $overrides = []): User
    {
        static $seq = 0;
        $seq++;

        return User::create(array_merge([
            'nom' => 'Grant '.$seq,
            'email' => 'grant-'.$seq.'-'.uniqid().'@example.ci',
            'password' => Hash::make('password123'),
            'role' => User::ROLE_PARTICULIER,
            'statut' => 'actif',
            'verifie' => true,
        ], $overrides));
    }

    private function actingAdmin(): self
    {
        $admin = $this->makeUser(['role' => User::ROLE_ADMIN, 'plan_abonnement' => 'pro']);
        $token = $admin->createToken('test')->plainTextToken;
        $this->withToken($token)->withGatewayIdentity($admin->id, 'admin')->withHeaders(['Accept' => 'application/json']);

        return $this;
    }

    public function test_grant_pro_a_un_particulier(): void
    {
        $this->actingAdmin();
        $cible = $this->makeUser();

        $this->actingAdmin()->postJson('/api/v1/admin/users/'.$cible->id.'/abonnement', ['formule' => 'pro'])
            ->assertCreated()
            ->assertJsonPath('data.abonnement.formule', 'pro')
            ->assertJsonPath('data.abonnement.statut', 'active')
            ->assertJsonPath('data.user.plan_abonnement', 'pro')
            ->assertJsonPath('data.user.role', 'vendeur_pro');

        $abo = Abonnement::where('utilisateur_id', $cible->id)->where('formule', 'pro')->firstOrFail();
        $this->assertSame(Abonnement::STATUT_ACTIVE, $abo->statut);
        $this->assertSame(Abonnement::PRIX_PRO, (int) $abo->montant_fcfa);
        $this->assertStringStartsWith('DJASSA-PRO-', $abo->reference);
        $this->assertNull($abo->cancelled_at);
        $this->assertTrue($abo->fin_at->isFuture());
        $this->assertTrue($abo->fin_at->between(now()->addDays(27), now()->addDays(33)));

        $cible->refresh();
        $this->assertSame('pro', $cible->plan_abonnement);
        $this->assertSame(User::ROLE_VENDEUR_PRO, $cible->role);
        $this->assertTrue($cible->abonnement_actif_jusqu_au->isFuture());
        $this->assertTrue($cible->hasActiveProPlan());
    }

    public function test_grant_pro_duree_3_mois(): void
    {
        $this->actingAdmin();
        $cible = $this->makeUser();

        $this->actingAdmin()->postJson('/api/v1/admin/users/'.$cible->id.'/abonnement', [
            'formule' => 'pro', 'duree_mois' => 3,
        ])->assertCreated();

        $abo = Abonnement::where('utilisateur_id', $cible->id)->firstOrFail();
        $this->assertTrue($abo->fin_at->between(now()->addMonths(3)->subDays(2), now()->addMonths(3)->addDays(2)));
    }

    public function test_grant_livreur_a_un_livreur_approved(): void
    {
        $this->actingAdmin();
        $cible = $this->makeUser([
            'role' => User::ROLE_LIVREUR, 'statut_livreur' => 'approved', 'plan_abonnement' => 'gratuit',
        ]);

        $this->actingAdmin()->postJson('/api/v1/admin/users/'.$cible->id.'/abonnement', ['formule' => 'livreur'])
            ->assertCreated()
            ->assertJsonPath('data.abonnement.formule', 'livreur')
            ->assertJsonPath('data.user.role', 'livreur')
            ->assertJsonPath('data.user.plan_abonnement', 'gratuit');

        $cible->refresh();
        $this->assertSame(User::ROLE_LIVREUR, $cible->role);
        $this->assertSame('gratuit', $cible->plan_abonnement);
        $this->assertTrue($cible->hasActiveLivreurPlan());

        $abo = Abonnement::where('utilisateur_id', $cible->id)->where('formule', 'livreur')->firstOrFail();
        $this->assertSame(Abonnement::STATUT_ACTIVE, $abo->statut);
        $this->assertStringStartsWith('DJASSA-LIV-', $abo->reference);
    }

    public function test_grant_pro_a_un_livreur_ne_change_ni_role_ni_plan(): void
    {
        $this->actingAdmin();
        $cible = $this->makeUser([
            'role' => User::ROLE_LIVREUR, 'statut_livreur' => 'approved', 'plan_abonnement' => 'gratuit',
        ]);

        $this->actingAdmin()->postJson('/api/v1/admin/users/'.$cible->id.'/abonnement', ['formule' => 'pro'])
            ->assertCreated();

        $cible->refresh();
        $this->assertSame(User::ROLE_LIVREUR, $cible->role);
        $this->assertSame('gratuit', $cible->plan_abonnement);
        $this->assertNotSame('pro', $cible->plan_abonnement);
        $this->assertDatabaseHas('abonnements', [
            'utilisateur_id' => $cible->id, 'formule' => 'pro', 'statut' => 'active',
        ]);
    }

    public function test_grant_livreur_a_un_utilisateur_non_approuve_422(): void
    {
        $this->actingAdmin();
        $cible = $this->makeUser();

        $this->actingAdmin()->postJson('/api/v1/admin/users/'.$cible->id.'/abonnement', ['formule' => 'livreur'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'livreur_non_approuve');

        $this->assertDatabaseMissing('abonnements', ['utilisateur_id' => $cible->id]);
    }

    public function test_formule_invalide_422_et_duree_13_422(): void
    {
        $this->actingAdmin();
        $cible = $this->makeUser();

        $this->actingAdmin()->postJson('/api/v1/admin/users/'.$cible->id.'/abonnement', ['formule' => 'gold'])
            ->assertStatus(422);
        $this->actingAdmin()->postJson('/api/v1/admin/users/'.$cible->id.'/abonnement', [
            'formule' => 'pro', 'duree_mois' => 13,
        ])->assertStatus(422);
    }

    public function test_non_admin_403_et_sans_token_401(): void
    {
        $cible = $this->makeUser();
        $particulier = $this->makeUser();
        $token = $particulier->createToken('test')->plainTextToken;

        $this->withToken($token)->withHeaders(['Accept' => 'application/json'])
            ->postJson('/api/v1/admin/users/'.$cible->id.'/abonnement', ['formule' => 'pro'])
            ->assertStatus(403);
    }

    public function test_sans_token_401(): void
    {
        $cible = $this->makeUser();

        $this->postJson('/api/v1/admin/users/'.$cible->id.'/abonnement', ['formule' => 'pro'])
            ->assertStatus(401);
    }

    public function test_utilisateur_inconnu_404(): void
    {
        $this->actingAdmin();

        $this->actingAdmin()->postJson('/api/v1/admin/users/'.Str::uuid().'/abonnement', ['formule' => 'pro'])
            ->assertStatus(404);
    }

    public function test_audit_admin_plan_granted_present(): void
    {
        $this->actingAdmin();
        $cible = $this->makeUser();

        $this->actingAdmin()->postJson('/api/v1/admin/users/'.$cible->id.'/abonnement', [
            'formule' => 'pro', 'duree_mois' => 2,
        ])->assertCreated();

        $log = AuditLog::where('action', 'admin.plan_granted')->latest('created_at')->firstOrFail();
        $this->assertSame($cible->id, $log->meta['user_id'] ?? null);
        $this->assertSame('pro', $log->meta['formule'] ?? null);
        $this->assertSame(2, $log->meta['duree_mois'] ?? null);
        $this->assertNotEmpty($log->meta['fin_at'] ?? null);
    }
}
