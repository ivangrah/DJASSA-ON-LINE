<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\AuthJwtService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** Lot 4 JWT — HS256 maison strict, transition Sanctum acceptée à la validation. */
class AuthJwtTest extends TestCase
{
    use RefreshDatabase;

    private function user(array $override = []): User
    {
        return User::create(array_merge([
            'nom' => 'JWT Lot4', 'email' => 'jwt4-'.uniqid().'@example.ci',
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

    private function b64url(string $bin): string
    {
        return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
    }

    public function test_login_emet_un_jwt_3_parties_exp_30_jours_pour_particulier(): void
    {
        $user = $this->user();
        $token = $this->login($user);

        $parts = explode('.', $token);
        $this->assertCount(3, $parts);
        $header = json_decode(base64_decode(strtr($parts[0], '-_', '+/')), true);
        $claims = json_decode(base64_decode(strtr($parts[1], '-_', '+/')), true);
        $this->assertSame('HS256', $header['alg']);
        $this->assertSame($user->id, $claims['sub']);
        $delta = $claims['exp'] - $claims['iat'];
        $this->assertGreaterThan(29 * 86400, $delta);
        $this->assertLessThanOrEqual(30 * 86400, $delta);

        // Accepté par la validation gateway ET par la garde du service (route authentifiée).
        $this->validerGateway($token)->assertStatus(200)
            ->assertHeader('X-User-Id', $user->id)
            ->assertHeader('X-User-Role', User::ROLE_PARTICULIER);
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/v1/auth/me')->assertStatus(200);
    }

    public function test_signature_falsifiee_refusee(): void
    {
        $user = $this->user();
        $token = $this->login($user);
        $parts = explode('.', $token);
        // Altère le premier caractère de la signature (re-encodage valide, signature fausse).
        $parts[2] = ($parts[2][0] === 'A' ? 'B' : 'A').substr($parts[2], 1);

        $this->validerGateway(implode('.', $parts))->assertStatus(401);
    }

    public function test_alg_none_refuse(): void
    {
        $user = $this->user();
        $header = $this->b64url(json_encode(['alg' => 'none', 'typ' => 'JWT']));
        $payload = $this->b64url(json_encode([
            'sub' => $user->id, 'iat' => time(), 'exp' => time() + 3600, 'jti' => 'x',
        ]));

        $this->validerGateway($header.'.'.$payload.'.')->assertStatus(401);
        $this->app['auth']->forgetGuards();
        $this->withToken($header.'.'.$payload.'.')->getJson('/api/v1/auth/me')->assertStatus(401);
    }

    public function test_jwt_valide_compte_suspendu_refuse(): void
    {
        $user = $this->user();
        $token = $this->login($user);
        $user->update(['statut' => 'suspendu']);

        $this->validerGateway($token)->assertStatus(401);
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/v1/auth/me')->assertStatus(401);
    }

    public function test_ancien_jeton_sanctum_toujours_accepte_transition(): void
    {
        $user = $this->user();
        $sanctum = $user->createToken('transition')->plainTextToken;

        $this->validerGateway($sanctum)->assertStatus(200)
            ->assertHeader('X-User-Id', $user->id);
        $this->app['auth']->forgetGuards();
        $this->withToken($sanctum)->getJson('/api/v1/auth/me')->assertStatus(200);
    }

    public function test_jwt_admin_exp_12_heures(): void
    {
        $admin = $this->user(['role' => User::ROLE_ADMIN]);
        $jwt = app(AuthJwtService::class);
        $token = $jwt->issue($admin);
        $claims = json_decode(base64_decode(strtr(explode('.', $token)[1], '-_', '+/')), true);

        $delta = $claims['exp'] - $claims['iat'];
        $this->assertGreaterThan(11 * 3600, $delta);
        $this->assertLessThanOrEqual(12 * 3600, $delta);
    }
}
