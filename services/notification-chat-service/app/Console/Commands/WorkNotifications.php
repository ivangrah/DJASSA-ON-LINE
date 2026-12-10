<?php

namespace App\Console\Commands;

use App\Models\AdminCampaign;
use App\Services\BrevoService;
use App\Services\QueueJob;
use App\Services\RedisQueue;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class WorkNotifications extends Command
{
    protected $signature = 'chat:work-notifications {--once : Traiter un job puis quitter}';

    protected $description = 'Traite la file de jobs Brevo (file fiable : processing + ACK)';

    public function __construct(private readonly RedisQueue $queue, private readonly BrevoService $brevo) { parent::__construct(); }

    public function handle(): int
    {
        // Jobs laissés en processing par un worker mort : à requeue avant de consommer.
        $requeued = $this->queue->requeueProcessing();
        if ($requeued > 0) $this->warn("{$requeued} job(s) en processing requeue(s) au démarrage.");

        do {
            $job = $this->queue->pop(2);
            if ($job === null) { if ($this->option('once')) return self::SUCCESS; continue; }
            try {
                $this->traiter($job);
            } catch (\Throwable $e) {
                Log::error('[notifications] job en échec', ['error' => $e->getMessage()]);
                $this->marquerEchec((string) ($job->payload()['campaign_id'] ?? ''));
            } finally {
                // ACK dans tous les cas : un job qui a levé est terminé (statut
                // failed persisté), jamais rejoué en boucle comme poison.
                $this->queue->ack($job);
            }
            if ($this->option('once')) return self::SUCCESS;
        } while (true);
    }

    private function traiter(QueueJob $job): void
    {
        $payload = $job->payload();
        $campaignId = (string) ($payload['campaign_id'] ?? '');

        if ($job->type() === 'admin.campaign' || $campaignId !== '') {
            $this->traiterCampagne($payload);
            return;
        }

        // Service client : accusé de réception et réponse de l'admin.
        if (str_starts_with($job->type(), 'support.ticket.')) {
            $this->traiterSupport($job->type(), $payload);
            return;
        }

        // Jobs génériques existants (événements chat) : une adresse/un numéro unique.
        // Seules des chaînes sont envoyées : jamais un booléen comme destinataire.
        $email = $payload['email'] ?? null;
        if (is_string($email) && $email !== '') {
            $this->brevo->sendEmail($email, 'Djassa Online', (string) ($payload['titre'] ?? 'Notification'), (string) ($payload['corps'] ?? ''));
        }
        $phone = $payload['phone'] ?? null;
        if (is_string($phone) && $phone !== '') {
            $this->brevo->sendSms($phone, (string) ($payload['corps'] ?? 'Notification Djassa'));
        }
    }

    /**
     * Service client — envoi de l'email au demandeur (accusé ou réponse).
     * L'email est un CANAL DE SORTIE : le suivi du ticket reste dans l'app.
     */
    private function traiterSupport(string $type, array $payload): void
    {
        $email = $payload['email'] ?? null;
        if (! is_string($email) || $email === '') {
            return;
        }

        $nom = (string) ($payload['nom'] ?? '');
        $sujet = (string) ($payload['sujet'] ?? 'Demande');
        $message = (string) ($payload['message'] ?? '');

        $titre = $type === 'support.ticket.reponse'
            ? 'Djassa Online — réponse du service client'
            : 'Djassa Online — votre demande a bien été reçue';

        $corps = $type === 'support.ticket.reponse'
            ? '<p>Bonjour '.e($nom).',</p><p>Le service client a répondu à votre demande « '.e($sujet).' » :</p><blockquote>'.nl2br(e($message)).'</blockquote><p>Vous pouvez suivre la conversation depuis votre espace Djassa Online.</p>'
            : '<p>Bonjour '.e($nom).',</p><p>Nous avons bien reçu votre demande « '.e($sujet).' ».</p><p>Notre équipe support vous répondra dans votre espace Djassa Online.</p>';

        $this->brevo->sendEmail($email, $nom !== '' ? $nom : 'Djassa Online', $titre, $corps);
    }

    /** @param array<string,mixed> $payload */
    private function traiterCampagne(array $payload): void
    {
        $campaignId = (string) ($payload['campaign_id'] ?? '');
        if ($campaignId === '') return;

        // Idempotent : campagne inconnue ou déjà terminée => rien à refaire.
        if ($this->demarrer($campaignId) === null) return;

        $titre = (string) ($payload['titre'] ?? 'Notification');
        $corps = (string) ($payload['corps'] ?? '');
        $emails = array_values(array_filter((array) ($payload['emails'] ?? []), 'is_string'));

        // Brevo non configuré : diagnostic explicite sur la campagne, conservé
        // par terminer() (qui ne met à jour que `statut`). La boucle ci-dessous
        // continue inchangée : les compteurs failed_count par email sont les mêmes.
        if ($emails !== [] && ! $this->brevo->isConfigured()) {
            AdminCampaign::query()->whereKey($campaignId)->update([
                'error_message' => 'Brevo non configuré : clé API absente côté serveur.',
            ]);
            Log::warning('[Brevo] non configuré, campagne email ignorée', ['campaign_id' => $campaignId]);
        }

        foreach ($emails as $email) {
            $envoye = $this->brevo->sendEmail($email, 'Djassa Online', $titre, $corps);
            DB::transaction(function () use ($campaignId, $envoye): void {
                AdminCampaign::query()->whereKey($campaignId)->lockForUpdate()->first()
                    ?->increment($envoye ? 'sent_count' : 'failed_count');
            });
        }

        $this->terminer($campaignId);
    }

    /** queued|sending -> sending ; null si campagne inconnue ou déjà finale. */
    private function demarrer(string $campaignId): ?AdminCampaign
    {
        return DB::transaction(function () use ($campaignId): ?AdminCampaign {
            $campaign = AdminCampaign::query()->lockForUpdate()->find($campaignId);
            if ($campaign === null || in_array($campaign->statut, ['sent', 'failed', 'partially_failed'], true)) return null;
            if ($campaign->statut === 'queued') $campaign->update(['statut' => 'sending']);

            return $campaign;
        });
    }

    /** Statut final selon les compteurs persistés : sent | failed | partially_failed. */
    private function terminer(string $campaignId): void
    {
        DB::transaction(function () use ($campaignId): void {
            $campaign = AdminCampaign::query()->lockForUpdate()->find($campaignId);
            if ($campaign === null || ! in_array($campaign->statut, ['queued', 'sending'], true)) return;
            $statut = $campaign->failed_count === 0
                ? 'sent'
                : ($campaign->sent_count === 0 ? 'failed' : 'partially_failed');
            $campaign->update(['statut' => $statut]);
        });
    }

    private function marquerEchec(string $campaignId): void
    {
        if ($campaignId === '') return;
        DB::transaction(function () use ($campaignId): void {
            $campaign = AdminCampaign::query()->lockForUpdate()->find($campaignId);
            if ($campaign === null || in_array($campaign->statut, ['sent', 'failed', 'partially_failed'], true)) return;
            $campaign->update(['statut' => 'failed', 'error_message' => 'Traitement interrompu : voir les logs du worker.']);
        });
    }
}
