<?php

namespace Tests\Feature;

use App\Jobs\SendWelcomeEmail;
use App\Services\GoogleTokenVerifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/** E-mail de bienvenue : dispatch à la création (register + Google), template sûr, destinataire. */
class WelcomeEmailTest extends TestCase
{
    use RefreshDatabase;

    public function test_job_de_bienvenue_dispatche_a_l_inscription(): void
    {
        Queue::fake();

        $this->postJson('/api/v1/auth/register', [
            'nom' => 'Aya Test', 'email' => 'aya-bienvenue@example.ci',
            'telephone' => '+2250700000002', 'password' => 'password123',
            'password_confirmation' => 'password123',
        ])->assertStatus(200);

        Queue::assertPushed(SendWelcomeEmail::class,
            fn (SendWelcomeEmail $job) => $job->email === 'aya-bienvenue@example.ci' && $job->nom === 'Aya Test');
    }

    public function test_job_de_bienvenue_dispatche_a_la_creation_google(): void
    {
        Queue::fake();
        $this->app->instance(GoogleTokenVerifier::class, new class extends GoogleTokenVerifier
        {
            public function verify(string $idToken): ?array
            {
                return ['sub' => 'google-sub-welcome', 'email' => 'google-bienvenue@example.ci', 'name' => 'Koffi Google'];
            }
        });

        $this->postJson('/api/v1/auth/google', ['id_token' => 'token-google'])->assertOk();

        Queue::assertPushed(SendWelcomeEmail::class,
            fn (SendWelcomeEmail $job) => $job->email === 'google-bienvenue@example.ci' && $job->nom === 'Koffi Google');
    }

    public function test_template_bienvenue_sans_secret_et_echappe(): void
    {
        $html = view('emails.bienvenue', ['nom' => '<script>alert(1)</script>'])->render();

        $this->assertStringContainsString('Bienvenue', $html);
        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringContainsString('&lt;script&gt;', $html);
        $this->assertStringNotContainsString('password', $html);
        $this->assertStringContainsString('http://localhost:5199', $html);
    }

    public function test_job_envoie_a_la_bonne_adresse(): void
    {
        config(['brevo.api_key' => 'test-key']);
        Http::fake(['api.brevo.com/*' => Http::response([], 201)]);

        (new SendWelcomeEmail('awa@example.ci', 'Awa'))->handle();

        Http::assertSent(fn ($request) => $request->data()['to'][0]['email'] === 'awa@example.ci'
            && $request->data()['subject'] === 'Bienvenue sur Djassa Online'
            && str_contains($request->data()['htmlContent'], 'Awa'));
    }
}
