<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Endpoint interne signé d'e-mail de matching (FR-22/FR-29) : le destinataire
 * est résolu via le service auth, l'e-mail part via Brevo (faké), et toute
 * requête non signée est rejetée en 401.
 */
class SouhaitMatchInternalTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.brevo.api_key', 'cle-de-test-factice');

        Http::fake(function ($request) {
            if (str_contains($request->url(), '/auth/users/')) {
                return Http::response(['email' => 'acheteur@example.test', 'nom' => 'Acheteur Test'], 200);
            }
            if (str_contains($request->url(), 'api.brevo.com')) {
                return Http::response(['messageId' => 'fake'], 201);
            }

            return Http::response([], 404);
        });
    }

    private function appelSigne(array $payload): string
    {
        $body = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $signature = hash_hmac('sha256', "POST\n/internal/escrow/souhait-match-email\n".$body, (string) config('services.internal.signing_key'));

        return $this->call('POST', '/internal/escrow/souhait-match-email', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_DJASSA_SIGNATURE' => $signature,
        ], $body)->getContent();
    }

    public function test_email_de_matching_envoye_pour_utilisateur_signe(): void
    {
        $payload = [
            'user_id' => (string) Str::uuid(),
            'souhait_titre' => 'Vélo rouge',
            'article_titre' => 'Vélo rouge robuste',
            'article_url' => '/catalog/articles/00000000-0000-4000-8000-000000000000',
        ];

        $response = json_decode($this->appelSigne($payload), true);

        $this->assertTrue($response['sent'] ?? false);
        Http::assertSent(fn ($request) => str_contains($request->url(), 'api.brevo.com/v3/smtp/email'));
    }

    public function test_appel_non_signe_rejete_en_401(): void
    {
        $this->call('POST', '/internal/escrow/souhait-match-email', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
        ], json_encode([
            'user_id' => (string) Str::uuid(),
            'souhait_titre' => 'Vélo',
            'article_titre' => 'Vélo',
            'article_url' => '/catalog/articles/x',
        ]))->assertStatus(401);
    }
}
