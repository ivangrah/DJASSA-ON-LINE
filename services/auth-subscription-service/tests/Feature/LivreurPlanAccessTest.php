<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Étape 6 — exemption du plan livreur, garde d'accès aux opérations livreur,
 * protection des headers X-User-* et non-régression des routes /mine et escrow.
 */
class LivreurPlanAccessTest extends TestCase
{
    use RefreshDatabase;

    private function user(array $override = []): User
    {
        return User::create(array_merge([
            'nom' => 'Livreur Plan', 'email' => 'livreur-plan-'.uniqid().'@example.ci',
            'password' => Hash::make('password123'), 'role' => User::ROLE_PARTICULIER,
            'statut' => 'actif',
        ], $override));
    }

    private function registerLivreurRoute(): void
    {
        $this->app['router']->get('/__test/livreur', fn () => response()->json(['ok' => true]))
            ->middleware(['auth:sanctum', 'livreur']);
    }

    public function test_livreur_approuve_a_acces_les_operations_livreur(): void
    {
        $this->registerLivreurRoute();

        $approved = $this->user([
            'role' => User::ROLE_LIVREUR, 'statut_livreur' => 'approved', 'email' => 'approved-liv-6@example.ci',
        ]);
        $this->withToken($approved->createToken('test')->plainTextToken)
            ->getJson('/__test/livreur')->assertStatus(200)->assertJsonPath('ok', true);
    }

    public function test_acces_livreur_refuse_particulier_vendeur_suspendu_et_compte_suspendu(): void
    {
        $this->registerLivreurRoute();

        // Candidat particulier (pending) -> refus.
        $pending = $this->user(['email' => 'pending-liv-6@example.ci']);
        $this->withToken($pending->createToken('test')->plainTextToken)->getJson('/__test/livreur')
            ->assertStatus(403);

        // Vendeur pro (aucune candidature) -> refus.
        $vendeur = $this->user(['role' => User::ROLE_VENDEUR_PRO, 'email' => 'vendeur-liv-6@example.ci']);
        $this->withToken($vendeur->createToken('test')->plainTextToken)->getJson('/__test/livreur')
            ->assertStatus(403);

        // Livreur suspendu -> refus.
        $suspendu = $this->user([
            'role' => User::ROLE_LIVREUR, 'statut_livreur' => 'suspended', 'email' => 'suspendu-liv-6@example.ci',
        ]);
        $this->withToken($suspendu->createToken('test')->plainTextToken)->getJson('/__test/livreur')
            ->assertStatus(403);

        // Compte global suspendu -> refus.
        $compteSuspendu = $this->user([
            'role' => User::ROLE_LIVREUR, 'statut_livreur' => 'approved', 'statut' => 'suspendu',
            'email' => 'compte-suspendu-liv-6@example.ci',
        ]);
        $this->withToken($compteSuspendu->createToken('test')->plainTextToken)->getJson('/__test/livreur')
            ->assertStatus(403);
    }

    public function test_forged_x_user_headers_are_ignored_when_token_is_valid(): void
    {
        $this->registerLivreurRoute();

        $approved = $this->user([
            'role' => User::ROLE_LIVREUR, 'statut_livreur' => 'approved', 'email' => 'approved-fake-liv-6@example.ci',
        ]);
        $approvedToken = $approved->createToken('test')->plainTextToken;

        // Le jeton du compte candidat prime : les headers X-User-* falsifiés sont ignorés.
        $candidat = $this->user(['email' => 'candidat-fake-liv-6@example.ci']);
        $this->withToken($candidat->createToken('test')->plainTextToken)
            ->withHeaders(['X-User-Id' => $approved->id, 'X-User-Role' => User::ROLE_LIVREUR])
            ->getJson('/__test/livreur')->assertStatus(403);
        $this->app['auth']->forgetGuards();
        $this->withToken($approvedToken)->getJson('/__test/livreur')
            ->assertStatus(200)->assertJsonPath('ok', true);
    }

    public function test_ressource_admin_candidatures_refuse_livreur_approuve(): void
    {
        $approved = $this->user([
            'role' => User::ROLE_LIVREUR, 'statut_livreur' => 'approved', 'email' => 'approved-admin-liv-6@example.ci',
        ]);
        $this->withToken($approved->createToken('test')->plainTextToken)
            ->getJson('/api/v1/admin/livreur/candidatures')->assertStatus(403);
    }

    public function test_livreur_approuve_sans_plan_livreur_needs_plan_vrai(): void
    {
        // Lot 2 : exemption révoquée — approuvé sans plan livreur actif = needs_plan.
        $livreur = $this->user(['role' => User::ROLE_LIVREUR, 'statut_livreur' => 'approved', 'plan_abonnement' => null]);

        $this->withToken($livreur->createToken('test')->plainTextToken)
            ->getJson('/api/v1/auth/me')
            ->assertStatus(200)
            ->assertJsonPath('user.is_livreur', true)
            ->assertJsonPath('user.statut_livreur', 'approved')
            ->assertJsonPath('user.needs_plan', true);

        $this->withToken($livreur->createToken('test')->plainTextToken)
            ->getJson('/api/v1/abonnements/me')
            ->assertStatus(200)
            ->assertJsonPath('needs_plan', true)
            ->assertJsonPath('has_active_livreur_plan', false);
    }

    public function test_select_plan_livreur_n_est_pas_traite_et_ne_reinitialise_pas_le_role(): void
    {
        $livreur = $this->user(['role' => User::ROLE_LIVREUR, 'statut_livreur' => 'approved', 'plan_abonnement' => null]);
        $token = $livreur->createToken('test')->plainTextToken;

        $this->withToken($token)->postJson('/api/v1/auth/select-plan', ['plan' => 'pro'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'abonnement_livreur_requis');

        $livreur->refresh();
        $this->assertSame(User::ROLE_LIVREUR, $livreur->role);
        $this->assertSame(null, $livreur->plan_abonnement);
    }

    public function test_cancel_livreur_ne_reinitialise_pas_le_role(): void
    {
        $livreur = $this->user(['role' => User::ROLE_LIVREUR, 'statut_livreur' => 'approved', 'plan_abonnement' => 'pro']);
        $token = $livreur->createToken('test')->plainTextToken;

        $this->withToken($token)->postJson('/api/v1/abonnements/cancel')->assertStatus(200);

        $livreur->refresh();
        $this->assertSame(User::ROLE_LIVREUR, $livreur->role);
        $this->assertSame('gratuit', $livreur->plan_abonnement);
    }
}
