<?php

return [
    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
        'tokeninfo_url' => env('GOOGLE_TOKENINFO_URL', 'https://oauth2.googleapis.com/tokeninfo'),
        'connect_timeout' => (int) env('OAUTH_CONNECT_TIMEOUT', 3),
        'timeout' => (int) env('OAUTH_TIMEOUT', 8),
    ],
    'internal' => [
        'api_url' => env('DJASSA_INTERNAL_API_URL', 'http://api-gateway:8081/internal'),
        'signing_key' => env('DJASSA_INTERNAL_SIGNING_KEY'),
        'gateway_validate_secret' => env('DJASSA_GATEWAY_VALIDATE_SECRET'),
        'escrow_url' => env('ESCROW_INTERNAL_URL', 'http://escrow-payment-service:8080'),
    ],
    'auth_jwt' => [
        'secret' => env('AUTH_JWT_SECRET'),
    ],
    // Identité gateway signée (A2 Ed25519) : seule l'auth signe, avec la clé
    // privée confinée à ce service ; les autres services ne reçoivent que la publique.
    'gateway_identity' => [
        'private_key' => env('DJASSA_GATEWAY_IDENTITY_SIGNING_PRIVATE_KEY'),
        'public_key' => env('DJASSA_GATEWAY_IDENTITY_VERIFY_PUBLIC_KEY'),
        'tolerance_seconds' => (int) env('DJASSA_GATEWAY_IDENTITY_TOLERANCE_SECONDS', 60),
    ],
    // Seul e-mail autorisé aux dashboards admin (vide = rôle admin seul fait foi).
    'admin_dashboard_email' => env('ADMIN_DASHBOARD_EMAIL'),
    'admin_mfa' => [
        'encryption_key' => env('ADMIN_MFA_ENCRYPTION_KEY'),
        'hash_pepper' => env('ADMIN_MFA_HASH_PEPPER'),
        // Défaut true : la MFA admin reste exigée en production.
        // Mise à false réservée aux environnements de test locaux (.env ignoré).
        'required' => (bool) env('ADMIN_MFA_REQUIRED', true),
    ],
    'redis' => [
        'host' => env('REDIS_HOST', '127.0.0.1'),
        'port' => (int) env('REDIS_PORT', 6379),
        'stream' => env('REDIS_EVENTS_STREAM', 'djassa.events'),
    ],
];
