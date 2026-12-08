<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;

/** Résout les destinataires de campagne via auth-service interne (HMAC). */
class CampaignTargetService
{
    public function count(string $audience, ?string $userId): int
    {
        $path = '/internal/auth/users/count';
        $res = $this->call('GET', $path, array_filter(['audience' => $audience, 'user_id' => $userId]));
        if ($res !== null && $res->successful()) return (int) ($res->json('count') ?? 0);
        // fallback conservative
        return $audience === 'user' && $userId ? 1 : 0;
    }

    /**
     * Adresses e-mail réelles des destinataires (jamais un booléen).
     *
     * L'API interne auth n'expose aujourd'hui que le comptage par segment
     * (GET /internal/auth/users/count) et la fiche d'un utilisateur par id
     * (GET /internal/auth/users/{id}) : un segment large ne peut donc pas être
     * énuméré depuis ce service sans une route de liste côté auth. On ne devine
     * jamais une adresse : segment non énumérable => aucune adresse + erreur.
     *
     * @return array{emails: list<string>, error: ?string}
     */
    public function recipients(string $audience, ?string $userId): array
    {
        $target = trim((string) $userId);

        if ($audience !== 'user' || $target === '') {
            return ['emails' => [], 'error' => 'Segment non énumérable : l’API interne auth n’expose pas de liste d’utilisateurs (seul le comptage).'];
        }

        // Ciblage d'un utilisateur actif : le compteur applique le même filtre
        // de segment que la résolution (statut actif), donc 0 => on n'envoie rien.
        if ($this->count($audience, $target) === 0) {
            return ['emails' => [], 'error' => 'Aucun destinataire actif pour ce segment.'];
        }

        // user_id peut être un UUID ou directement une adresse e-mail (même
        // logique que countUsers) : une adresse valide est déjà l'adresse réelle.
        if (filter_var($target, FILTER_VALIDATE_EMAIL)) {
            return ['emails' => [$target], 'error' => null];
        }

        $email = $this->emailDu($target);

        return $email === null
            ? ['emails' => [], 'error' => 'Utilisateur introuvable ou sans adresse e-mail valide.']
            : ['emails' => [$email], 'error' => null];
    }

    /** Récupère UNIQUEMENT l'adresse e-mail d'un utilisateur (jamais plus de données). */
    private function emailDu(string $userId): ?string
    {
        $res = $this->call('GET', '/internal/auth/users/'.$userId);
        if ($res === null || ! $res->successful()) return null;
        $email = trim((string) ($res->json('email') ?? ''));

        return filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : null;
    }

    /** Appel interne signé HMAC (même contrat que les autres services). */
    private function call(string $method, string $path, array $query = []): mixed
    {
        $base = rtrim((string) config('services.internal.auth_url', 'http://auth-subscription-service:8080'), '/');
        $key = (string) config('services.internal.signing_key', '');
        $sig = hash_hmac('sha256', "{$method}\n{$path}\n", $key);
        try {
            return Http::withHeaders(['Accept' => 'application/json', 'X-Djassa-Signature' => $sig])
                ->connectTimeout(3)->timeout(8)->get($base.$path, $query);
        } catch (\Throwable) {
            return null;
        }
    }
}
