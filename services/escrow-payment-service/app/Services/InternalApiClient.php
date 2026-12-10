<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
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

    private function request(string $method, string $path, array $payload = [], ?string $signedPath = null): array
    {
        if (empty($this->signingKey)) {
            throw new RuntimeException('DJASSA_INTERNAL_SIGNING_KEY manquante.');
        }

        $body = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        // Canonical de vérification côté destinataire : METHOD \n pathInfo
        // (sans query string) \n corps. $signedPath permet de signer le path
        // seul quand l'URL réelle porte une query (tarifs par commune).
        $signature = hash_hmac("sha256", strtoupper($method)."\n/internal".($signedPath ?? $path)."\n".$body, $this->signingKey);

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

    /**
     * Auth : tarif forfaitaire actif d'un livreur pour une commune
     * (GET /internal/auth/livreur-tarifs/{id}?commune=…, signature interne
     * existante sur le path seul, timeouts stricts du client).
     *
     * @return array{livreur_id?: string, commune?: string, montant_fcfa?: mixed}|null
     *         null si 404 tarif_introuvable ; toute autre erreur (timeout,
     *         5xx, signature) lève RuntimeException — jamais de tarif inventé.
     */
    public function getLivreurTarif(string $livreurId, string $commune): ?array
    {
        $path = '/auth/livreur-tarifs/'.rawurlencode($livreurId);

        try {
            return $this->request('get', $path.'?'.http_build_query(['commune' => $commune]), [], $path);
        } catch (RuntimeException $e) {
            if ($e->getCode() === 404) {
                return null;
            }
            throw $e;
        } catch (ConnectionException $e) {
            throw new RuntimeException('Service auth injoignable pour le tarif livreur.', 502, $e);
        }
    }

    /**
     * Auth : désignation auto lecture seule d'un livreur pour une destination
     * (POST /internal/livreur/designe-auto), AVANT création de la transaction.
     *
     * @return array{livreur_id: string, tarif_snapshot_fcfa: int}|null
     *         null si 422 aucun candidat ; toute autre erreur technique lève
     *         RuntimeException (code HTTP conservé, 502 sur timeout).
     */
    public function designeLivreurAuto(string $communeDestination, ?string $communeEnlevement): ?array
    {
        $payload = array_filter([
            'commune_destination' => $communeDestination,
            'commune_enlevement' => $communeEnlevement,
        ], fn ($v) => $v !== null);

        try {
            return $this->demballer($this->request('post', '/livreur/designe-auto', $payload));
        } catch (RuntimeException $e) {
            if ($e->getCode() === 422) {
                return null;
            }
            throw $e;
        } catch (ConnectionException $e) {
            throw new RuntimeException('Service auth injoignable pour la désignation livreur.', 502, $e);
        }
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

    /**
     * Auth : création système d'une mission livreur pour une transaction
     * escrow (POST /internal/livreur/missions, contrat figé Lot 3).
     * Best-effort côté appelant : toute erreur lève RuntimeException
     * (code HTTP conservé) ou RuntimeException 502 sur timeout.
     *
     * @return array<string, mixed> mission déballée ({id, statut, livreur_id, mode_attribution})
     */
    public function creerMissionLivraison(string $transactionRef, ?string $communeEnlevement, ?string $communeDestination, ?string $livreurId = null): array
    {
        $payload = array_filter([
            'transaction_ref' => $transactionRef,
            'commune_enlevement' => $communeEnlevement,
            'commune_destination' => $communeDestination,
            'livreur_id' => $livreurId,
        ], fn ($v) => $v !== null);

        try {
            return $this->demballer($this->request('post', '/livreur/missions', $payload));
        } catch (ConnectionException $e) {
            throw new RuntimeException('Service auth injoignable pour la création de mission.', 502, $e);
        }
    }

    /**
     * Auth : mission d'une transaction escrow
     * (GET /internal/livreur/missions/par-transaction/{ref}, contrat figé Lot 3).
     *
     * @return array<string, mixed>|null mission déballée, null si 404 ;
     *         toute autre erreur lève RuntimeException (502 sur timeout).
     */
    public function getMissionParTransaction(string $transactionRef): ?array
    {
        $path = '/livreur/missions/par-transaction/'.rawurlencode($transactionRef);

        try {
            return $this->demballer($this->request('get', $path));
        } catch (RuntimeException $e) {
            if ($e->getCode() === 404) {
                return null;
            }
            throw $e;
        } catch (ConnectionException $e) {
            throw new RuntimeException('Service auth injoignable pour la mission livreur.', 502, $e);
        }
    }

    /** Réponses internes auth : mission sous clé `data` ou à plat selon l'endpoint. */
    private function demballer(array $reponse): array
    {
        return isset($reponse['data']) && is_array($reponse['data']) ? $reponse['data'] : $reponse;
    }
}
