<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Téléphone Côte d'Ivoire (Lot 4bis, règle figée audit) : numéro national
 * 0[1-9] + 8 chiffres (10 au total) ; formes acceptées nationale,
 * +225 ou 00225 suivis des mêmes 10 chiffres ; séparateurs espaces/
 * points/tirets tolérés et retirés. Stockage normalisé : +225 suivi des
 * 10 chiffres (commençant par 0) — forme unique, stable à la resoumission.
 * Dupliquée par service (pas de package partagé), identique à celle
 * d'auth-subscription-service.
 */
class TelephoneIvoirien implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || self::normaliser($value) === null) {
            $fail('Le numéro de téléphone doit être un numéro ivoirien valide (+225 suivi de 10 chiffres, ou 0 suivi de 9 chiffres).');
        }
    }

    /** Retourne le numéro normalisé +225XXXXXXXXXX, ou null si non conforme. */
    public static function normaliser(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $nettoye = preg_replace('/[\s.\-]/', '', trim($value)) ?? '';
        if (preg_match('/^(?:\+225|00225)(0[1-9]\d{8})$/', $nettoye, $m) === 1
            || preg_match('/^(0[1-9]\d{8})$/', $nettoye, $m) === 1) {
            return '+225'.$m[1];
        }

        return null;
    }
}
