<?php

declare(strict_types=1);
/**
 * Routes de l'espace livreur (V1.3) — déclaration alignée sur
 * `php artisan route:list --path=livreur` du service auth (18 routes).
 * Le gateway injecte X-User-Id / X-User-Role après validation JWT (auth_request) ;
 * le service Laravel re-vérifie le statut en base via le middleware `livreur`.
 */
return [
    ['verb' => 'GET',  'path' => '/api/v1/livreur/candidature', 'handler' => 'auth-subscription-service@CandidatureLivreurController@show'],
    ['verb' => 'POST', 'path' => '/api/v1/livreur/candidature', 'handler' => 'auth-subscription-service@CandidatureLivreurController@store'],
    ['verb' => 'GET',  'path' => '/api/v1/livreur/missions', 'handler' => 'auth-subscription-service@LivreurMissionController@index'],
    ['verb' => 'GET',  'path' => '/api/v1/livreur/missions/{id}', 'handler' => 'auth-subscription-service@LivreurMissionController@show'],
    ['verb' => 'POST', 'path' => '/api/v1/livreur/missions/{id}/accept', 'handler' => 'auth-subscription-service@LivreurMissionController@accepter'],
    ['verb' => 'POST', 'path' => '/api/v1/livreur/missions/{id}/refuse', 'handler' => 'auth-subscription-service@LivreurMissionController@refuser'],
    ['verb' => 'POST', 'path' => '/api/v1/livreur/missions/{id}/start', 'handler' => 'auth-subscription-service@LivreurMissionController@demarrer'],
    ['verb' => 'POST', 'path' => '/api/v1/livreur/missions/{id}/echec', 'handler' => 'auth-subscription-service@LivreurMissionController@signalerEchec'],
    ['verb' => 'POST', 'path' => '/api/v1/livreur/missions/{id}/reprise', 'handler' => 'auth-subscription-service@LivreurMissionController@reprendre'],
    ['verb' => 'POST', 'path' => '/api/v1/livreur/missions/{id}/livree', 'handler' => 'auth-subscription-service@LivreurMissionController@marquerLivree'],
    ['verb' => 'GET',  'path' => '/api/v1/admin/livreur/candidatures', 'handler' => 'auth-subscription-service@AdminCandidatureLivreurController@index'],
    ['verb' => 'GET',  'path' => '/api/v1/admin/livreur/candidatures/{id}', 'handler' => 'auth-subscription-service@AdminCandidatureLivreurController@show'],
    ['verb' => 'POST', 'path' => '/api/v1/admin/livreur/candidatures/{id}/approve', 'handler' => 'auth-subscription-service@AdminCandidatureLivreurController@approve'],
    ['verb' => 'POST', 'path' => '/api/v1/admin/livreur/candidatures/{id}/reject', 'handler' => 'auth-subscription-service@AdminCandidatureLivreurController@reject'],
    ['verb' => 'POST', 'path' => '/api/v1/admin/livreur/candidatures/{id}/suspend', 'handler' => 'auth-subscription-service@AdminCandidatureLivreurController@suspend'],
    ['verb' => 'POST', 'path' => '/api/v1/admin/livreur/candidatures/{id}/reactivate', 'handler' => 'auth-subscription-service@AdminCandidatureLivreurController@reactivate'],
    ['verb' => 'GET',  'path' => '/api/v1/admin/livreur/candidatures/{id}/historique', 'handler' => 'auth-subscription-service@AdminCandidatureLivreurController@historique'],
    ['verb' => 'POST', 'path' => '/api/v1/admin/livreur/missions', 'handler' => 'auth-subscription-service@AdminLivreurMissionController@store'],
];
