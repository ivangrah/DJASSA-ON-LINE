<?php
namespace Tests\Feature;

use App\Models\AdminCampaign;
use App\Models\Notification;
use App\Services\BrevoService;
use App\Services\RedisQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Support\InspectableRedisQueue;
use Tests\TestCase;

class AdminCampaignTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): static
    {
        return $this->withGatewayIdentity('11111111-1111-4111-8111-111111111111', 'admin')->withHeaders(['Accept' => 'application/json']);
    }

    private function campagne(array $attrs = []): AdminCampaign
    {
        return AdminCampaign::create(array_merge([
            'id' => (string) Str::uuid(),
            'titre' => 'Campagne',
            'message' => 'Bonjour',
            'audience' => 'user',
            'target_user_id' => self::USER,
            'priorite' => 'info',
            'send_email' => true,
            'destinataires_count' => 2,
            'statut' => 'queued',
        ], $attrs));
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

    /** File Redis simulée en mémoire, isolée sur une clé de test unique. */
    private function fileInstrumentee(): InspectableRedisQueue
    {
        $file = new InspectableRedisQueue('djassa:test:notifications:'.Str::uuid());
        $this->app->instance(RedisQueue::class, $file);

        return $file;
    }

    private function brevoOk(): void
    {
        config(['services.brevo.api_key' => 'test-key']);
        Http::fake(['api.brevo.com/*' => Http::response([], 201)]);
    }

    public function test_acces_refuse_sans_role_admin(): void
    {
        $this->withGatewayIdentity('11111111-1111-4111-8111-111111111111', 'particulier')->withHeaders(['Accept' => 'application/json'])
            ->postJson('/api/v1/admin/notifications/broadcast', [
                'audience' => 'all', 'titre' => 'X', 'corps' => 'Y',
            ])->assertStatus(403);
    }

    public function test_campagne_mise_en_file(): void
    {
        Http::fake([
            '*/internal/auth/users/count*' => Http::response(['count' => 1]),
            '*/internal/auth/users/emails*' => Http::response([
                'data' => [['id' => self::USER, 'email' => 'membre@example.test']],
                'meta' => ['current_page' => 1, 'last_page' => 1, 'total' => 1],
            ]),
        ]);
        $this->admin()
            ->postJson('/api/v1/admin/notifications/broadcast', [
                'audience' => 'all', 'titre' => 'Campagne', 'corps' => 'Bonjour à tous', 'email' => false,
                'confirm_mass' => true,
            ])->assertStatus(202)->assertJsonPath('queued', true);
    }

    public function test_campagne_cree_des_notifications_in_app_pour_les_destinataires(): void
    {
        $id1 = (string) Str::uuid();
        $id2 = (string) Str::uuid();
        Http::fake([
            '*/internal/auth/users/count*' => Http::response(['count' => 2]),
            '*/internal/auth/users/emails*' => Http::response([
                'data' => [['id' => $id1, 'email' => 'a@example.test'], ['id' => $id2, 'email' => 'b@example.test']],
                'meta' => ['current_page' => 1, 'last_page' => 1, 'total' => 2],
            ]),
        ]);

        $this->admin()
            ->postJson('/api/v1/admin/notifications/broadcast', [
                'audience' => 'all', 'titre' => 'Annonce admin', 'corps' => 'Contenu visible',
                'email' => false, 'confirm_mass' => true,
            ])->assertStatus(202)->assertJsonPath('notifications_in_app', 2);

        $this->assertSame(2, Notification::query()->where('type', 'admin.campaign')->count());
        $attendus = [$id1, $id2];
        sort($attendus);
        $this->assertSame($attendus, Notification::query()->pluck('user_id')->sort()->values()->all());

        // Le message admin est réellement visible par l'utilisateur.
        $this->withGatewayIdentity($id1)->getJson('/api/v1/notifications')
            ->assertOk()->assertJsonPath('data.0.titre', 'Annonce admin');
    }

    public function test_chemin_complet_campagne_broadcast_worker_brevo_et_compteurs(): void
    {
        $id1 = (string) Str::uuid();
        Http::fake([
            '*/internal/auth/users/count*' => Http::response(['count' => 1]),
            '*/internal/auth/users/emails*' => Http::response([
                'data' => [['id' => $id1, 'email' => 'client@example.test']],
                'meta' => ['current_page' => 1, 'last_page' => 1, 'total' => 1],
            ]),
            'api.brevo.com/*' => Http::response([], 201),
        ]);
        config(['services.brevo.api_key' => 'test-key']);

        $this->admin()
            ->postJson('/api/v1/admin/notifications/broadcast', [
                'audience' => 'vendeur_pro', 'titre' => 'T', 'corps' => 'C', 'email' => true,
            ])->assertStatus(202);

        $this->artisan('chat:work-notifications', ['--once' => true])->assertSuccessful();

        $campagne = AdminCampaign::query()->firstOrFail();
        $this->assertSame('sent', $campagne->statut);
        $this->assertSame(1, $campagne->sent_count);
        $this->assertSame(0, $campagne->failed_count);
        Http::assertSent(fn ($request) => str_contains($request->url(), 'api.brevo.com')
            && $request->data()['to'][0]['email'] === 'client@example.test');
    }

    public function test_payload_contient_l_adresse_reelle_jamais_le_booleen(): void
    {
        Http::fake([
            '*/internal/auth/users/count*' => Http::response(['count' => 1]),
            '*/internal/auth/users/*' => Http::response(['id' => self::USER, 'email' => 'alice@example.test', 'nom' => 'Alice']),
        ]);

        $this->admin()
            ->postJson('/api/v1/admin/notifications/broadcast', [
                'audience' => 'user', 'user_id' => self::USER,
                'titre' => 'Campagne', 'corps' => 'Bonjour', 'email' => true,
            ])->assertStatus(202)->assertJsonPath('queued', true);

        $this->assertCount(1, $this->queue->jobs);
        $payload = $this->queue->jobs[0]['payload'];
        $this->assertSame(['alice@example.test'], $payload['emails']);
        $this->assertIsString($payload['emails'][0]);
        $this->assertArrayNotHasKey('email', $payload);
        $this->assertDatabaseHas('admin_campaigns', ['statut' => 'queued', 'send_email' => true]);
    }

    public function test_segment_resolu_par_l_endpoint_interne_est_mis_en_file(): void
    {
        Http::fake([
            '*/internal/auth/users/count*' => Http::response(['count' => 2]),
            '*/internal/auth/users/emails*' => function ($request) {
                parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $q);
                $page = (int) ($q['page'] ?? 1);

                return Http::response([
                    'data' => [['id' => (string) Str::uuid(), 'email' => $page === 1 ? 'a@example.test' : 'b@example.test']],
                    'meta' => ['current_page' => $page, 'last_page' => 2, 'total' => 2],
                ]);
            },
        ]);

        $this->admin()
            ->postJson('/api/v1/admin/notifications/broadcast', [
                'audience' => 'all', 'titre' => 'T', 'corps' => 'C', 'email' => true, 'confirm_mass' => true,
            ])->assertStatus(202)->assertJsonPath('queued', true);

        $this->assertCount(1, $this->queue->jobs);
        $this->assertSame(['a@example.test', 'b@example.test'], $this->queue->jobs[0]['payload']['emails']);
        $this->assertDatabaseHas('admin_campaigns', ['statut' => 'queued']);
        Http::assertSent(fn ($request) => str_contains($request->url(), '/internal/auth/users/emails')
            && str_contains($request->url(), 'audience=all')
            && str_contains($request->url(), 'page=1'));
    }

    public function test_segment_vendeur_pro_interroge_le_bon_filtre(): void
    {
        Http::fake([
            '*/internal/auth/users/count*' => Http::response(['count' => 1]),
            '*/internal/auth/users/emails*' => Http::response([
                'data' => [['id' => (string) Str::uuid(), 'email' => 'pro@example.test']],
                'meta' => ['current_page' => 1, 'last_page' => 1, 'total' => 1],
            ]),
        ]);

        $this->admin()
            ->postJson('/api/v1/admin/notifications/broadcast', [
                'audience' => 'vendeur_pro', 'titre' => 'T', 'corps' => 'C', 'email' => true,
            ])->assertStatus(202)->assertJsonPath('queued', true);

        $this->assertSame(['pro@example.test'], $this->queue->jobs[0]['payload']['emails']);
        Http::assertSent(fn ($request) => str_contains($request->url(), '/internal/auth/users/emails')
            && str_contains($request->url(), 'audience=vendeur_pro'));
    }

    public function test_resolution_des_destinataires_indisponible_marque_failed_sans_rester_queued(): void
    {
        Http::fake([
            '*/internal/auth/users/count*' => Http::response(['count' => 3]),
            '*/internal/auth/users/emails*' => Http::response(['message' => 'indisponible'], 503),
        ]);

        $this->admin()
            ->postJson('/api/v1/admin/notifications/broadcast', [
                'audience' => 'all', 'titre' => 'T', 'corps' => 'C', 'email' => true, 'confirm_mass' => true,
            ])->assertStatus(422)->assertJsonPath('queued', false);

        $this->assertSame([], $this->queue->jobs);
        $campagne = AdminCampaign::query()->firstOrFail();
        $this->assertSame('failed', $campagne->statut);
        $this->assertNotNull($campagne->error_message);
        $this->assertDatabaseMissing('admin_campaigns', ['statut' => 'queued']);
    }

    public function test_worker_marque_sent_avec_compteurs(): void
    {
        $brevo = new class extends BrevoService {
            /** @var list<string> */
            public array $statuts = [];
            public function sendEmail(string $toEmail, string $toName, string $subject, string $html): bool
            {
                $this->statuts[] = (string) AdminCampaign::query()->value('statut');
                return true;
            }
        };
        $this->app->instance(BrevoService::class, $brevo);
        $campagne = $this->campagne();
        $this->jobCampagne($campagne, ['a@example.test', 'b@example.test']);

        $this->artisan('chat:work-notifications', ['--once' => true])->assertSuccessful();

        // Statut intermédiaire observé au moment de chaque envoi, puis final.
        $this->assertSame(['sending', 'sending'], $brevo->statuts);
        $campagne->refresh();
        $this->assertSame('sent', $campagne->statut);
        $this->assertSame(2, $campagne->sent_count);
        $this->assertSame(0, $campagne->failed_count);
    }

    public function test_echec_brevo_compte_failed_sans_bloquer_les_autres(): void
    {
        config(['services.brevo.api_key' => 'test-key']);
        Http::fake(function ($request) {
            $to = (string) ($request->data()['to'][0]['email'] ?? '');
            return str_contains($to, 'echec') ? Http::response(['message' => 'boom'], 500) : Http::response([], 201);
        });
        $campagne = $this->campagne();
        $this->jobCampagne($campagne, ['echec@example.test', 'ok@example.test']);

        $this->artisan('chat:work-notifications', ['--once' => true])->assertSuccessful();

        $campagne->refresh();
        $this->assertSame('partially_failed', $campagne->statut);
        $this->assertSame(1, $campagne->sent_count);
        $this->assertSame(1, $campagne->failed_count);
    }

    public function test_job_brevo_send_generique_n_envoie_que_des_adresses_chaines(): void
    {
        config(['services.brevo.api_key' => 'test-key']);
        Http::fake(['api.brevo.com/*' => Http::response([], 201)]);

        // Un booléen n'est jamais un destinataire : aucun envoi.
        $this->queue->push('brevo.send', ['email' => true, 'titre' => 'T', 'corps' => 'C']);
        $this->artisan('chat:work-notifications', ['--once' => true])->assertSuccessful();
        Http::assertNothingSent();

        // Une adresse réelle reste traitée comme avant.
        $this->queue->push('brevo.send', ['email' => 'client@example.test', 'titre' => 'T', 'corps' => 'C']);
        $this->artisan('chat:work-notifications', ['--once' => true])->assertSuccessful();
        Http::assertSent(fn ($request) => str_contains($request->url(), 'api.brevo.com')
            && $request->data()['to'][0]['email'] === 'client@example.test');
    }

    public function test_crash_du_worker_message_reste_en_processing_puis_requeue_et_traite(): void
    {
        $this->brevoOk();
        $file = $this->fileInstrumentee();
        try {
            $campagne = $this->campagne();
            $this->assertTrue($file->push('admin.campaign', [
                'campaign_id' => $campagne->id, 'titre' => 'T', 'corps' => 'C', 'emails' => ['x@example.test'],
            ]));

            $job = $file->pop(1);
            $this->assertNotNull($job);
            // Crash simulé : job retiré de la file mais pas ACK.
            $this->assertSame(1, $file->processingCount());
            $this->assertSame('queued', $campagne->refresh()->statut);

            $this->artisan('chat:work-notifications', ['--once' => true])->assertSuccessful();

            $this->assertSame(0, $file->processingCount());
            $campagne->refresh();
            $this->assertSame('sent', $campagne->statut);
            $this->assertSame(1, $campagne->sent_count);
        } finally {
            $file->cleanup();
        }
    }

    public function test_payload_json_invalide_est_ack_sans_crash_puis_job_suivant_traite(): void
    {
        $this->brevoOk();
        $file = $this->fileInstrumentee();
        try {
            $campagne = $this->campagne();
            $this->assertTrue($file->pushRaw('{"type":"admin.campaign","payload":'));

            $this->artisan('chat:work-notifications', ['--once' => true])->assertSuccessful();

            $this->assertSame(0, $file->processingCount());
            $this->assertSame('queued', $campagne->refresh()->statut);

            $this->assertTrue($file->push('admin.campaign', [
                'campaign_id' => $campagne->id, 'titre' => 'T', 'corps' => 'C', 'emails' => ['x@example.test'],
            ]));
            $this->artisan('chat:work-notifications', ['--once' => true])->assertSuccessful();

            $this->assertSame(0, $file->processingCount());
            $this->assertSame('sent', $campagne->refresh()->statut);
        } finally {
            $file->cleanup();
        }
    }
}
