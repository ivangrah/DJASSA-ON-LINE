<?php

declare(strict_types=1);

namespace Djassa\Models\Enums;

/** Statuts métier d'une candidature livreur (distincts de users.statut = actif|suspendu). */
enum StatutCandidatureLivreur: string
{
    case PENDING   = 'pending';
    case APPROVED  = 'approved';
    case REJECTED  = 'rejected';
    case SUSPENDED = 'suspended';

    public static function values(): array { return array_column(self::cases(), 'value'); }

    /** Une candidature est « active » tant qu'elle n'est ni rejetée ni suspendue. */
    public static function actifs(): array { return [self::PENDING->value, self::APPROVED->value, self::SUSPENDED->value]; }
}
