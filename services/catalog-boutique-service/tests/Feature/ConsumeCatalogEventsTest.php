<?php

namespace Tests\Feature;

use App\Console\Commands\ConsumeCatalogEvents;
use App\Models\Article;
use App\Services\RedisEventConsumer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/**
 * Le consommateur catalogue maintient le checkpoint du stream sans aucune
 * écriture en base (le matching FR-22 est synchrone côté ProductController).
 */
class ConsumeCatalogEventsTest extends TestCase
{
    use RefreshDatabase;

    public function test_handle_event_necrit_rien_en_base(): void
    {
        $command = app(ConsumeCatalogEvents::class);

        $command->handleEvent('article.created', ['article_id' => '00000000-0000-4000-8000-000000000000']);
        $command->handleEvent('souhait.created', ['reference' => '00000000-0000-4000-8000-000000000001']);
        $command->handleEvent('evenement.inconnu', ['foo' => 'bar']);

        $this->assertSame(0, Article::count());
    }

    public function test_commande_once_traite_un_lot_puis_quitte(): void
    {
        $fake = new class extends RedisEventConsumer
        {
            public int $appels = 0;

            public function __construct()
            {
                parent::__construct('127.0.0.1', 6379, 'test');
            }

            public function read(string $lastId, int $count = 20): array
            {
                $this->appels++;

                return [[
                    'id' => '1234567890-0',
                    'fields' => [
                        'event' => 'article.created',
                        'payload' => json_encode(['article_id' => '00000000-0000-4000-8000-000000000000']),
                    ],
                ]];
            }
        };
        $this->app->instance(RedisEventConsumer::class, $fake);

        $this->assertSame(0, Artisan::call('catalog:consume-events --once'));
        $this->assertSame(1, $fake->appels);
    }
}
