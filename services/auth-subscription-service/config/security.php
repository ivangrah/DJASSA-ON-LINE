<?php

return [
    // Nom du service qui écrit dans le log (gateway, auth, escrow, ...)
    'service_name' => env('SECURITY_SERVICE_NAME', env('APP_NAME', 'app')),

    // Secret de déploiement pour hacher les identifiants (e-mails). Distinct par environnement.
    'log_pepper' => env('SECURITY_LOG_PEPPER'),

    // IP / CIDR des appelants directs autorisés à imposer un X-Request-Id
    // (ex. sous-réseau de la gateway : "172.20.0.0/16"). Vide par défaut = on ne fait
    // confiance à personne, un nouvel UUID est toujours généré.
    'trusted_request_id_sources' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('SECURITY_TRUSTED_REQUEST_ID_SOURCES', ''))
    ))),
];
