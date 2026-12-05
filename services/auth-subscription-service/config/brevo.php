<?php

/**
 * Djassa Online — configuration Brevo propre au service Auth.
 *
 * Ces identifiants sont DISTINCTS de ceux du service escrow : le service Auth
 * n'envoie que des e-mails de vérification d'adresse (OTP) et réutilise ce
 * canal pour tout e-mail transactionnel de compte. Aucune logique OTP ni aucun
 * identifiant du service escrow n'est réutilisé ici.
 *
 * Secrets : variables d'environnement uniquement, jamais de valeur en dur.
 */

return [
    'api_key' => env('DJASSA_AUTH_BREVO_API_KEY'),
    'from_email' => env('DJASSA_AUTH_BREVO_FROM', 'no-reply@djassa.ci'),
    'from_name' => env('DJASSA_AUTH_BREVO_FROM_NAME', 'Djassa Online'),
    'connect_timeout' => (int) env('DJASSA_AUTH_BREVO_CONNECT_TIMEOUT', 3),
    'timeout' => (int) env('DJASSA_AUTH_BREVO_TIMEOUT', 8),

    // Pepper HMAC pour le hachage des codes OTP. Jamais journalisé, jamais
    // renvoyé au client, jamais stocké dans le dépôt.
    'otp_pepper' => env('OTP_PEPPER'),

    'otp' => [
        'length' => 6,
        'ttl_minutes' => 10,
        'max_attempts' => 5,
        'cooldown_seconds' => 60,
        'max_requests_per_hour' => 3,
    ],
];
