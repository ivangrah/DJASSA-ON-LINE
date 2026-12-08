<?php
namespace Tests\Support;
use App\Services\RedisQueue;
/**
 * File Redis réelle sur une clé de test isolée (jamais la file de production),
 * avec accès bas niveau pour prouver processing / requeue / ACK.
 */
class InspectableRedisQueue extends RedisQueue
{
    public function __construct(string $host, int $port, private readonly string $name)
    {
        parent::__construct($host, $port, $name);
    }
    public function raw(array $args): mixed { return $this->command($args); }
    public function processingCount(): int { return (int) $this->raw(['LLEN', $this->name.':processing']); }
    public function cleanup(): void { $this->raw(['DEL', $this->name, $this->name.':processing']); }
}
