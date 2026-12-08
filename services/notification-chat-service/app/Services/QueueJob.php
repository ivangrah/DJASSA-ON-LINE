<?php

namespace App\Services;

/**
 * Job retiré de la file Redis mais pas encore ACK.
 *
 * `raw` est la valeur exacte stockée dans la liste processing (nécessaire au
 * LREM d'acquittement) ; `data` est son décodage JSON.
 */
final class QueueJob
{
    public function __construct(public readonly string $raw, public readonly array $data) {}

    public function type(): string
    {
        return (string) ($this->data['type'] ?? '');
    }

    /** @return array<string,mixed> */
    public function payload(): array
    {
        $payload = $this->data['payload'] ?? null;

        return is_array($payload) ? $payload : [];
    }
}
