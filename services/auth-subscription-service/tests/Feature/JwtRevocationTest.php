<?php

namespace Tests\Feature;

use App\Models\JwtRevokedToken;
use App\Models\User;
use App\Services\AdminMfaService;
use App\Services\AuthJwtService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** Lot 4ter — JWT révoquables : epoch par utilisateur + denylist par jti. */
class JwtRevocationTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function user(array $override = []): User
    {
        return User::create(array_merge([
            'nom' => 'Revoque Test', 'email' => 'revoque-'.uniqid().'@example.ci',
            'password' => Hash::make('password123'), 'role' => User::ROLE_PARTICULIER,
            'statut' => 'actif', 'plan_abonnement' => 'gratuit',
        ], $override));
    }

    private function login(User $u): string
    {
        return $this->postJson('/api/v1/auth/login', [
            'email' => $u->email, 'password' => 'password123',
        ])->assertStatus(200)->json('token');
    }

    private function validerGateway(string $token)
    {
        $this->app['auth']->forgetGuards();

        $sig = hash_hmac('sha256', "GET\n/internal/jwt/validate\n[]", (string) config('services.internal.signing_key'));

        return $this->withToken($token)->withHeader('X-Djassa-Signature', $sig)
            ->getJson('/internal/jwt/validate');
    }

    private function claimsDe(string $jwt): array
    {
        return json_decode(base64_decode(strtr(explode('.', $jwt)[1], '-_', '+/')), true);
    }

    public function test_logout_revoque_le_jti_puis_nouveau_login_fonctionne(): void
    {
        $user = $this->user();
        $token = $this->login($user);
        $this->validerGateway($token)->assertStatus(200);

        // Ligne expirée préexistante : le nettoyage opportuniste à l'écriture la supprime.
        JwtRevokedToken::create([
            'jti' => 'expiree-ancienne', 'utilisateur_id' => $user->id,
            'expires_at' => now()->subDay(),
        ]);

        $this->withToken($token)->postJson('/api/v1/auth/logout')->assertStatus(200);
        $this->assertDatabaseHas('jwt_revoked_tokens', [
            'jti' => $this->claimsDe($token)['jti'], 'utilisateur_id' => $user->id,
        ]);
        $this->assertSame(0, JwtRevokedToken::where('jti', 'expiree-ancienne')->count());

        $this->validerGateway($token)->assertStatus(401);
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/v1/auth/me')->assertStatus(401);

        $nouveau = $this->login($user->fresh());
        $this->assertNotSame($token, $nouveau);
        $this->validerGateway($nouveau)->assertStatus(200);
    }

    public function test_reset_mot_de_passe_admin_revoque_les_jwt(): void
    {
        $admin = $this->user(['role' => User::ROLE_ADMIN]);
        $cible = $this->user();
        $tokenCible = $this->login($cible);
        $tokenAdmin = app(AuthJwtService::class)->issue($admin);

        $r = $this->withToken($tokenAdmin)->postJson('/api/v1/admin/users/'.$cible->id.'/reset-password')
            ->assertStatus(200);

        $this->validerGateway($tokenCible)->assertStatus(401);
        $this->app['auth']->forgetGuards();
        $this->withToken($tokenCible)->getJson('/api/v1/auth/me')->assertStatus(401);

        // Le mot de passe temporaire émis fonctionne pour un nouveau login.
        $this->postJson('/api/v1/auth/login', [
            'email' => $cible->email, 'password' => $r->json('temporary_password'),
        ])->assertStatus(200)->assertJsonStructure(['token']);
    }

    public function test_changement_de_role_revoque_les_jwt(): void
    {
        $admin = $this->user(['role' => User::ROLE_ADMIN]);
        $cible = $this->user();
        $tokenCible = $this->login($cible);
        $tokenAdmin = app(AuthJwtService::class)->issue($admin);

        $this->withToken($tokenAdmin)->putJson('/api/v1/admin/users/'.$cible->id, [
            'role' => 'vendeur_pro',
        ])->assertStatus(200);

        $this->validerGateway($tokenCible)->assertStatus(401);
    }

    public function test_disable_mfa_revoque_les_jwt(): void
    {
        $admin = $this->user(['role' => User::ROLE_ADMIN]);
        $mfa = app(AdminMfaService::class);
        $r = $this->postJson('/api/v1/auth/login', ['email' => $admin->email, 'password' => 'password123'])
            ->assertStatus(200);
        $secret = $r->json('secret_base32');
        $confirm = $this->postJson('/api/v1/auth/mfa/enroll/confirm', [
            'challenge_token' => $r->json('challenge_token'),
            'code' => $mfa->codeAt($mfa->decodeBase32($secret), now()->timestamp),
        ])->assertStatus(200);
        $token = $confirm->json('token');
        $this->validerGateway($token)->assertStatus(200);

        Carbon::setTestNow(now()->addSeconds(31));
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->postJson('/api/v1/admin/mfa/enrollments/disable', [
            'code' => $mfa->codeAt($mfa->decodeBase32($secret), now()->timestamp),
        ])->assertStatus(200)->assertJsonPath('disabled', true);

        $this->validerGateway($token)->assertStatus(401);
    }

    public function test_tev_falsifiee_refusee(): void
    {
        $user = $this->user();
        $b64 = fn (string $bin): string => rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
        $header = $b64(json_encode(['alg' => 'HS256', 'typ' => 'JWT']));
        $payload = $b64(json_encode([
            'sub' => $user->id, 'iat' => time(), 'exp' => time() + 3600,
            'jti' => 'falsifie-001', 'tev' => 999,
        ]));
        $sig = $b64(hash_hmac('sha256', $header.'.'.$payload, (string) config('services.auth_jwt.secret'), true));

        $this->validerGateway($header.'.'.$payload.'.'.$sig)->assertStatus(401);
    }

    public function test_p1_6_reemmet_un_jwt_de_session_apres_epoch(): void
    {
        $admin = $this->user(['role' => User::ROLE_ADMIN]);
        $ancien = app(AuthJwtService::class)->issue($admin);

        $r = $this->withToken($ancien)->patchJson('/api/v1/admin/profile', [
            'password' => 'nouveau-mot-de-passe-1', 'current_password' => 'password123',
        ])->assertStatus(200)->assertJsonStructure(['token']);
        $nouveau = $r->json('token');
        $this->assertNotSame($ancien, $nouveau);

        // Ancien JWT révoqué par l'epoch ; nouveau JWT de session accepté partout.
        $this->validerGateway($ancien)->assertStatus(401);
        $this->validerGateway($nouveau)->assertStatus(200)->assertHeader('X-User-Id', $admin->id);
        $this->app['auth']->forgetGuards();
        $this->withToken($nouveau)->getJson('/api/v1/auth/me')->assertStatus(200);
    }
}
