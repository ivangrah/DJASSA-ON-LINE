<?php

namespace Tests\Feature;

use App\Models\AdminMfaChallenge;
use App\Models\AdminMfaEnrollment;
use App\Models\AdminMfaRecoveryCode;
use App\Models\User;
use App\Services\AdminMfaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** Lot 3 (2) — MFA admin TOTP : challenge avant tout jeton Sanctum. */
class AdminMfaTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function admin(array $override = []): User
    {
        return User::create(array_merge([
            'nom' => 'Admin MFA', 'email' => 'admin-mfa-'.uniqid().'@example.ci',
            'password' => Hash::make('password123'), 'role' => User::ROLE_ADMIN,
            'statut' => 'actif', 'plan_abonnement' => 'gratuit',
        ], $override));
    }

    private function login(User $u)
    {
        return $this->postJson('/api/v1/auth/login', [
            'email' => $u->email, 'password' => 'password123',
        ]);
    }

    /** Code TOTP courant pour un secret base32 donné (via le service, vecteurs épinglés séparément). */
    private function codePour(string $secretBase32): string
    {
        $service = app(AdminMfaService::class);

        return $service->codeAt($service->decodeBase32($secretBase32), now()->timestamp);
    }

    /** Enrôle complètement un admin et retourne le secret base32 + codes de recovery. */
    private function enroll(User $admin): array
    {
        $r = $this->login($admin)->assertStatus(200)
            ->assertJsonPath('mfa_enrollment_required', true)
            ->assertJsonMissingPath('token');
        $secret = $r->json('secret_base32');
        $challenge = $r->json('challenge_token');

        $confirm = $this->postJson('/api/v1/auth/mfa/enroll/confirm', [
            'challenge_token' => $challenge, 'code' => $this->codePour($secret),
        ])->assertStatus(200)->assertJsonStructure(['token', 'recovery_codes']);

        return [$secret, $confirm->json('recovery_codes'), $confirm->json('token')];
    }

    public function test_vecteurs_rfc6238_connus(): void
    {
        $service = app(AdminMfaService::class);
        // Vecteurs RFC 6238 SHA-1, secret ASCII « 12345678901234567890 », 8 chiffres.
        $secret = '12345678901234567890';
        $this->assertSame('94287082', $service->codeAt($secret, 59, 8));
        $this->assertSame('07081804', $service->codeAt($secret, 1111111109, 8));
        $this->assertSame('14050471', $service->codeAt($secret, 1111111111, 8));
        $this->assertSame('89005924', $service->codeAt($secret, 1234567890, 8));
        $this->assertSame('69279037', $service->codeAt($secret, 2000000000, 8));
        $this->assertSame('65353130', $service->codeAt($secret, 20000000000, 8));
        // Base32 aller-retour.
        $this->assertSame($secret, $service->decodeBase32($service->encodeBase32($secret)));
    }

    public function test_non_admin_login_inchange_token_direct(): void
    {
        $user = User::create([
            'nom' => 'Particulier MFA', 'email' => 'part-mfa-'.uniqid().'@example.ci',
            'password' => Hash::make('password123'), 'role' => User::ROLE_PARTICULIER,
            'statut' => 'actif', 'plan_abonnement' => 'gratuit',
        ]);
        $this->login($user)->assertStatus(200)->assertJsonStructure(['token'])
            ->assertJsonMissingPath('mfa_required');
    }

    public function test_interrupteur_local_desactive_la_porte_mfa_admin_mais_defaut_actif(): void
    {
        // Défaut de configuration : la porte MFA admin est imposée.
        $this->assertTrue((bool) config('services.admin_mfa.required'));
        $admin = $this->admin();
        $this->login($admin)->assertStatus(200)
            ->assertJsonPath('mfa_enrollment_required', true)
            ->assertJsonMissingPath('token');

        // Interrupteur réservé aux environnements de test locaux : jeton direct, aucune donnée MFA.
        config(['services.admin_mfa.required' => false]);
        $this->login($admin)->assertStatus(200)->assertJsonStructure(['token'])
            ->assertJsonMissingPath('mfa_required')
            ->assertJsonMissingPath('mfa_enrollment_required')
            ->assertJsonMissingPath('secret_base32');
    }

    public function test_admin_sans_mfa_enrollment_puis_confirm_et_recovery_hashes(): void
    {
        $admin = $this->admin();
        [$secret, $recovery, $token] = $this->enroll($admin);

        $this->assertNotEmpty($token);
        $this->assertCount(10, $recovery);
        $enrollment = AdminMfaEnrollment::where('user_id', $admin->id)->firstOrFail();
        $this->assertSame('active', $enrollment->statut);
        $this->assertNotNull($enrollment->confirmed_at);
        $this->assertNotEmpty($enrollment->secret_encrypted);
        $this->assertStringStartsWith('v1:', $enrollment->secret_encrypted);
        $this->assertStringNotContainsString($secret, $enrollment->secret_encrypted);

        // Recovery : 10 lignes hashées (32 octets en hex = 64 chars), jamais le clair en base.
        $rows = DB::table('admin_mfa_recovery_codes')
            ->selectRaw("encode(code_hash, 'hex') as code_hash_hex")
            ->where('enrollment_id', $enrollment->id)->get();
        $this->assertCount(10, $rows);
        foreach ($rows as $row) {
            $this->assertSame(64, strlen($row->code_hash_hex));
        }
        $dump = json_encode($rows->toArray());
        foreach ($recovery as $code) {
            $this->assertStringNotContainsString($code, $dump);
            $this->assertStringNotContainsString(strtolower(str_replace('-', '', $code)), $dump);
        }
    }

    public function test_admin_avec_mfa_verify_totp_et_anti_rejeu(): void
    {
        $admin = $this->admin();
        [$secret] = $this->enroll($admin);
        $this->app['auth']->forgetGuards();
        // Pas TOTP suivant : le code d'enrôlement vient d'être consommé (anti-rejeu).
        Carbon::setTestNow(now()->addSeconds(31));

        $r = $this->login($admin)->assertStatus(200)
            ->assertJsonPath('mfa_required', true)->assertJsonMissingPath('token');
        $challenge = $r->json('challenge_token');
        $code = $this->codePour($secret);

        $this->postJson('/api/v1/auth/mfa/verify', ['challenge_token' => $challenge, 'code' => $code])
            ->assertStatus(200)->assertJsonStructure(['token']);

        // Rejeu du même code sur un NOUVEAU challenge (même pas de temps) → anti-rejeu 401.
        $this->app['auth']->forgetGuards();
        $challenge2 = $this->login($admin)->json('challenge_token');
        $this->postJson('/api/v1/auth/mfa/verify', ['challenge_token' => $challenge2, 'code' => $code])
            ->assertStatus(401);
    }

    public function test_mauvais_code_401_et_tentatives_persistees(): void
    {
        $admin = $this->admin();
        [$secret] = $this->enroll($admin);
        $this->app['auth']->forgetGuards();
        $challenge = $this->login($admin)->json('challenge_token');

        $mauvais = $this->codePour($secret) === '000000' ? '111111' : '000000';
        $this->postJson('/api/v1/auth/mfa/verify', ['challenge_token' => $challenge, 'code' => $mauvais])
            ->assertStatus(401);
        $this->postJson('/api/v1/auth/mfa/verify', ['challenge_token' => $challenge, 'code' => $mauvais])
            ->assertStatus(401);

        $row = AdminMfaChallenge::where('user_id', $admin->id)->whereNull('consumed_at')->first();
        $this->assertNotNull($row);
        $this->assertSame(2, (int) $row->attempts);
    }

    public function test_challenge_expire_401(): void
    {
        $admin = $this->admin();
        [$secret] = $this->enroll($admin);
        $this->app['auth']->forgetGuards();
        $challenge = $this->login($admin)->json('challenge_token');

        Carbon::setTestNow(now()->addMinutes(6));
        $this->postJson('/api/v1/auth/mfa/verify', [
            'challenge_token' => $challenge, 'code' => $this->codePour($secret),
        ])->assertStatus(401);
    }

    public function test_recovery_code_usage_unique(): void
    {
        $admin = $this->admin();
        [, $recovery] = $this->enroll($admin);
        $this->app['auth']->forgetGuards();
        $challenge = $this->login($admin)->json('challenge_token');

        $this->postJson('/api/v1/auth/mfa/verify', [
            'challenge_token' => $challenge, 'recovery_code' => $recovery[0],
        ])->assertStatus(200)->assertJsonStructure(['token']);

        $this->app['auth']->forgetGuards();
        $challenge2 = $this->login($admin)->json('challenge_token');
        $this->postJson('/api/v1/auth/mfa/verify', [
            'challenge_token' => $challenge2, 'recovery_code' => $recovery[0],
        ])->assertStatus(401);
    }

    public function test_disable_detruit_secret_et_revoque_tokens(): void
    {
        $admin = $this->admin();
        [$secret, , $token] = $this->enroll($admin);
        $this->app['auth']->forgetGuards();

        $this->withToken($token)->getJson('/api/v1/admin/mfa/status')
            ->assertStatus(200)->assertJsonPath('enrolled', true);

        $legacy = $admin->createToken('legacy-avant-disable')->plainTextToken;
        Carbon::setTestNow(now()->addSeconds(31)); // pas suivant (anti-rejeu)
        $this->withToken($token)->postJson('/api/v1/admin/mfa/enrollments/disable', [
            'code' => $this->codePour($secret),
        ])->assertStatus(200)->assertJsonPath('disabled', true);

        $enrollment = AdminMfaEnrollment::where('user_id', $admin->id)->firstOrFail();
        $this->assertSame('disabled', $enrollment->statut);
        $this->assertEmpty($enrollment->secret_encrypted);
        $this->assertDatabaseHas('admin_mfa_recovery_codes', [
            'enrollment_id' => $enrollment->id,
        ]);
        $this->assertSame(0, AdminMfaRecoveryCode::where('enrollment_id', $enrollment->id)
            ->whereNull('revoked_at')->count());
        // Révocation : les jetons Sanctum hérités sont supprimés en base.
        // Limite JWT documentée (Lot 4 §5) : un JWT déjà émis reste acceptable
        // jusqu'à son exp (12 h admin) ou suspension du compte — pas de denylist.
        $this->app['auth']->forgetGuards();
        $this->withToken($legacy)->getJson('/api/v1/admin/mfa/status')->assertStatus(401);
    }

    public function test_admin_suspendu_refuse_avant_tout_flux_mfa(): void
    {
        $admin = $this->admin(['statut' => 'suspendu']);
        $this->login($admin)->assertStatus(401)->assertJsonMissingPath('token')
            ->assertJsonMissingPath('mfa_required');
        $this->assertSame(0, AdminMfaChallenge::where('user_id', $admin->id)->count());
        $this->assertSame(0, AdminMfaEnrollment::where('user_id', $admin->id)->count());
    }

    public function test_challenge_token_inutilisable_comme_bearer_sur_route_admin(): void
    {
        $admin = $this->admin();
        $this->enroll($admin);
        $this->app['auth']->forgetGuards();

        $r = $this->login($admin)->assertStatus(200)
            ->assertJsonPath('mfa_required', true)->assertJsonMissingPath('token');
        $challengeToken = $r->json('challenge_token');
        $this->assertNotEmpty($challengeToken);
        // Aucun jeton émis par le login challenge (les jetons émis sont des JWT
        // stateless : aucune ligne Sanctum créée par l'enrôlement non plus).
        $this->assertSame(0, $admin->tokens()->count());

        // Le challenge_token présenté comme Bearer n'ouvre aucune route admin.
        $this->withToken($challengeToken)->getJson('/api/v1/admin/mfa/status')
            ->assertStatus(401);
    }

    public function test_verrouillage_apres_cinq_essais_puis_nouveau_challenge_fonctionnel(): void
    {
        $admin = $this->admin();
        [$secret] = $this->enroll($admin);
        $this->app['auth']->forgetGuards();
        Carbon::setTestNow(now()->addSeconds(31)); // pas TOTP suivant (anti-rejeu à part)

        $challenge = $this->login($admin)->assertStatus(200)->json('challenge_token');

        // Mauvais code garanti hors fenêtre ±1 pas.
        $service = app(AdminMfaService::class);
        $secretBytes = $service->decodeBase32($secret);
        $step = $service->stepAt(now()->timestamp);
        $valides = [
            $service->codeAt($secretBytes, ($step - 1) * 30),
            $service->codeAt($secretBytes, $step * 30),
            $service->codeAt($secretBytes, ($step + 1) * 30),
        ];
        $mauvais = '000000';
        while (in_array($mauvais, $valides, true)) {
            $mauvais = str_pad((string) ((int) $mauvais + 1), 6, '0', STR_PAD_LEFT);
        }

        for ($i = 1; $i <= 5; $i++) {
            $this->postJson('/api/v1/auth/mfa/verify', ['challenge_token' => $challenge, 'code' => $mauvais])
                ->assertStatus(401)->assertJsonPath('message', 'Code invalide.')
                ->assertJsonMissingPath('token');
        }
        $verrouille = AdminMfaChallenge::where('user_id', $admin->id)->whereNull('consumed_at')->first();
        $this->assertNotNull($verrouille);
        $this->assertSame(5, (int) $verrouille->attempts);

        // 6e essai, même avec le BON code : challenge épuisé → 401 générique, aucun jeton.
        $this->postJson('/api/v1/auth/mfa/verify', [
            'challenge_token' => $challenge, 'code' => $this->codePour($secret),
        ])->assertStatus(401)->assertJsonPath('message', 'Code invalide.')
            ->assertJsonMissingPath('token');

        // Un nouveau login émet un challenge frais et fonctionnel.
        $this->app['auth']->forgetGuards();
        $nouveau = $this->login($admin)->assertStatus(200)
            ->assertJsonPath('mfa_required', true)->json('challenge_token');
        $this->assertNotSame($challenge, $nouveau);
        $this->postJson('/api/v1/auth/mfa/verify', [
            'challenge_token' => $nouveau, 'code' => $this->codePour($secret),
        ])->assertStatus(200)->assertJsonStructure(['token']);
    }
}
