<?php

use App\Http\Controllers\AbonnementController;
use App\Http\Controllers\AdminCandidatureLivreurController;
use App\Http\Controllers\AdminLivreurMissionController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\CandidatureLivreurController;
use App\Http\Controllers\EmailVerificationController;
use App\Http\Controllers\InternalController;
use App\Http\Controllers\LivreurMissionController;
use Illuminate\Support\Facades\Route;

// État du mode maintenance (public — la page /maintenance doit pouvoir lire le message).
Route::get('/api/v1/maintenance', [\App\Http\Controllers\AdminController::class, 'maintenanceState']);

// Routes publiques
Route::post('/api/v1/auth/register', [AuthController::class, 'register']);
Route::post('/api/v1/auth/login', [AuthController::class, 'login']);
Route::post('/api/v1/auth/google', [AuthController::class, 'google']);
// Vérification e-mail par OTP : publiques, sans exiger un e-mail déjà vérifié.
Route::post('/api/v1/auth/email/verify/send', [EmailVerificationController::class, 'send']);
Route::post('/api/v1/auth/email/verify/check', [EmailVerificationController::class, 'check']);
Route::get('/api/v1/offres', [\App\Http\Controllers\AdminOffreController::class, 'publicIndex']);

// Routes Administration — protégées par X-User-Role === 'admin' (injecté par la gateway).
Route::middleware(['auth:sanctum', 'admin'])->prefix('/api/v1/admin')->group(function () {
    Route::get('/users', [App\Http\Controllers\AdminController::class, 'users']);
    Route::post('/users', [App\Http\Controllers\AdminController::class, 'storeUser']);
    Route::get('/users/{id}', [App\Http\Controllers\AdminController::class, 'showUser']);
    Route::put('/users/{id}', [App\Http\Controllers\AdminController::class, 'updateUser']);
    Route::delete('/users/{id}', [App\Http\Controllers\AdminController::class, 'destroyUser']);
    Route::post('/users/{id}/reset-password', [App\Http\Controllers\AdminController::class, 'resetPassword']);
    Route::get('/profile', [App\Http\Controllers\AdminController::class, 'profile']);
    Route::patch('/profile', [App\Http\Controllers\AdminController::class, 'updateProfile']);
    Route::post('/maintenance', [App\Http\Controllers\AdminController::class, 'maintenance']);
    Route::get('/maintenance', [App\Http\Controllers\AdminController::class, 'maintenanceState']);
    Route::get('/audit', [App\Http\Controllers\AdminController::class, 'audit']);
    Route::get('/offres', [App\Http\Controllers\AdminOffreController::class, 'index']);
    Route::post('/offres', [App\Http\Controllers\AdminOffreController::class, 'store']);
    Route::put('/offres/{id}', [App\Http\Controllers\AdminOffreController::class, 'update']);
    Route::delete('/offres/{id}', [App\Http\Controllers\AdminOffreController::class, 'destroy']);

    // Candidatures livreur — gestion administrative (statut métier distinct de users.statut).
    Route::get('/livreur/candidatures', [AdminCandidatureLivreurController::class, 'index']);
    Route::get('/livreur/candidatures/{id}', [AdminCandidatureLivreurController::class, 'show']);
    Route::post('/livreur/candidatures/{id}/approve', [AdminCandidatureLivreurController::class, 'approve']);
    Route::post('/livreur/candidatures/{id}/reject', [AdminCandidatureLivreurController::class, 'reject']);
    Route::post('/livreur/candidatures/{id}/suspend', [AdminCandidatureLivreurController::class, 'suspend']);
    Route::post('/livreur/candidatures/{id}/reactivate', [AdminCandidatureLivreurController::class, 'reactivate']);
    Route::get('/livreur/candidatures/{id}/historique', [AdminCandidatureLivreurController::class, 'historique']);

    // Missions livraison (V1.3, étape 7) : création/attribution admin après vérif escrow signée.
    Route::post('/livreur/missions', [AdminLivreurMissionController::class, 'store']);
});

// Routes authentifiées
Route::middleware('auth:sanctum')->group(function () {
    Route::post('/api/v1/auth/logout', [AuthController::class, 'logout']);
    Route::get('/api/v1/auth/me', [AuthController::class, 'me']);
    // Le dépôt de candidature est accessible dès l'inscription (compte encore particulier).
    Route::get('/api/v1/livreur/candidature', [CandidatureLivreurController::class, 'show']);
    Route::post('/api/v1/livreur/candidature', [CandidatureLivreurController::class, 'store']);
    Route::get('/api/v1/livreur/missions', [LivreurMissionController::class, 'index'])->middleware(['auth:sanctum', 'livreur']);
    Route::get('/api/v1/livreur/missions/{id}', [LivreurMissionController::class, 'show'])->middleware(['auth:sanctum', 'livreur']);
    // Actions livreur (V1.3) : machine d'états de la mission, sans aucun accès escrow.
    Route::post('/api/v1/livreur/missions/{id}/accept', [LivreurMissionController::class, 'accepter'])->middleware(['auth:sanctum', 'livreur']);
    Route::post('/api/v1/livreur/missions/{id}/refuse', [LivreurMissionController::class, 'refuser'])->middleware(['auth:sanctum', 'livreur']);
    Route::post('/api/v1/livreur/missions/{id}/start', [LivreurMissionController::class, 'demarrer'])->middleware(['auth:sanctum', 'livreur']);
    Route::post('/api/v1/livreur/missions/{id}/echec', [LivreurMissionController::class, 'signalerEchec'])->middleware(['auth:sanctum', 'livreur']);
    Route::post('/api/v1/livreur/missions/{id}/reprise', [LivreurMissionController::class, 'reprendre'])->middleware(['auth:sanctum', 'livreur']);
    Route::post('/api/v1/auth/select-plan', [AuthController::class, 'selectPlan']);
    Route::get('/api/v1/abonnements/formules', [AbonnementController::class, 'index']);
    Route::get('/api/v1/abonnements/me', [AbonnementController::class, 'me']);
    Route::post('/api/v1/abonnements/upgrade', [AbonnementController::class, 'upgrade']);
    Route::post('/api/v1/abonnements/cancel', [AbonnementController::class, 'cancel']);
});
