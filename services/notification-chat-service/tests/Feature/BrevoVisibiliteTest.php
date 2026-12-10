<?php
namespace Tests\Feature;

use App\Models\AdminCampaign;
use App\Services\BrevoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Correctif visibilité Brevo absent : sans clé API, l'échec doit être
 * explicite (error_message campagne + warning), jamais silencieux.
 * File factice des tests (FakeRedisQueue), aucun réseau.
 */
class BrevoVisibiliteTest extends TestCase
{
    use RefreshDatabase;

    private function campagne(): AdminCampaign
    {
        return AdminCampaign::create([
            'id' => (string) Str::uuid(),
            'titre' => 'Campagne',
            'message' => 'Bonjour',
            'audience' => 'user',
            'target_user_id' => self::USER,
            'priorite' => 'info',
            'send_email' => true,
            'destinataires_count' => 2,
            'statut' => 'queued',
        ]);
    }

    private function jobCampagne(AdminCampaign $campagne, array $emails): void
    {
        $this->queue->push('admin.campaign', [
            'campaign_id' => $campagne->id,
            'titre' => $campagne->titre,
            'corps' => $campagne->message,
            'emails' => $emails,
        ]);
    }

    public function test_campagne_sans_cle_brevo_failed_avec_error_message_explicite(): void
    {
        config(['services.brevo.api_key' => '']);
        Log::spy();
        $campagne = $this->campagne();
        $this->jobCampagne($campagne, ['a@example.test', 'b@example.test']);

        $this->artisan('chat:work-notifications', ['--once' => true])->assertSuccessful();

        $campagne->refresh();
        // terminer() ne met à jour que `statut` : l'error_message posé après
        // demarrer() doit donc survivre à la transition sent/failed.
        $this->assertSame('failed', $campagne->statut);
        $this->assertSame(0, (int) $campagne->sent_count);
        $this->assertSame(2, (int) $campagne->failed_count);
        $this->assertNotNull($campagne->error_message);
        $this->assertStringContainsString('Brevo non configuré', (string) $campagne->error_message);
        Http::assertNothingSent();

        // Visibilité logs : warning par email ignoré + warning campagne (id seul).
        Log::shouldHaveReceived('warning')
            ->withArgs(fn ($message) => $message === '[Brevo] non configuré, email ignoré')
            ->atLeast()->once();
        // Message campagne exact (le contexte ['campaign_id' => ...] seul est
        // dans le code ; le matcher multi-args du spy ne matche pas proprement ici).
        Log::shouldHaveReceived('warning')
            ->withArgs(fn ($message) => $message === '[Brevo] non configuré, campagne email ignorée')
            ->atLeast()->once();
    }

    public function test_campagne_avec_cle_factice_envoie_comme_avant(): void
    {
        config(['services.brevo.api_key' => 'test-key']);
        Http::fake(['api.brevo.com/*' => Http::response([], 201)]);
        $campagne = $this->campagne();
        $this->jobCampagne($campagne, ['a@example.test', 'b@example.test']);

        $this->artisan('chat:work-notifications', ['--once' => true])->assertSuccessful();

        $campagne->refresh();
        $this->assertSame('sent', $campagne->statut);
        $this->assertSame(2, (int) $campagne->sent_count);
        $this->assertSame(0, (int) $campagne->failed_count);
        $this->assertNull($campagne->error_message);
    }

    public function test_sms_non_configure_log_warning_sans_appel_reseau(): void
    {
        config(['services.brevo.api_key' => '']);
        Log::spy();

        $this->assertFalse(app(BrevoService::class)->sendSms('0600000000', 'Bonjour'));

        Http::assertNothingSent();
        // Le warning ne doit contenir ni le numéro ni la clé (aucun contexte).
        Log::shouldHaveReceived('warning')
            ->withArgs(fn ($message) => $message === '[Brevo] non configuré, SMS ignoré')
            ->atLeast()->once();
    }
}
