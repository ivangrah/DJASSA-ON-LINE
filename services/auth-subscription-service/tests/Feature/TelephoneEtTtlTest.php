<?php

namespace Tests\Feature;

use App\Models\PersonalAccessToken;
use App\Models\User;
use App\Services\AdminMfaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** Lot 4 — téléphone CI normalisé + TTL des jetons (admin 12h, autres 30j). */
class TelephoneEtTtlTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function registerPayload(string $telephone, string $suffix): array
    {
        return [
            'nom' => 'Tel Test', 'email' => 'tel-'.$suffix.'@example.ci',
            'telephone' => $telephone, 'password' => 'password123',
            'password_confirmation' => 'password123',
        ];
    }

    /** @dataProvider formesValides */
    public function test_register_formes_valides_normalisees(string $entree, string $attendu, string $suffix): void
    {
        $this->postJson('/api/v1/auth/register', $this->registerPayload($entree, $suffix))
            ->assertStatus(200)
            ->assertJsonPath('user.telephone', $attendu);
        $this->assertDatabaseHas('users', ['telephone' => $attendu]);
    }

    public static function formesValides(): array
    {
        return [
            'international plus' => ['+2250708112233', '+2250708112233', 'intl1'],
            'international 00225' => ['002250708112233', '+2250708112233', 'intl2'],
            'national' => ['0708112233', '+2250708112233', 'nat1'],
            'separateurs espaces' => ['+225 07 08 11 22 33', '+2250708112233', 'sep1'],
            'separateurs points' => ['0708.11.22.33', '+2250708112233', 'sep2'],
            'separateurs tirets' => ['00225-07-08-11-22-33', '+2250708112233', 'sep3'],
        ];
    }

    /** @dataProvider formesInvalides */
    public function test_register_formes_invalides_refusees(string $entree, string $suffix): void
    {
        $this->postJson('/api/v1/auth/register', $this->registerPayload($entree, $suffix))
            ->assertStatus(422)
            ->assertJsonValidationErrors('telephone');
        $this->assertSame(0, User::where('email', 'tel-'.$suffix.'@example.ci')->count());
    }

    public static function formesInvalides(): array
    {
        return [
            'trop court' => ['07081122', 'bad1'],
            'indicatif etranger +33' => ['+33708112233', 'bad2'],
            'lettres' => ['0708ab2233', 'bad3'],
            'international sans zero trunk' => ['+225708112233', 'bad4'],
            'national second chiffre zero' => ['0008112233', 'bad5'],
            'trop long' => ['+225070811223344', 'bad6'],
        ];
    }

    private function loginToken(User $user): string
    {
        return $this->postJson('/api/v1/auth/login', [
            'email' => $user->email, 'password' => 'password123',
        ])->assertStatus(200)->json('token');
    }

    /** Claims d'un JWT émis (3 segments base64url), sans vérification. */
    private function claimsDe(string $jwt): array
    {
        $parts = explode('.', $jwt);
        $this->assertCount(3, $parts);

        return json_decode(base64_decode(strtr($parts[1], '-_', '+/')), true);
    }

    public function test_ttl_particulier_30_jours(): void
    {
        $user = User::create([
            'nom' => 'TTL Particulier', 'email' => 'ttl-part-'.uniqid().'@example.ci',
            'password' => Hash::make('password123'), 'role' => User::ROLE_PARTICULIER,
            'statut' => 'actif', 'plan_abonnement' => 'gratuit',
        ]);
        $claims = $this->claimsDe($this->loginToken($user));

        $delta = $claims['exp'] - $claims['iat'];
        $this->assertGreaterThan(29 * 86400, $delta);
        $this->assertLessThanOrEqual(30 * 86400, $delta);
    }

    public function test_ttl_admin_12_heures_via_verify_mfa(): void
    {
        $admin = User::create([
            'nom' => 'TTL Admin', 'email' => 'ttl-admin-'.uniqid().'@example.ci',
            'password' => Hash::make('password123'), 'role' => User::ROLE_ADMIN,
            'statut' => 'actif', 'plan_abonnement' => 'gratuit',
        ]);
        // Enrôlement MFA complet puis login + verify (le jeton n'est émis qu'après le second facteur).
        $r = $this->postJson('/api/v1/auth/login', ['email' => $admin->email, 'password' => 'password123'])
            ->assertStatus(200);
        $secret = $r->json('secret_base32');
        $mfa = app(AdminMfaService::class);
        $this->postJson('/api/v1/auth/mfa/enroll/confirm', [
            'challenge_token' => $r->json('challenge_token'),
            'code' => $mfa->codeAt($mfa->decodeBase32($secret), now()->timestamp),
        ])->assertStatus(200);
        $this->app['auth']->forgetGuards();
        Carbon::setTestNow(now()->addSeconds(31));

        $login = $this->postJson('/api/v1/auth/login', ['email' => $admin->email, 'password' => 'password123'])
            ->assertStatus(200)->assertJsonPath('mfa_required', true);
        $token = $this->postJson('/api/v1/auth/mfa/verify', [
            'challenge_token' => $login->json('challenge_token'),
            'code' => $mfa->codeAt($mfa->decodeBase32($secret), now()->timestamp),
        ])->assertStatus(200)->json('token');

        $claims = $this->claimsDe($token);
        $delta = $claims['exp'] - $claims['iat'];
        $this->assertGreaterThan(11 * 3600, $delta);
        $this->assertLessThanOrEqual(12 * 3600, $delta);
    }

    public function test_jeton_expire_refuse_par_guard_et_par_validation_gateway(): void
    {
        $user = User::create([
            'nom' => 'Expire Test', 'email' => 'expire-'.uniqid().'@example.ci',
            'password' => Hash::make('password123'), 'role' => User::ROLE_PARTICULIER,
            'statut' => 'actif', 'plan_abonnement' => 'gratuit',
        ]);
        // Sanctum expiré forcé : refusé par la garde ET par la validation gateway.
        $sanctum = $user->createToken('expire')->plainTextToken;
        PersonalAccessToken::findToken($sanctum)->forceFill(['expires_at' => now()->subMinute()])->save();
        $this->withToken($sanctum)->getJson('/api/v1/auth/me')->assertStatus(401);
        $sig = hash_hmac('sha256', "GET\n/internal/jwt/validate\n[]", (string) config('services.internal.signing_key'));
        $this->app['auth']->forgetGuards();
        $this->withToken($sanctum)->withHeader('X-Djassa-Signature', $sig)
            ->getJson('/internal/jwt/validate')->assertStatus(401);

        // JWT expiré : mêmes refus.
        $jwtExpire = app(\App\Services\AuthJwtService::class)->issue($user, now()->subMinute());
        $this->app['auth']->forgetGuards();
        $this->withToken($jwtExpire)->getJson('/api/v1/auth/me')->assertStatus(401);
        $this->app['auth']->forgetGuards();
        $this->withToken($jwtExpire)->withHeader('X-Djassa-Signature', $sig)
            ->getJson('/internal/jwt/validate')->assertStatus(401);
    }
}
