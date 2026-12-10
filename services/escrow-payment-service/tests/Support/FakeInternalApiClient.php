<?php

namespace Tests\Support;

use App\Services\InternalApiClient;

class FakeInternalApiClient extends InternalApiClient
{
    public array $calls = [];
    /** Soldes wallet simulés par utilisateur (registre unique côté auth). */
    public array $soldes = [];
    /** Opérations wallet déjà appliquées, par clé d'idempotence (anti double débit/crédit). */
    public array $operations = [];
    public array $article = ['id' => '11111111-1111-4111-8111-111111111111', 'utilisateur_id' => '22222222-2222-4222-8222-222222222222', 'prix_actuel' => 12000, 'statut' => 'published'];
    /** Profils simulés par id (sinon profil par défaut). */
    public array $users = [];
    public ?\Throwable $userException = null;
    /** Tarif livreur simulé (null = 404 tarif_introuvable côté auth). */
    public ?array $livreurTarif = null;
    public ?\Throwable $livreurTarifException = null;
    /** Désignation auto simulée (null = 422 aucun candidat côté auth). */
    public ?array $livreurDesigneAuto = null;
    public ?\Throwable $livreurDesigneAutoException = null;
    /** Appels designeLivreurAuto capturés : [commune_destination, commune_enlevement]. */
    public array $designeAutoAppels = [];
    /** Missions créées capturées : [transaction_ref, commune_enlevement, commune_destination, livreur_id]. */
    public array $missionsCreees = [];
    /** Mission livreur simulée par transaction (null = 404 par-transaction). */
    public ?array $missionParTransaction = null;
    public ?\Throwable $missionCreationException = null;
    public ?\Throwable $missionParTransactionException = null;

    public function __construct() { parent::__construct('http://internal', 'test'); }

    public function getArticle(string $articleId): array { $this->calls[] = ['getArticle', $articleId]; return $this->article + ['id' => $articleId]; }
    public function getLivreurTarif(string $livreurId, string $commune): ?array
    {
        $this->calls[] = ['getLivreurTarif', $livreurId, $commune];
        if ($this->livreurTarifException !== null) {
            throw $this->livreurTarifException;
        }

        return $this->livreurTarif;
    }
    public function designeLivreurAuto(string $communeDestination, ?string $communeEnlevement): ?array
    {
        $this->designeAutoAppels[] = ['commune_destination' => $communeDestination, 'commune_enlevement' => $communeEnlevement];
        if ($this->livreurDesigneAutoException !== null) {
            throw $this->livreurDesigneAutoException;
        }

        return $this->livreurDesigneAuto;
    }
    public function creerMissionLivraison(string $transactionRef, ?string $communeEnlevement, ?string $communeDestination, ?string $livreurId = null): array
    {
        // Tuple $calls inchangé (3 éléments) : ConversionCodMissionTest l'assume tel quel.
        $this->calls[] = ['creerMissionLivraison', $transactionRef, $communeEnlevement, $communeDestination];
        $this->missionsCreees[] = [$transactionRef, $communeEnlevement, $communeDestination, $livreurId];
        if ($this->missionCreationException !== null) {
            throw $this->missionCreationException;
        }

        return ['id' => 'mission-fake', 'statut' => 'en_attente', 'livreur_id' => null, 'mode_attribution' => 'systeme'];
    }
    public function getMissionParTransaction(string $transactionRef): ?array
    {
        $this->calls[] = ['getMissionParTransaction', $transactionRef];
        if ($this->missionParTransactionException !== null) {
            throw $this->missionParTransactionException;
        }

        return $this->missionParTransaction;
    }
    public function getUser(string $userId): array
    {
        $this->calls[] = ['getUser', $userId];
        if ($this->userException !== null) {
            throw $this->userException;
        }

        return $this->users[$userId] ?? ['id' => $userId, 'email' => 'acheteur@example.ci', 'nom' => 'Acheteur Test'];
    }
    public function setArticleStatut(string $articleId, string $statut): array { $this->calls[] = ['setArticleStatut', $articleId, $statut]; return ['ok' => true]; }
    /** Initialise le solde wallet simulé d'un utilisateur (crédit de libération déjà passé). */
    public function definirSolde(string $userId, float $montant): void { $this->soldes[$userId] = round($montant, 2); }

    public function creditWallet(string $userId, float $montant, ?string $idempotencyKey = null, ?string $nature = null, ?string $transactionRef = null, ?string $sourceType = null, ?string $sourceId = null): array
    {
        $this->calls[] = ['creditWallet', $userId, $montant];
        if ($idempotencyKey !== null && isset($this->operations[$idempotencyKey])) {
            return ['ok' => true, 'idempotent' => true, 'ecriture_id' => $this->operations[$idempotencyKey]['id'], 'solde_portefeuille' => $this->soldes[$userId] ?? 0.0];
        }
        $ecritureId = (string) \Illuminate\Support\Str::uuid();
        if ($idempotencyKey !== null) {
            $this->operations[$idempotencyKey] = ['id' => $ecritureId, 'type' => $nature ?? 'credit', 'user_id' => $userId, 'montant' => round($montant, 2)];
        }
        $this->soldes[$userId] = round(($this->soldes[$userId] ?? 0.0) + $montant, 2);

        return ['ok' => true, 'idempotent' => false, 'ecriture_id' => $ecritureId, 'solde_portefeuille' => $this->soldes[$userId]];
    }

    public function debitWallet(string $userId, float $montant, string $idempotencyKey, ?string $transactionRef = null, ?string $sourceType = null, ?string $sourceId = null): array
    {
        $this->calls[] = ['debitWallet', $userId, $montant, $idempotencyKey];
        if (isset($this->operations[$idempotencyKey])) {
            return ['ok' => true, 'idempotent' => true, 'ecriture_id' => $this->operations[$idempotencyKey]['id'], 'solde_portefeuille' => $this->soldes[$userId] ?? 0.0];
        }
        $solde = $this->soldes[$userId] ?? 0.0;
        if ($solde + 0.005 < $montant) {
            throw new \RuntimeException('Solde wallet insuffisant pour ce reversement.', 422);
        }
        $this->soldes[$userId] = round($solde - $montant, 2);
        $ecritureId = (string) \Illuminate\Support\Str::uuid();
        $this->operations[$idempotencyKey] = ['id' => $ecritureId, 'type' => 'debit', 'user_id' => $userId, 'montant' => round($montant, 2)];

        return ['ok' => true, 'idempotent' => false, 'ecriture_id' => $ecritureId, 'solde_portefeuille' => $this->soldes[$userId]];
    }
    public function completeOffre(string $offreId): array { $this->calls[] = ['completeOffre', $offreId]; return ['ok' => true]; }
    public function getOffre(string $offreId): array { return ['acheteur_id' => $offreId, 'vendeur_id' => '22222222-2222-4222-8222-222222222222', 'montant_soulte_fcfa' => 2000, 'article_cible_id' => '11111111-1111-4111-8111-111111111111']; }
}
