<?php

/**
 * Réinitialisation du mot de passe par OTP e-mail.
 *
 * Le code et le reset_token en clair n'existent que dans l'e-mail / la
 * réponse de vérification : la base ne garde que leurs HMAC-SHA256.
 */
return [
    // Durée de vie du code à 6 chiffres (usage unique).
    'ttl_minutes' => (int) env('PASSWORD_RESET_TTL_MINUTES', 15),

    // Nombre de codes faux avant invalidation de la demande.
    'max_attempts' => (int) env('PASSWORD_RESET_MAX_ATTEMPTS', 5),

    // Durée de vie du reset_token remis après vérification du code.
    'reset_token_ttl_minutes' => (int) env('PASSWORD_RESET_TOKEN_TTL_MINUTES', 10),
];
