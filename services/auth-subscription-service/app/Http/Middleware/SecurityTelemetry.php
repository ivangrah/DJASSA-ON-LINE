<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\SecurityLog;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Response;

/**
 * 1) Attribue / propage un request_id (X-Request-Id).
 * 2) Détecte des motifs suspects (journalise seulement, ne bloque pas : le bannissement reste à fail2ban).
 * 3) Journalise les réponses 401 / 403 / 429.
 */
final class SecurityTelemetry
{
    private const MAX_CANDIDATES = 50;

    private const SUSPICIOUS = [
        'path_traversal' => '#(\.\./|\.\.\\\\|%2e%2e)#i',
        'sql_injection'  => '#(union\s+select|sleep\s*\(|or\s+1\s*=\s*1)#i',
        'xss'            => '#(<script|javascript:|<svg(?=[\s>/]|$)|<iframe(?=[\s>/]|$)|<math(?=[\s>/]|$)|<body(?=[\s>/]|$)|\bon\w+\s*=)#i',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $id = $this->resolveRequestId($request);
        $request->attributes->set('request_id', $id);

        $this->detectSuspicious($request);

        $response = $next($request);
        $response->headers->set('X-Request-Id', $id);

        $event = match ($response->getStatusCode()) {
            401     => 'auth.unauthorized',
            403     => 'access.denied',
            429     => 'rate_limit.hit',
            default => null,
        };

        if ($event !== null) {
            SecurityLog::event($event, ['status' => $response->getStatusCode()], 'warning');
        }

        return $response;
    }

    /** Un X-Request-Id entrant n'est accepté que d'un appelant direct listé (défaut : aucun). */
    private function resolveRequestId(Request $request): string
    {
        $incoming = (string) $request->headers->get('X-Request-Id', '');

        if (Str::isUuid($incoming) && $this->fromTrustedPeer($request)) {
            return $incoming;
        }

        return (string) Str::uuid();
    }

    private function fromTrustedPeer(Request $request): bool
    {
        $sources = (array) config('security.trusted_request_id_sources', []);
        // REMOTE_ADDR = appelant direct, volontairement pas $request->ip() (sensible à trustProxies)
        $peer = (string) $request->server->get('REMOTE_ADDR', '');

        return $sources !== [] && $peer !== '' && IpUtils::checkIp($peer, $sources);
    }

    private function detectSuspicious(Request $request): void
    {
        foreach ($this->candidates($request) as [$source, $value]) {
            foreach (self::SUSPICIOUS as $category => $pattern) {
                if (preg_match($pattern, $value, $m) === 1) {
                    // On ne journalise que le fragment qui a matché, jamais la valeur entière
                    // (elle pourrait contenir un token ou un identifiant).
                    SecurityLog::event('input.suspicious', [
                        'category' => $category,
                        'source'   => $source,
                        'match'    => $m[0],
                    ], 'warning');

                    return; // un seul événement par requête
                }
            }
        }
    }

    /** @return array<int, array{0: string, 1: string}> chemin + paramètres non sensibles, jamais la query brute */
    private function candidates(Request $request): array
    {
        $out = [['path', rawurldecode($request->getPathInfo())]];

        $this->collect($request->query->all(), 'query', $out);
        $this->collect($request->request->all(), 'input', $out);

        return $out;
    }

    private function collect(array $data, string $prefix, array &$out, int $depth = 0): void
    {
        foreach ($data as $key => $value) {
            if (count($out) >= self::MAX_CANDIDATES) {
                return;
            }

            $key = (string) $key;
            if (SecurityLog::isMasked($key)) {
                continue;
            }

            $label = $prefix . '.' . SecurityLog::clean($key, 40);

            if (is_array($value)) {
                if ($depth < 3) {
                    $this->collect($value, $label, $out, $depth + 1);
                }
            } elseif (is_string($value)) {
                $out[] = [$label, mb_substr($value, 0, 2048)];
            }
        }
    }
}
