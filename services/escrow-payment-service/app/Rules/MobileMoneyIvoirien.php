<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Numéro Mobile Money ivoirien : après suppression de l'indicatif (+225 /
 * 00225) et des séparateurs, 10 chiffres commençant par 0 avec un préfixe
 * mobile 01, 05 ou 07. Un numéro n'est jamais journalisé en clair.
 */
class MobileMoneyIvoirien implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || ! self::valide($value)) {
            $fail('Le numéro Mobile Money doit être un numéro ivoirien à 10 chiffres commençant par 0 (ex. 0700000000).');
        }
    }

    /** Retire l'indicatif ivoirien et tout caractère non numérique. */
    public static function normaliser(string $numero): string
    {
        $chiffres = preg_replace('/\D/', '', $numero) ?? '';

        if (str_starts_with($chiffres, '00225')) {
            $chiffres = substr($chiffres, 5);
        } elseif (str_starts_with($chiffres, '225') && strlen($chiffres) === 13) {
            $chiffres = substr($chiffres, 3);
        }

        return $chiffres;
    }

    /** Format ivoirien : 10 chiffres, commence par 0, préfixe mobile 01/05/07. */
    public static function valide(string $numero): bool
    {
        return preg_match('/^0[157][0-9]{8}$/', self::normaliser($numero)) === 1;
    }

    /** Masque un numéro pour les logs : seuls les 4 derniers chiffres restent lisibles. */
    public static function masquer(string $numero): string
    {
        return '****'.substr(self::normaliser($numero), -4);
    }
}
