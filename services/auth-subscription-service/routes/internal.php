<?php

use App\Http\Controllers\InternalController;
use Illuminate\Support\Facades\Route;

// Chargé depuis AppServiceProvider::boot() sans le préfixe « api ».
Route::get('/internal/jwt/validate', [InternalController::class, 'validateJwt']);
Route::get('/internal/auth/users/count', [InternalController::class, 'countUsers']);
// AVANT users/{id} : sinon « emails » serait interprété comme un id.
Route::get('/internal/auth/users/emails', [InternalController::class, 'userEmails']);
Route::get('/internal/auth/users/{id}', [InternalController::class, 'getUser']);
Route::post('/internal/livreur/designe-auto', [InternalController::class, 'designeLivreurAuto']);
Route::post('/internal/livreur/missions', [InternalController::class, 'creerMissionSysteme']);
Route::get('/internal/livreur/missions/par-transaction/{transaction_ref}', [InternalController::class, 'missionParTransaction']);
Route::get('/internal/auth/livreur-tarifs/{livreur_id}', [InternalController::class, 'livreurTarif']);
Route::post('/internal/auth/users/{id}/wallet/credit', [InternalController::class, 'creditWallet']);
Route::post('/internal/auth/users/{id}/wallet/debit', [InternalController::class, 'debitWallet']);

// Cible du proxy gateway pour auth_request (chemin interne sans JWT).
Route::get('/internal/validate', [InternalController::class, 'validateJwt']);
