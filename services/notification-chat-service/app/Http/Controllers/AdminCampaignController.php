<?php
namespace App\Http\Controllers;

use App\Models\AdminCampaign;
use App\Services\CampaignTargetService;
use App\Services\RedisQueue;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/** Centre de notifications & campagnes email (admin) — file Redis asynchrone. */
class AdminCampaignController extends Controller
{
    public function __construct(private readonly RedisQueue $queue, private readonly CampaignTargetService $targets) {}

    /** Historique paginé des campagnes admin. */
    public function index(Request $request): JsonResponse
    {
        abort_unless((string) $request->header('X-User-Role', '') === 'admin', 403);
        $page = AdminCampaign::query()
            ->select(['id','titre','message','audience','target_user_id','priorite','send_email','destinataires_count','sent_count','failed_count','statut','error_message','created_at'])
            ->latest()->paginate(20);
        return response()->json(['data' => $page->items(), 'meta' => [
            'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total(),
        ]]);
    }

    /** Estime le nombre de destinataires avant envoi. */
    public function estimate(Request $request): JsonResponse
    {
        abort_unless((string) $request->header('X-User-Role', '') === 'admin', 403);
        $data = $request->validate([
            'audience' => ['required', 'in:all,vendeur_pro,particulier,user'],
            'user_id' => ['required_if:audience,user', 'nullable', 'string', 'max:255'],
        ]);
        $count = $this->targets->count($data['audience'], $data['user_id'] ?? null);
        return response()->json(['count' => $count]);
    }

    /** Envoi ciblé ou global via la file de jobs (règle 17) + persistance historique. */
    public function broadcast(Request $request): JsonResponse
    {
        abort_unless((string) $request->header('X-User-Role', '') === 'admin', 403);
        $data = $request->validate([
            'audience' => ['required', 'in:all,vendeur_pro,particulier,user'],
            'user_id' => ['required_if:audience,user', 'nullable', 'string', 'max:255'],
            'titre' => ['required', 'string', 'max:150'],
            'corps' => ['required', 'string', 'max:4000'],
            'email' => ['sometimes', 'boolean'],
            'priorite' => ['sometimes', 'in:info,warning,urgent'],
            'confirm_mass' => ['sometimes', 'boolean'],
        ]);

        $destinataires = $this->targets->count($data['audience'], $data['user_id'] ?? null);
        if ($data['audience'] === 'all' && !($data['confirm_mass'] ?? false)) {
            return response()->json([
                'message' => 'Confirmation requise pour un envoi à tous les utilisateurs.',
                'requires_confirmation' => true,
                'destinataires_count' => $destinataires,
            ], 422);
        }

        $campaign = AdminCampaign::create([
            'id' => (string) Str::uuid(),
            'titre' => $data['titre'],
            'message' => $data['corps'],
            'audience' => $data['audience'],
            'target_user_id' => $data['user_id'] ?? null,
            'priorite' => $data['priorite'] ?? 'info',
            'send_email' => (bool) ($data['email'] ?? false),
            'destinataires_count' => $destinataires,
            'statut' => 'queued',
            'requested_by' => (string) $request->header('X-User-Id', '') ?: null,
        ]);

        // Destinataires réels résolus côté serveur (jamais un booléen) : les
        // adresses alimentent l'e-mail, les ids la notification in-app.
        $resolution = $this->targets->recipients($campaign->audience, $campaign->target_user_id);
        $reels = $resolution['destinataires'];
        if ($reels === []) {
            $campaign->update([
                'statut' => 'failed',
                'error_message' => $resolution['error'] ?? 'Aucun destinataire résolu.',
            ]);

            return response()->json([
                'queued' => false,
                'message' => $campaign->error_message,
                'data' => $campaign,
            ], 422);
        }
        $emails = $campaign->send_email
            ? array_values(array_unique(array_column($reels, 'email')))
            : [];

        $queued = $this->queue->push('admin.campaign', [
            'campaign_id' => $campaign->id,
            'titre' => $campaign->titre,
            'corps' => $campaign->message,
            'priorite' => $campaign->priorite,
            'emails' => $emails,
            'requested_by' => $campaign->requested_by,
        ]);

        if (!$queued) {
            $campaign->update(['statut' => 'failed', 'error_message' => 'File Redis indisponible.']);
            return response()->json(['queued' => false, 'message' => 'File Redis indisponible.', 'data' => $campaign], 503);
        }

        // Le message admin doit aussi être visible dans l'application : une
        // notification in-app par destinataire identifié (l'e-mail seul ne
        // suffit pas). Jamais bloquant pour la campagne déjà mise en file.
        $userIds = array_values(array_unique(array_filter(array_column($reels, 'id'))));
        try {
            $this->creerNotificationsInApp($campaign, $userIds);
        } catch (\Throwable $e) {
            Log::error('[Campagnes] Notifications in-app non créées', [
                'campaign_id' => $campaign->id,
                'error' => $e->getMessage(),
            ]);
        }

        return response()->json([
            'queued' => true,
            'message' => 'Campagne mise en file d’attente.',
            'destinataires_count' => $destinataires,
            'notifications_in_app' => count($userIds),
            'data' => $campaign,
        ], 202);
    }

    /**
     * Notifications in-app lisibles via GET /api/v1/notifications, par lots
     * bornés (id en défaut base). source_reference = campagne pour la traçabilité.
     *
     * @param list<string> $userIds
     */
    private function creerNotificationsInApp(AdminCampaign $campaign, array $userIds): void
    {
        foreach (array_chunk($userIds, 500) as $chunk) {
            $maintenant = now();
            DB::table('notifications')->insert(array_map(fn (string $id): array => [
                'user_id' => $id,
                'type' => 'admin.campaign',
                'titre' => $campaign->titre,
                'corps' => $campaign->message,
                'canal' => 'in_app',
                'source_reference' => $campaign->id,
                'created_at' => $maintenant,
                'updated_at' => $maintenant,
            ], $chunk));
        }
    }
}
