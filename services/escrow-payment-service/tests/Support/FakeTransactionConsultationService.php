<?php

namespace Tests\Support;

use App\Models\Transaction;
use App\Services\TransactionConsultationService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

/**
 * Consultation simulée : permet de provoquer une indisponibilité (timeout,
 * base coupée) sans casser réellement la connexion PostgreSQL des tests.
 */
class FakeTransactionConsultationService extends TransactionConsultationService
{
    public ?\Throwable $exception = null;

    public function lister(string $userId, string $role, array $filtres = [], int $parPage = 20): LengthAwarePaginator
    {
        if ($this->exception !== null) {
            throw $this->exception;
        }

        return parent::lister($userId, $role, $filtres, $parPage);
    }

    public function consulter(string $id): Transaction
    {
        if ($this->exception !== null) {
            throw $this->exception;
        }

        return parent::consulter($id);
    }
}
