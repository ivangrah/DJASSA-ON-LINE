<?php

namespace App\Enums;

/** Statuts métier d'une candidature livreur (distincts de users.statut). */
final class StatutCandidatureLivreur
{
    public const PENDING = 'pending';
    public const APPROVED = 'approved';
    public const REJECTED = 'rejected';
    public const SUSPENDED = 'suspended';

    public const ALL = [self::PENDING, self::APPROVED, self::REJECTED, self::SUSPENDED];

    public const ACTIFS = [self::PENDING, self::APPROVED, self::SUSPENDED];
}
