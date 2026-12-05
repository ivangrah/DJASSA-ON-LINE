<?php

declare(strict_types=1);
/**
 * Routes strictement de l'espace livreur (V1.3).
 * Le gateway injecte X-User-Id / X-User-Role après validation JWT (auth_request) ;
 * le service Laravel re-vérifie le statut en base via le middleware `livreur`.
 */
return [
    ['verb' => 'GET',  'path' => '/api/v1/livreur/candidature', 'handler' => 'auth-subscription-service@showCandidature'],
    ['verb' => 'POST', 'path' => '/api/v1/livreur/candidature', 'handler' => 'auth-subscription-service@storeCandidature'],
];
