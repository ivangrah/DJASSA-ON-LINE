<?php

namespace Tests\Support;

use App\Services\BrevoNotificationService;

/**
 * Notifications simulées : compte les envois sans aucun appel réseau.
 * Le PIN reçu n'est ni stocké ni exposé.
 */
class FakeBrevoNotificationService extends BrevoNotificationService
{
    public int $pinEmails = 0;

    /** @var array<int, array{role: string, motif: string, montant: float}> */
    public array $litiges = [];

    public function pinEscrowEmail(object $acheteur, string $pin, float $montant, string $articleTitre): bool
    {
        $this->pinEmails++;

        return true;
    }

    public function litigeOuvertEmail(object $utilisateur, string $role, string $motif, float $montant): bool
    {
        $this->litiges[] = ['role' => $role, 'motif' => $motif, 'montant' => $montant];

        return true;
    }
}
