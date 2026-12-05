<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Client des appels internes signés (D3) — réseau Docker privé + header HMAC.
 * Remplace les écritures directes dans les autres domaines (Phase 2, §4).
 */
class InternalApiClient
{
    public function __construct(
        private readonly string $baseUrl,
        private readonly ?string $signingKey,
    ) {
    }

    private function request(string $method, string $path, array $payload = []): array
    {
        if (empty($this->signingKey)) {
            throw new RuntimeException('DJASSA_INTERNAL_SIGNING_KEY manquante.');
        }

        $body = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $signature = hash_hmac("sha256", strtoupper($method)."\n/internal".$path."\n".$body, $this->signingKey);

        $response = Http::withHeaders([
            'Content-Type' => 'application/json',
            'X-Djassa-Signature' => $signature,
        ])->withBody($body, 'application/json')
            ->connectTimeout(3)
            ->timeout(8)
            ->{$method}(rtrim($this->baseUrl, '/').$path);

        if ($response->failed()) {
            // Le code HTTP est conservé : 422 = refus métier net (ex. solde
            // insuffisant), toute autre erreur = état inconnu à reprendre.
            throw new RuntimeException(
                (string) ($response->json('message') ?? "Appel interne $method $path échoué ({$response->status()})."),
                $response->status(),
            );
        }

        return $response->json() ?? [];
    }

    /** Auth : profil acheteur (e-mail, nom) pour l'e-mail PIN — jamais le PIN. */
    public function getUser(string $userId): array
    {
        return $this->request('get', '/auth/users/'.$userId);
    }

    /** Troc : détails d'une offre pour une soulte mixte. */
    public function getOffre(string $offreId): array
    {
        return $this->request('get', '/troc/offres/'.$offreId);
    }

    /** Catalogue : récupère prix et vendeur d'un article sans accéder à sa base. */
    public function getArticle(string $articleId): array
    {
        return $this->request('get', '/catalog/articles/'.$articleId);
    }

    /** Catalogue : statut d'un article après libération du séquestre. */
    public function setArticleStatut(string $articleId, string $statut): array
    {
        return $this->request('post', '/catalog/articles/'.$articleId.'/statut', ['statut' => $statut]);
    }

    /**
     * Auth : crédit wallet (libération ou compensation). Le montant part
     * toujours en centimes entiers ; avec clé d'idempotence, auth écrit
     * une seule écriture ledger même si la réponse se perd.
     */
    public function creditWallet(string $userId, float $montant, ?string $idempotencyKey = null, ?string $nature = null, ?string $transactionRef = null, ?string $sourceType = null, ?string $sourceId = null): array
    {
        return $this->request('post', '/auth/users/'.$userId.'/wallet/credit', array_filter([
            'montant_centimes' => $this->enCentimes($montant),
            'idempotency_key' => $idempotencyKey,
            'nature' => $nature,
            'transaction_ref' => $transactionRef,
            'source_type' => $sourceType,
            'source_id' => $sourceId,
        ], fn ($v) => $v !== null));
    }

    /**
     * Auth : débit wallet atomique avant payout. Retourne l'écriture
     * ledger (`ecriture_id`) ; lève RuntimeException code 422 si le solde
     * est insuffisant (refus net, aucun payout ne doit suivre).
     */
    public function debitWallet(string $userId, float $montant, string $idempotencyKey, ?string $transactionRef = null, ?string $sourceType = null, ?string $sourceId = null): array
    {
        return $this->request('post', '/auth/users/'.$userId.'/wallet/debit', array_filter([
            'montant_centimes' => $this->enCentimes($montant),
            'idempotency_key' => $idempotencyKey,
            'transaction_ref' => $transactionRef,
            'source_type' => $sourceType,
            'source_id' => $sourceId,
        ], fn ($v) => $v !== null));
    }

    /** Convertit un montant FCFA en centimes entiers (frontière API interne). */
    private function enCentimes(float $montant): int
    {
        return (int) round(round($montant, 2) * 100);
    }

    /** Troc : clôture d'une offre après troc mixte payé. */
    public function completeOffre(string $offreId): array
    {
        return $this->request('post', '/troc/offres/'.$offreId.'/complete');
    }
}
