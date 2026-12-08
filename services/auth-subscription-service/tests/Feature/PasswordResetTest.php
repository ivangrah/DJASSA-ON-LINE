<?php

namespace Tests\Feature;

use App\Jobs\SendPasswordResetEmail;
use App\Models\User;
use App\Services\AuthJwtService;
use App\Services\PasswordResetService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/** Parcours autonome « mot de passe oublié » par OTP e-mail (Auth). */
class PasswordResetTest extends TestCase
{
    use RefreshDatabase;

    private const PEPPER = 'test-otp-pepper-never-in-production';
    private const EMAIL = 'reset-test@example.ci';
    private const ANCIEN = 'ancien-mot-de-passe';
    private const NOUVEAU = 'nouveau-mot-de-passe-1';
    private const CODE = '123456';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'brevo.otp_pepper' => self::PEPPER,
            'password_reset.ttl_minutes' => 15,
            'password_reset.max_attempts' => 5,
            'password_reset.reset_token_ttl_minutes' => 10,
        ]);
    }

    private function user(string $email = self::EMAIL, string $password = self::ANCIEN): User
    {
        return User::create([
            'nom' => 'Reset Test',
            'email' => $email,
            'password' => bcrypt($password),
            'role' => User::ROLE_PARTICULIER,
        ]);
    }

    /** Insère une demande connue (code haché) pour piloter expiration/tentatives. */
    private function demande(
        User $user,
        string $code = self::CODE,
        ?Carbon $expiresAt = null,
        int $attempts = 0,
        ?Carbon $consumedAt = null,
        ?string $resetToken = null,
        ?Carbon $resetTokenExpiresAt = null,
        ?Carbon $resetTokenConsumedAt = null,
    ): void {
        $service = app(PasswordResetService::class);
        DB::table('password_reset_requests')->insert([
            'user_id' => $user->id,
            'email' => $user->email,
            'code_hash' => $service->hashCode($code),
            'attempts' => $attempts,
            'reset_token_hash' => $resetToken !== null ? $service->hashResetToken($resetToken) : null,
            'reset_token_expires_at' => $resetTokenExpiresAt,
            'reset_token_consumed_at' => $resetTokenConsumedAt,
            'expires_at' => $expiresAt ?? now()->addMinutes(15),
            'consumed_at' => $consumedAt,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function verifier(string $code, string $email = self::EMAIL)
    {
        return $this->postJson('/api/v1/auth/reset-password/verify', ['email' => $email, 'code' => $code]);
    }

    private function reset(string $token, string $motDePasse = self::NOUVEAU, string $email = self::EMAIL)
    {
        return $this->postJson('/api/v1/auth/reset-password', [
            'email' => $email,
            'reset_token' => $token,
            'password' => $motDePasse,
            'password_confirmation' => $motDePasse,
        ]);
    }

    public function test_adresse_inconnue_repond_202_meme_message_sans_email(): void
    {
        Queue::fake();

        $this->postJson('/api/v1/auth/forgot-password', ['email' => 'inconnu@example.ci'])
            ->assertStatus(202)
            ->assertExactJson(['message' => PasswordResetService::MESSAGE_DEMANDE]);

        Queue::assertNothingPushed();
        $this->assertSame(0, DB::table('password_reset_requests')->count());
    }

    public function test_compte_inactif_repond_202_sans_email(): void
    {
        Queue::fake();
        $user = $this->user();
        $user->update(['statut' => 'suspendu']);

        $this->postJson('/api/v1/auth/forgot-password', ['email' => $user->email])
            ->assertStatus(202)
            ->assertExactJson(['message' => PasswordResetService::MESSAGE_DEMANDE]);

        Queue::assertNothingPushed();
        $this->assertSame(0, DB::table('password_reset_requests')->count());
    }

    public function test_anti_enumeration_meme_corps_et_statut(): void
    {
        Queue::fake();
        $user = $this->user();

        $connue = $this->postJson('/api/v1/auth/forgot-password', ['email' => $user->email]);
        $inconnue = $this->postJson('/api/v1/auth/forgot-password', ['email' => 'inconnu@example.ci']);

        $connue->assertStatus(202);
        $inconnue->assertStatus(202);
        $this->assertSame($connue->json(), $inconnue->json());
        $this->assertCount(1, Queue::pushed(SendPasswordResetEmail::class));
    }

    public function test_demande_valide_cree_un_code_hache_expirant_en_15_minutes(): void
    {
        Queue::fake();
        $user = $this->user();

        $this->postJson('/api/v1/auth/forgot-password', ['email' => $user->email])->assertStatus(202);

        $ligne = DB::table('password_reset_requests')->first();
        $this->assertNotNull($ligne);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $ligne->code_hash);
        $this->assertSame(0, (int) $ligne->attempts);
        $this->assertNull($ligne->consumed_at);
        $this->assertEqualsWithDelta(now()->addMinutes(15)->timestamp, Carbon::parse($ligne->expires_at)->timestamp, 5);

        $job = Queue::pushed(SendPasswordResetEmail::class)->sole();
        $this->assertSame($user->email, $job->email);
        $this->assertMatchesRegularExpression('/^\d{6}$/', $job->code);
        $this->assertSame($ligne->code_hash, app(PasswordResetService::class)->hashCode($job->code));
        // Jamais le code en clair en base.
        $this->assertSame(0, DB::table('password_reset_requests')->where('code_hash', $job->code)->count());
    }

    public function test_verify_bon_code_renvoie_un_reset_token_hache_en_base(): void
    {
        $user = $this->user();
        $this->demande($user);

        $response = $this->verifier(self::CODE)->assertStatus(200);
        $token = (string) $response->json('reset_token');
        $this->assertNotSame('', $token);

        $ligne = DB::table('password_reset_requests')->first();
        $this->assertNotNull($ligne->consumed_at); // code à usage unique
        $this->assertNotSame($token, $ligne->reset_token_hash);
        $this->assertSame(app(PasswordResetService::class)->hashResetToken($token), $ligne->reset_token_hash);
        $this->assertEqualsWithDelta(now()->addMinutes(10)->timestamp, Carbon::parse($ligne->reset_token_expires_at)->timestamp, 5);
        $this->assertNull($ligne->reset_token_consumed_at);
    }

    public function test_verify_mauvais_code_422_generique_et_incremente_les_tentatives(): void
    {
        $user = $this->user();
        $this->demande($user);

        $this->verifier('999999')
            ->assertStatus(422)
            ->assertExactJson(['message' => PasswordResetService::MESSAGE_CODE_INVALIDE, 'essais_restants' => 4]);

        $this->assertSame(1, (int) DB::table('password_reset_requests')->value('attempts'));
    }

    public function test_essais_restants_decremente_et_423_au_cinquieme_code_faux(): void
    {
        $user = $this->user();
        $this->demande($user);

        foreach ([4, 3, 2, 1] as $restants) {
            $this->verifier('999999')
                ->assertStatus(422)
                ->assertExactJson(['message' => PasswordResetService::MESSAGE_CODE_INVALIDE, 'essais_restants' => $restants]);
        }

        // 5e échec : demande invalidée, verrou explicite pour l'UI.
        $this->verifier('999999')
            ->assertStatus(423)
            ->assertExactJson(['message' => PasswordResetService::MESSAGE_CODE_INVALIDE, 'essais_restants' => 0]);
    }

    public function test_un_bon_code_apres_verrouillage_echoue_aussi(): void
    {
        $user = $this->user();
        $this->demande($user);

        for ($i = 0; $i < 5; $i++) {
            $this->verifier('999999');
        }

        $this->verifier(self::CODE)
            ->assertStatus(423)
            ->assertExactJson(['message' => PasswordResetService::MESSAGE_CODE_INVALIDE, 'essais_restants' => 0]);
        $this->assertSame(0, DB::table('password_reset_requests')->whereNotNull('reset_token_hash')->count());
    }

    public function test_verify_code_expire_422_generique(): void
    {
        $user = $this->user();
        $this->demande($user, expiresAt: now()->subMinute());

        $this->verifier(self::CODE)
            ->assertStatus(422)
            ->assertExactJson(['message' => PasswordResetService::MESSAGE_CODE_INVALIDE, 'essais_restants' => 4]);
    }

    public function test_cinq_codes_faux_invalident_la_demande(): void
    {
        $user = $this->user();
        $this->demande($user);

        for ($i = 0; $i < 4; $i++) {
            $this->verifier('999999')->assertStatus(422);
        }
        $this->verifier('999999')->assertStatus(423);

        // Même le bon code échoue après 5 échecs.
        $this->verifier(self::CODE)->assertStatus(423);
        $this->assertNotNull(DB::table('password_reset_requests')->value('consumed_at'));
    }

    public function test_reset_avec_reset_token_valide_et_revoque_les_sessions(): void
    {
        $user = $this->user();
        $user->createToken('session-test');
        $jwt = app(AuthJwtService::class);
        $tokenJwt = $jwt->issue($user);
        $claims = $jwt->verify($tokenJwt);
        $this->assertNotNull($claims);
        $this->assertTrue($jwt->estAccepte($claims, $user));
        $epochAvant = (int) $user->jwt_epoch;

        $this->demande($user);
        $resetToken = (string) $this->verifier(self::CODE)->assertStatus(200)->json('reset_token');

        $this->reset($resetToken)->assertStatus(200)
            ->assertExactJson(['message' => PasswordResetService::MESSAGE_SUCCES]);

        $frais = $user->fresh();
        $this->assertTrue(Hash::check(self::NOUVEAU, $frais->password));
        $this->assertFalse(Hash::check(self::ANCIEN, $frais->password));
        $this->assertSame(0, $frais->tokens()->count());
        $this->assertSame($epochAvant + 1, (int) $frais->jwt_epoch);
        $this->assertFalse($jwt->estAccepte($claims, $frais));
        $this->assertNotNull(DB::table('password_reset_requests')->value('reset_token_consumed_at'));

        // Bout-en-bout : ancien mot de passe refusé au login, nouveau accepté.
        $this->postJson('/api/v1/auth/login', ['email' => self::EMAIL, 'password' => self::ANCIEN])->assertStatus(401);
        $this->postJson('/api/v1/auth/login', ['email' => self::EMAIL, 'password' => self::NOUVEAU])->assertStatus(200);
    }

    public function test_reset_token_reutilise_422_generique(): void
    {
        $user = $this->user();
        $this->demande($user);
        $resetToken = (string) $this->verifier(self::CODE)->json('reset_token');

        $this->reset($resetToken)->assertStatus(200);
        $this->reset($resetToken)
            ->assertStatus(422)
            ->assertExactJson(['message' => PasswordResetService::MESSAGE_JETON_INVALIDE]);
    }

    public function test_reset_token_expire_422_generique(): void
    {
        $user = $this->user();
        $this->demande($user, resetToken: 'jeton-expire', resetTokenExpiresAt: now()->subMinute());

        $this->reset('jeton-expire')->assertStatus(422)
            ->assertExactJson(['message' => PasswordResetService::MESSAGE_JETON_INVALIDE]);
    }

    public function test_reset_avec_un_autre_email_422_generique(): void
    {
        $user = $this->user();
        $autre = $this->user('autre@example.ci');
        $this->demande($user, resetToken: 'jeton-du-premier', resetTokenExpiresAt: now()->addMinutes(10));

        $this->reset('jeton-du-premier', email: $autre->email)->assertStatus(422)
            ->assertExactJson(['message' => PasswordResetService::MESSAGE_JETON_INVALIDE]);
        $this->assertTrue(Hash::check(self::ANCIEN, $user->fresh()->password));
    }

    public function test_mot_de_passe_trop_court_422(): void
    {
        $user = $this->user();
        $this->demande($user, resetToken: 'jeton-court', resetTokenExpiresAt: now()->addMinutes(10));

        $this->reset('jeton-court', 'court')
            ->assertStatus(422)
            ->assertJsonValidationErrors('password');
        $this->assertNull(DB::table('password_reset_requests')->value('reset_token_consumed_at'));
    }

    public function test_throttle_forgot_password_429(): void
    {
        Queue::fake();

        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/v1/auth/forgot-password', ['email' => 'inconnu@example.ci'])->assertStatus(202);
        }

        $this->postJson('/api/v1/auth/forgot-password', ['email' => 'inconnu@example.ci'])->assertStatus(429);
    }
}
