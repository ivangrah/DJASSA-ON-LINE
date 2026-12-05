<?php

namespace Tests\Feature;

use App\Jobs\SendEmailOtp;
use App\Models\User;
use App\Services\EmailVerificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/** Recette du système OTP e-mail propre au service Auth (V1.3, étape 4). */
class EmailVerificationTest extends TestCase
{
    use RefreshDatabase;

    private const PEPPER = 'test-otp-pepper-never-in-production';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'brevo.otp_pepper' => self::PEPPER,
            'brevo.otp.cooldown_seconds' => 60,
            'brevo.otp.max_requests_per_hour' => 3,
            'brevo.otp.max_attempts' => 5,
            'brevo.otp.ttl_minutes' => 10,
        ]);
    }

    private function user(): User
    {
        return User::create([
            'nom' => 'OTP Test',
            'email' => 'otp-test@example.ci',
            'password' => bcrypt('password123'),
            'role' => User::ROLE_PARTICULIER,
        ]);
    }

    /** Insère un code connu (hash HMAC) pour tester la vérification. */
    private function seedCode(User $user, string $code, int $tentatives = 0, ?string $expiresAt = null): string
    {
        $id = (string) \Illuminate\Support\Str::uuid();
        DB::table('email_verification_codes')->insert([
            'id' => $id,
            'user_id' => $user->id,
            'code_hash' => hash_hmac('sha256', $code, self::PEPPER),
            'purpose' => EmailVerificationService::PURPOSE_EMAIL,
            'expires_at' => $expiresAt ?? now()->addMinutes(10),
            'tentatives' => $tentatives,
            'consomme_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $id;
    }

    public function test_envoi_otp_dispatche_le_job_apres_commit(): void
    {
        Queue::fake();
        $user = $this->user();

        $this->postJson('/api/v1/auth/email/verify/send', ['email' => $user->email])
            ->assertStatus(202);

        Queue::assertPushed(SendEmailOtp::class, function (SendEmailOtp $job) use ($user): bool {
            return $job->email === $user->email && preg_match('/^\d{6}$/', $job->code) === 1;
        });
        $this->assertNull($user->fresh()->email_verified_at);
    }

    public function test_envoi_otp_email_inconnu_reste_generique(): void
    {
        Queue::fake();

        $this->postJson('/api/v1/auth/email/verify/send', ['email' => 'inconnu@example.ci'])
            ->assertStatus(202);

        Queue::assertNotPushed(SendEmailOtp::class);
    }

    public function test_cooldown_60s_et_max_3_demandes_par_heure(): void
    {
        Queue::fake();
        $user = $this->user();

        $this->postJson('/api/v1/auth/email/verify/send', ['email' => $user->email])->assertStatus(202);
        // Deuxième demande immédiate -> cooldown 60 s.
        $this->postJson('/api/v1/auth/email/verify/send', ['email' => $user->email])->assertStatus(429);

        // Simule 3 demandes déjà effectuées dans l'heure (anciennes > 60 s).
        for ($i = 0; $i < 3; $i++) {
            DB::table('email_verification_codes')->insert([
                'id' => (string) \Illuminate\Support\Str::uuid(),
                'user_id' => $user->id,
                'code_hash' => hash_hmac('sha256', '000000', self::PEPPER),
                'purpose' => EmailVerificationService::PURPOSE_EMAIL,
                'expires_at' => now()->addMinutes(10),
                'tentatives' => 0,
                'consomme_at' => null,
                'created_at' => now()->subMinutes(10 - $i),
                'updated_at' => now()->subMinutes(10 - $i),
            ]);
        }
        $this->postJson('/api/v1/auth/email/verify/send', ['email' => $user->email])->assertStatus(429);
    }

    public function test_code_valide_consomme_atomiquement_et_marque_email_verifie(): void
    {
        $user = $this->user();
        $id = $this->seedCode($user, '123456');

        $this->postJson('/api/v1/auth/email/verify/check', [
            'email' => $user->email,
            'code' => '123456',
        ])->assertStatus(200);

        $this->assertNotNull($user->fresh()->email_verified_at);
        $this->assertNotNull(DB::table('email_verification_codes')->where('id', $id)->value('consomme_at'));
    }

    public function test_code_invalide_5_fois_puis_429(): void
    {
        $user = $this->user();
        $this->seedCode($user, '123456');

        for ($i = 1; $i <= 4; $i++) {
            $this->postJson('/api/v1/auth/email/verify/check', [
                'email' => $user->email,
                'code' => '999999',
            ])->assertStatus(422);
        }
        // 5e tentative infructueuse -> 429.
        $this->postJson('/api/v1/auth/email/verify/check', [
            'email' => $user->email,
            'code' => '999999',
        ])->assertStatus(429);
        // Même le bon code est désormais refusé.
        $this->postJson('/api/v1/auth/email/verify/check', [
            'email' => $user->email,
            'code' => '123456',
        ])->assertStatus(429);
        $this->assertNull($user->fresh()->email_verified_at);
    }

    public function test_code_expire_est_refuse(): void
    {
        $user = $this->user();
        $this->seedCode($user, '123456', 0, now()->subMinute()->toDateTimeString());

        $this->postJson('/api/v1/auth/email/verify/check', [
            'email' => $user->email,
            'code' => '123456',
        ])->assertStatus(422);
        $this->assertNull($user->fresh()->email_verified_at);
    }

    public function test_code_consomme_nest_pas_reutilisable(): void
    {
        $user = $this->user();
        $this->seedCode($user, '123456');

        $this->postJson('/api/v1/auth/email/verify/check', [
            'email' => $user->email,
            'code' => '123456',
        ])->assertStatus(200);
        $this->postJson('/api/v1/auth/email/verify/check', [
            'email' => $user->email,
            'code' => '123456',
        ])->assertStatus(422);
    }

    public function test_aucun_code_otp_ni_pepper_ne_fuit_dans_la_reponse(): void
    {
        Queue::fake();
        $user = $this->user();
        $this->seedCode($user, '123456');

        $send = $this->postJson('/api/v1/auth/email/verify/send', ['email' => $user->email]);
        $check = $this->postJson('/api/v1/auth/email/verify/check', [
            'email' => $user->email,
            'code' => '999999',
        ]);

        foreach ([$send->getContent(), $check->getContent()] as $content) {
            $this->assertStringNotContainsString(self::PEPPER, $content);
            $this->assertStringNotContainsString('123456', $content);
        }
    }
}
