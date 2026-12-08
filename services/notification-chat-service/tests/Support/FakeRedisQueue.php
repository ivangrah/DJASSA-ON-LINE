<?php
namespace Tests\Support;
use App\Services\QueueJob;
use App\Services\RedisQueue;
class FakeRedisQueue extends RedisQueue
{
    public array $jobs = [];
    public array $acked = [];
    public function __construct() { parent::__construct('127.0.0.1',6379,'test'); }
    public function push(string $type, array $payload): bool
    { $this->jobs[] = ['type'=>$type,'payload'=>$payload]; return true; }
    public function pop(int $timeout = 1): ?QueueJob
    {
        $data = array_shift($this->jobs);
        return $data === null ? null : new QueueJob((string) json_encode($data, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES), $data);
    }
    public function ack(QueueJob $job): void { $this->acked[] = $job->data; }
    /** Aucun accès réseau dans les tests : pas de liste processing réelle. */
    public function requeueProcessing(): int { return 0; }
}
