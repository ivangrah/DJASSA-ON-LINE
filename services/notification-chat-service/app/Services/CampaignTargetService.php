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

        if (in_array($audience, ['all', 'vendeur_pro', 'particulier'], true)) {
            return $this->emailsDuSegment($audience);
        }

        if ($audience !== 'user' || $target === '') {
            return ['emails' => [], 'error' => 'Audience invalide.'];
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

    /**
     * Énumère les adresses d'un segment via l'endpoint interne auth paginé
     * (50 par page). Seules les adresses valides et dédoublonnées sont gardées.
     *
     * @return array{emails: list<string>, error: ?string}
     */
    private function emailsDuSegment(string $audience): array
    {
        $emails = [];
        $page = 1;
        $last = 1;
        do {
            $res = $this->call('GET', '/internal/auth/users/emails', ['audience' => $audience, 'page' => $page]);
            if ($res === null || ! $res->successful()) {
                return ['emails' => [], 'error' => 'Résolution des destinataires indisponible.'];
            }
            foreach ((array) ($res->json('data') ?? []) as $utilisateur) {
                $email = is_array($utilisateur) ? ($utilisateur['email'] ?? null) : null;
                if (is_string($email) && filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    $emails[$email] = true; // dédoublonne sans exposer d'autres champs
                }
            }
            $last = max(1, (int) ($res->json('meta.last_page') ?? 1));
            $page++;
        } while ($page <= $last && $page <= 1000);

        $emails = array_keys($emails);

        return ['emails' => $emails, 'error' => $emails === [] ? 'Aucun destinataire actif pour ce segment.' : null];
    }

    /** Récupère UNIQUEMENT l'adresse e-mail d'un utilisateur (jamais plus de données). */
    private function emailDu(string $userId): ?string    {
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
