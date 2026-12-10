<?php
return [
    'brevo' => [
        'api_key' => env('BREVO_API_KEY'),
        'sender_email' => env('BREVO_SENDER_EMAIL', 'no-reply@djassaonline.ci'),
        'sender_name' => env('BREVO_SENDER_NAME', 'Djassa Online'),
        'connect_timeout' => (int) env('BREVO_CONNECT_TIMEOUT', 3),
        'timeout' => (int) env('BREVO_TIMEOUT', 8),
    ],
    'internal' => [
        'signing_key' => env('DJASSA_INTERNAL_SIGNING_KEY'),
        'auth_url' => env('INTERNAL_AUTH_URL', 'http://auth-subscription-service:8080'),
        // Escrow : LECTURE SEULE depuis le support (statut d'une transaction).
        // Aucune écriture dans le séquestre depuis ce service : les fonds ne
        // sont libérés ou remboursés que par le workflow escrow.
        'escrow_url' => env('INTERNAL_ESCROW_URL', ''),
        // Timeouts stricts sur les API internes (règle 18).
        'connect_timeout' => (int) env('INTERNAL_CONNECT_TIMEOUT', 3),
        'timeout' => (int) env('INTERNAL_TIMEOUT', 8),
    ],
    'gateway_identity' => [
        'public_key' => env('DJASSA_GATEWAY_IDENTITY_VERIFY_PUBLIC_KEY'),
        'tolerance_seconds' => (int) env('DJASSA_GATEWAY_IDENTITY_TOLERANCE_SECONDS', 60),
    ],
    'redis' => [
        'host' => env('REDIS_HOST','127.0.0.1'), 'port' => (int) env('REDIS_PORT',6379),
        'stream' => env('REDIS_EVENTS_STREAM','djassa.events'),
        'queue' => env('REDIS_NOTIFICATION_QUEUE','djassa:notifications:jobs'),
    ],
];
