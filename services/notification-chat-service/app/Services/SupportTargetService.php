<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Résolution des coordonnées d'un demandeur via l'API interne auth (HMAC).
 *
 * Le service support NE POSSÈDE PAS la table users (règle Database-per-Service) :
 * il ne connaît que l'UUID injecté par le gateway. L'e-mail et le téléphone
 * servent à l'accusé de réception et à la notification — on ne les invente pas,
 * on les demande à la source (auth-subscription-service).
 *
 * Timeouts stricts (règle 18) : connect 3 s / read 8 s. Un échec de résolution
 * ne fait JAMAIS échouer la création d'un ticket : l'utilisateur reçoit un
 * accusé in-app, l'email partira si et quand l'adresse est retrouvable.
 */
class SupportTargetService
{
    /**
     * Coordonnées d'un utilisateur.
     *
     * @return array{id: ?string, nom: ?string, email: ?string, telephone: ?string, role: ?string}|null
     */
    public function utilisateur(string $userId): ?array
    {
        $userId = trim($userId);
        if ($userId === '') {
            return null;
        }

        $res = $this->call('GET', '/internal/auth/users/'.$userId);
        if ($res === null || ! $res->successful()) {
            Log::warning('[support] résolution utilisateur indisponible', ['user_id' => $userId]);

            return null;
        }

        $email = trim((string) ($res->json('email') ?? ''));
        $telephone = trim((string) ($res->json('telephone') ?? ''));

        return [
            'id' => (string) ($res->json('id') ?? $userId),
            'nom' => $this->texteOuNull($res->json('nom')),
            'email' => filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : null,
            'telephone' => $telephone !== '' ? $telephone : null,
            'role' => $this->texteOuNull($res->json('role')),
        ];
    }

    private function texteOuNull(mixed $valeur): ?string
    {
        $texte = trim((string) ($valeur ?? ''));

        return $texte !== '' ? $texte : null;
    }

    /** Appel interne signé HMAC (même contrat que CampaignTargetService). */
    private function call(string $method, string $path): mixed
    {
        $base = rtrim((string) config('services.internal.auth_url', 'http://auth-subscription-service:8080'), '/');
        $key = (string) config('services.internal.signing_key', '');
        if ($base === '' || $key === '') {
            return null;
        }

        $sig = hash_hmac('sha256', "{$method}\n{$path}\n", $key);
        try {
            return Http::withHeaders(['Accept' => 'application/json', 'X-Djassa-Signature' => $sig])
                ->connectTimeout((int) config('services.internal.connect_timeout', 3))
                ->timeout((int) config('services.internal.timeout', 8))
                ->get($base.$path);
        } catch (\Throwable $e) {
            Log::warning('[support] appel interne auth échoué', ['path' => $path, 'error' => $e->getMessage()]);

            return null;
        }
    }
}
