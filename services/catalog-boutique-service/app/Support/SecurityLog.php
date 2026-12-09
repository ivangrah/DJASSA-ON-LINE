<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Facades\Log;

final class SecurityLog
{
    public const SCHEMA_VERSION = 1;
    public const MAX_LEN = 512;

    // Correspondance par sous-chaîne, insensible à la casse :
    // "token" couvre access_token, refresh_token ; "cookie" couvre set-cookie ; "secret" couvre webhook_secret.
    private const MASKED_KEYS = [
        'password', 'passwd', 'pin', 'token', 'authorization', 'cookie', 'secret',
        'card', 'otp', 'api_key', 'signature', 'pepper', 'credential', 'session',
        'jwt', 'private_key',
    ];

    /**
     * Point d'entrée unique. Ne lève jamais d'exception : un problème de log
     * ne doit pas faire échouer la requête.
     *
     * SecurityLog::event('login.failed', ['identifier_hash' => SecurityLog::hashIdentifier($email)]);
     */
    public static function event(string $event, array $context = [], string $level = 'info'): void
    {
        try {
            $request = request();
            $http    = $request->attributes->has('request_id') || ! app()->runningInConsole();
            $request = $http ? $request : null;

            $payload = [
                'schema_version' => self::SCHEMA_VERSION,
                'event'          => self::clean($event, 64),
                'service'        => self::clean((string) config('security.service_name', config('app.name')), 64),
                'request_id'     => $request?->attributes->get('request_id'),
                'ip'             => $request?->ip(),
                'user_id'        => $request?->user()?->getAuthIdentifier(),
                'method'         => $request?->method(),
                // path() n'inclut jamais la query string
                'route'          => $request ? self::clean($request->route()?->getName() ?? $request->path()) : null,
                'user_agent'     => $request ? self::clean((string) $request->userAgent()) : null,
                'data'           => self::sanitize($context),
            ];

            if (config('logging.channels.security') !== null) {
                Log::channel('security')->log($level, $payload['event'], $payload);
            } else {
                // Repli : canal non configuré dans ce service
                Log::log($level, '[security] ' . $payload['event'], $payload);
            }
        } catch (\Throwable $e) {
            error_log('SecurityLog failure: ' . get_class($e));
        }
    }

    /** Hachage HMAC avec pepper (jamais de SHA-256 nu sur un e-mail). */
    public static function hashIdentifier(?string $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        $pepper = (string) config('security.log_pepper');
        if ($pepper === '') {
            return '[no-pepper]'; // fail-closed : on ne logge pas un hash faible
        }

        return substr(hash_hmac('sha256', mb_strtolower(trim($value)), $pepper), 0, 32);
    }

    /** Supprime les caractères de contrôle (dont \n \r) et borne la longueur. */
    public static function clean(?string $value, int $max = self::MAX_LEN): string
    {
        $value = mb_scrub((string) $value);
        $value = preg_replace('/[\x00-\x1F\x7F\x{2028}\x{2029}]+/u', ' ', $value) ?? '';

        return mb_substr($value, 0, $max);
    }

    public static function sanitize(array $data, int $depth = 0): array
    {
        $out = [];

        foreach (array_slice($data, 0, 20, true) as $key => $value) {
            $key = self::clean((string) $key, 64);

            if (self::isMasked($key)) {
                $out[$key] = '[masked]';
            } elseif (is_array($value)) {
                $out[$key] = $depth >= 2 ? '[nested]' : self::sanitize($value, $depth + 1);
            } elseif (is_int($value) || is_float($value) || is_bool($value) || $value === null) {
                $out[$key] = $value;
            } elseif (is_string($value)) {
                $out[$key] = self::clean($value);
            } else {
                $out[$key] = '[unsupported]';
            }
        }

        return $out;
    }

    public static function isMasked(string $key): bool
    {
        $key = mb_strtolower($key);

        foreach (self::MASKED_KEYS as $masked) {
            if (str_contains($key, $masked)) {
                return true;
            }
        }

        return false;
    }
}
