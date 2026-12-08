<?php
namespace Tests\Support;
use App\Services\RedisQueue;
/**
 * File Redis simulée EN MÉMOIRE (aucune connexion réseau) pour prouver les
 * mécanismes de fiabilité de RedisQueue (processing, ACK, requeue) même quand
 * Redis est absent (CI). Seules les commandes de listes utilisées sont émulees.
 */
class InspectableRedisQueue extends RedisQueue
{
    /** @var array<string, list<string>> */
    private array $lists = [];

    public function __construct(private readonly string $name)
    {
        parent::__construct('127.0.0.1', 1, $name);
    }

    protected function command(array $args): mixed
    {
        $cmd = strtoupper((string) array_shift($args));
        $key = (string) ($args[0] ?? '');

        return match ($cmd) {
            'LPUSH' => $this->lpush($key, array_map('strval', array_slice($args, 1))),
            'BRPOPLPUSH' => $this->rpoplpush($key, (string) ($args[1] ?? '')),
            'RPOPLPUSH' => $this->rpoplpush($key, (string) ($args[1] ?? '')),
            'LREM' => $this->lrem($key, (int) ($args[1] ?? 1), (string) ($args[2] ?? '')),
            'LLEN' => count($this->lists[$key] ?? []),
            'DEL' => $this->del($args),
            default => null,
        };
    }

    public function raw(array $args): mixed { return $this->command($args); }

    public function processingCount(): int { return count($this->lists[$this->name.':processing'] ?? []); }

    public function cleanup(): void { $this->lists = []; }

    /** @param list<string> $values */
    private function lpush(string $key, array $values): int
    {
        $this->lists[$key] ??= [];
        foreach ($values as $value) array_unshift($this->lists[$key], $value);
        return count($this->lists[$key]);
    }

    private function rpoplpush(string $source, string $destination): ?string
    {
        if (($this->lists[$source] ?? []) === []) return null;
        $value = array_pop($this->lists[$source]);
        $this->lists[$destination] ??= [];
        array_unshift($this->lists[$destination], $value);
        return $value;
    }

    private function lrem(string $key, int $count, string $value): int
    {
        $supprimes = 0;
        foreach ($this->lists[$key] ?? [] as $i => $element) {
            if ($element !== $value || ($count > 0 && $supprimes >= $count)) continue;
            unset($this->lists[$key][$i]);
            $supprimes++;
        }
        $this->lists[$key] = array_values($this->lists[$key] ?? []);
        return $supprimes;
    }

    /** @param list<string> $keys */
    private function del(array $keys): int
    {
        $supprimees = 0;
        foreach ($keys as $key) {
            if (isset($this->lists[$key])) { unset($this->lists[$key]); $supprimees++; }
        }
        return $supprimees;
    }
}
