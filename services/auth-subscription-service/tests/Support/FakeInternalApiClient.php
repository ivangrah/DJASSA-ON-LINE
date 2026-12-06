<?php

namespace Tests\Support;

use App\Services\InternalApiClient;

class FakeInternalApiClient extends InternalApiClient
{
    public array $calls = [];
    public ?array $boutiqueResponse = null;
    public array $transactions = [];
    public ?\Throwable $transactionException = null;
    public array $remisesRequises = [];
    public array $remisesConfirmees = [];
    public ?\Throwable $remiseRequiseException = null;
    public ?\Throwable $remiseConfirmeeException = null;
    public array $checkouts = [];
    public ?\Throwable $checkoutException = null;

    public function checkoutAbonnement(string $userId, string $reference, float $montant): array
    {
        $this->calls[] = ['checkoutAbonnement', $userId, $reference, $montant];
        if ($this->checkoutException !== null) {
            throw $this->checkoutException;
        }
        $this->checkouts[] = ['user_id' => $userId, 'reference' => $reference, 'montant' => $montant];

        return ['payment_url' => 'http://fake/checkout', 'geniuspay_ref' => 'GP-FAKE-'.substr($reference, -6)];
    }

    public function __construct() { parent::__construct('http://internal', 'test'); }
    public function getBoutiqueByUser(string $userId): ?array { $this->calls[] = ['getBoutiqueByUser', $userId]; return $this->boutiqueResponse; }

    public function request(string $method, string $path, array $payload = []): array
    {
        $this->calls[] = [$method, $path, $payload];
        return ['payment_url' => 'http://fake/checkout', 'geniuspay_ref' => 'GP-FAKE-TEST', 'mock' => true];
    }

    public function getTransaction(string $id): array
    {
        $this->calls[] = ['getTransaction', $id];

        if ($this->transactionException !== null) {
            throw $this->transactionException;
        }

        return $this->transactions[$id] ?? [];
    }

    public function marquerRemiseRequise(string $transactionId): array
    {
        $this->calls[] = ['marquerRemiseRequise', $transactionId];

        if ($this->remiseRequiseException !== null) {
            throw $this->remiseRequiseException;
        }

        $this->remisesRequises[] = $transactionId;

        return ['remise_requise' => true];
    }

    public function confirmerRemise(string $transactionId): array
    {
        $this->calls[] = ['confirmerRemise', $transactionId];

        if ($this->remiseConfirmeeException !== null) {
            throw $this->remiseConfirmeeException;
        }

        $this->remisesConfirmees[] = $transactionId;

        return ['remise_confirmee' => true];
    }
}
