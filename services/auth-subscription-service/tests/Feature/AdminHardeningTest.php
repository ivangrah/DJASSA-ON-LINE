<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\User;
use App\Services\GoogleTokenVerifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Durcissement auth admin (lot P0, sans schéma ni contrat nouveau) :
 * - le rôle admin ne se prouve jamais par un en-tête client ;
 * - un compte suspendu ne se connecte plus et perd ses jetons ;
 * - les erreurs de connexion restent génériques (anti-énumération).
 */
class AdminHardeningTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(array $overrides = []): User
    {
        static $seq = 0;
        $seq++;

        return User::create(array_merge([
            'nom' => 'Hardening '.$seq,
            'email' => 'hardening-'.$seq.'-'.uniqid().'@example.ci',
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
        $this->withToken($token)->withHeaders([
            'X-User-Role' => 'admin', 'X-User-Id' => $admin->id, 'Accept' => 'application/json',
        ]);

        return $this;
    }

    public function test_un_particulier_ne_peut_pas_forger_le_role_admin_par_en_tete(): void
    {
        $admin = $this->makeUser(['role' => User::ROLE_ADMIN]);
        $particulier = $this->makeUser();
        $token = $particulier->createToken('test')->plainTextToken;

        $this->withToken($token)->withHeaders([
            'X-User-Role' => 'admin',
            'X-User-Id' => $admin->id,
            'Accept' => 'application/json',
        ])->getJson('/api/v1/admin/users')->assertStatus(403);
    }

    public function test_un_administrateur_suspendu_est_refuse_sur_les_routes_admin(): void
    {
        $adminSuspendu = $this->makeUser(['role' => User::ROLE_ADMIN, 'statut' => 'suspendu']);
        $token = $adminSuspendu->createToken('test')->plainTextToken;

        $this->withToken($token)->withHeaders([
            'X-User-Role' => 'admin', 'X-User-Id' => $adminSuspendu->id, 'Accept' => 'application/json',
        ])->getJson('/api/v1/admin/users')->assertStatus(403);
    }

    public function test_login_d_un_compte_suspendu_echoue_avec_le_message_generique(): void
    {
        $user = $this->makeUser(['statut' => 'suspendu']);

        $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'password123'])
            ->assertStatus(401)
            ->assertJsonPath('message', 'Identifiants invalides.')
            ->assertJsonMissingPath('token');
    }

    public function test_login_echou_emails_inconnu_et_mot_de_passe_faux_produisent_la_meme_reponse(): void
    {
        $user = $this->makeUser();

        $inconnu = $this->postJson('/api/v1/auth/login', [
            'email' => 'personne-inconnue-'.uniqid().'@example.ci', 'password' => 'password123',
        ]);
        $faux = $this->postJson('/api/v1/auth/login', [
            'email' => $user->email, 'password' => 'mauvais-mot-de-passe',
        ]);

        $inconnu->assertStatus(401)->assertJsonPath('message', 'Identifiants invalides.');
        $faux->assertStatus(401)->assertJsonPath('message', 'Identifiants invalides.');
        $this->assertSame($inconnu->json(), $faux->json());
    }

    public function test_validation_jwt_refuse_un_compte_suspendu(): void
    {
        $user = $this->makeUser(['statut' => 'suspendu']);
        $token = $user->createToken('test')->plainTextToken;

        $sig = hash_hmac('sha256', "GET\n/internal/jwt/validate\n[]", (string) config('services.internal.signing_key'));
        $this->withToken($token)->withHeader('X-Djassa-Signature', $sig)
            ->getJson('/internal/jwt/validate')->assertStatus(401);
    }

    public function test_suspension_par_admin_revoque_les_jetons_existants(): void
    {
        $cible = $this->makeUser();
        $tokenCible = $cible->createToken('test')->plainTextToken;

        $this->withToken($tokenCible)->getJson('/api/v1/auth/me')->assertOk();

        $this->app['auth']->forgetGuards();
        $this->actingAdmin()->putJson('/api/v1/admin/users/'.$cible->id, ['statut' => 'suspendu'])
            ->assertOk()->assertJsonPath('data.statut', 'suspendu');

        $log = AuditLog::where('action', 'admin.user_updated')->latest('created_at')->firstOrFail();
        $this->assertSame('suspendu', $log->meta['statut'] ?? null);

        $this->app['auth']->forgetGuards();
        $this->withToken($tokenCible)->getJson('/api/v1/auth/me')->assertStatus(401);
    }

    public function test_changement_de_role_par_admin_revoque_les_jetons_existants(): void
    {
        $this->actingAdmin();
        $cible = $this->makeUser();
        $tokenCible = $cible->createToken('test')->plainTextToken;

        $this->actingAdmin()->putJson('/api/v1/admin/users/'.$cible->id, ['role' => 'vendeur_pro'])
            ->assertOk()->assertJsonPath('data.role', 'vendeur_pro');

        $log = AuditLog::where('action', 'admin.user_updated')->latest('created_at')->firstOrFail();
        $this->assertSame('vendeur_pro', $log->meta['role'] ?? null);

        $this->app['auth']->forgetGuards();
        $this->withToken($tokenCible)->getJson('/api/v1/auth/me')->assertStatus(401);
    }

    public function test_creation_utilisateur_par_admin_journalise_le_role(): void
    {
        $this->actingAdmin();

        $this->actingAdmin()->postJson('/api/v1/admin/users', [
            'nom' => 'Journalise', 'email' => 'journalise-'.uniqid().'@example.ci',
            'role' => 'vendeur_pro', 'password' => 'password123',
        ])->assertCreated();

        $log = AuditLog::where('action', 'admin.user_created')->latest('created_at')->firstOrFail();
        $this->assertSame('vendeur_pro', $log->meta['role'] ?? null);
    }

    public function test_l_acteur_d_audit_vient_du_jeton_pas_de_l_en_tete_forge(): void
    {
        $victime = $this->makeUser(['role' => User::ROLE_ADMIN]);
        $admin = $this->makeUser(['role' => User::ROLE_ADMIN]);
        $token = $admin->createToken('test')->plainTextToken;

        $this->withToken($token)->withHeaders([
            'X-User-Role' => 'admin', 'X-User-Id' => $victime->id, 'Accept' => 'application/json',
        ])->postJson('/api/v1/admin/users', [
            'nom' => 'Trace', 'email' => 'trace-'.uniqid().'@example.ci',
            'role' => 'particulier', 'password' => 'password123',
        ])->assertCreated();

        $log = AuditLog::where('action', 'admin.user_created')->latest('created_at')->firstOrFail();
        $this->assertSame($admin->id, $log->user_id);
    }

    public function test_google_refuse_un_compte_suspendu(): void
    {
        $user = $this->makeUser(['statut' => 'suspendu', 'google_id' => 'google-sub-suspendu']);

        $verifier = new class extends GoogleTokenVerifier
        {
            public function verify(string $idToken): ?array
            {
                return ['sub' => 'google-sub-suspendu', 'email' => 'jamais-lu@example.ci', 'name' => 'X'];
            }
        };
        $this->app->instance(GoogleTokenVerifier::class, $verifier);

        $this->postJson('/api/v1/auth/google', ['id_token' => 'token-google'])
            ->assertStatus(401)
            ->assertJsonMissingPath('token');

        $this->assertNotNull($user->fresh());
    }
}
