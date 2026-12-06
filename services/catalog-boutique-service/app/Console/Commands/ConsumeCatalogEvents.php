<?php

namespace App\Console\Commands;

use App\Services\RedisEventConsumer;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Consommateur d'événements du catalogue (pattern *-consume-events des
 * autres services). Le catalogue est principalement producteur
 * (article.created, souhait.created ; le matching FR-22 est synchrone dans
 * ProductController) : ce consommateur maintient un checkpoint de lecture
 * du stream et journalise les événements du domaine sans aucune écriture
 * en base — aucun double traitement possible avec le matching synchrone.
 */
class ConsumeCatalogEvents extends Command
{
    protected $signature = 'catalog:consume-events {--once : Traiter un lot puis quitter}';

    protected $description = 'Consomme les événements du stream et maintient le checkpoint de lecture catalogue';

    public function __construct(private readonly RedisEventConsumer $consumer)
    {
        parent::__construct();
    }

    public function handle(): int
    {
        do {
            $lastId = (string) Cache::get('djassa.catalog.events.last_id', '0-0');
            $events = $this->consumer->read($lastId);
            foreach ($events as $entry) {
                $this->handleEvent(
                    (string) ($entry['fields']['event'] ?? ''),
                    json_decode($entry['fields']['payload'] ?? '{}', true) ?: []
                );
                $lastId = $entry['id'];
            }
            if ($events !== []) {
                Cache::put('djassa.catalog.events.last_id', $lastId, now()->addDay());
            }
            if ($this->option('once')) {
                return self::SUCCESS;
            }
            sleep(1);
        } while (true);
    }

    /** Testable sans Redis. Aucune écriture : checkpoint + journal seulement. */
    public function handleEvent(string $event, array $payload): void
    {
        if ($event !== 'article.created' && $event !== 'souhait.created') {
            return;
        }

        Log::info('[Catalog] Événement consommé (checkpoint)', [
            'event' => $event,
            'article_id' => $payload['article_id'] ?? null,
            'reference' => $payload['reference'] ?? null,
        ]);
    }
}
