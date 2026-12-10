<?php

use App\Http\Controllers\CodController;
use App\Http\Controllers\CashRemiseController;
use App\Http\Controllers\InternalController;
use App\Http\Controllers\PaymentController;
use App\Http\Controllers\TransactionController;
use App\Http\Controllers\WebhookController;
use Illuminate\Support\Facades\Route;

// Routes externes (le gateway les expose avec validation JWT centrale).
Route::prefix('api/v1/escrow')->group(function () {
    Route::post('/checkout', [PaymentController::class, 'init']);
    Route::get('/transactions', [TransactionController::class, 'index']);
    Route::get('/transactions/{transaction}', [TransactionController::class, 'show']);
    Route::post('/transactions/{transaction}/verify-pin', [TransactionController::class, 'verifyPin']);
    Route::get('/transactions/{transaction}/receipt', [TransactionController::class, 'receipt']);
    Route::post('/webhooks/geniuspay', [WebhookController::class, 'geniuspay']);

    // COD direct vendeur (Lot 2) : acteur = X-User-Id validé par la gateway.
    Route::get('/transactions/{transaction}/cod', [CodController::class, 'show']);
    Route::post('/transactions/{transaction}/cod/presenter', [CodController::class, 'presenter']);
    Route::post('/transactions/{transaction}/cod/confirmer-reception', [CodController::class, 'confirmerReception']);
    Route::post('/transactions/{transaction}/cod/confirmer-paiement', [CodController::class, 'confirmerPaiement']);
    Route::post('/transactions/{transaction}/cod/refuser-porte', [CodController::class, 'refuserPorte']);
    // Lot 3 : conversion plateforme->COD après attribution du livreur (acheteur).
    Route::post('/transactions/{transaction}/cod/convertir', [CodController::class, 'convertir']);

    // Cash à la remise en main propre : rendez-vous puis confirmations croisées.
    Route::post('/transactions/{transaction}/rendez-vous', [CashRemiseController::class, 'store']);
    Route::post('/transactions/{transaction}/rendez-vous/accepter', [CashRemiseController::class, 'accepter']);
    Route::post('/transactions/{transaction}/rendez-vous/refuser', [CashRemiseController::class, 'refuser']);
    Route::post('/transactions/{transaction}/cash/confirmer', [CashRemiseController::class, 'confirmer']);

    // Mouvements d'argent réservés à l'administration (X-User-Role injecté par le gateway).
    Route::prefix('admin')->group(function () {
        Route::post('/transactions/{transaction}/refund', [TransactionController::class, 'refund']);
        Route::post('/transactions/{transaction}/payout', [TransactionController::class, 'payout']);
        Route::post('/transactions/{transaction}/force-release', [TransactionController::class, 'forceRelease']);
        Route::get('/webhooks', [TransactionController::class, 'webhooks']);
    });
});

// Alias de transition : anciens chemins du monolithe (validation point 1).
Route::post('/api/v1/payments/geniuspay/init', [PaymentController::class, 'init']);
Route::get('/api/v1/transactions', [TransactionController::class, 'index']);
Route::get('/api/v1/transactions/{transaction}', [TransactionController::class, 'show']);
Route::post('/api/v1/transactions/{transaction}/verify-pin', [TransactionController::class, 'verifyPin']);
Route::post('/api/v1/webhooks/geniuspay', [WebhookController::class, 'geniuspay']);

// Cible du proxy gateway pour le webhook (route interne sans JWT).
Route::post('/internal/webhooks/geniuspay', [WebhookController::class, 'geniuspay']);

// /internal/* — réseau Docker privé + header signé (D3).
Route::prefix('internal/escrow')->group(function () {
    Route::get('/stats', [InternalController::class, 'stats']);
    Route::post('/checkout', [InternalController::class, 'checkout']);
    Route::get('/transactions/{id}', [InternalController::class, 'getTransaction']);
    Route::post('/transactions/{id}/hold', [InternalController::class, 'hold']);
    Route::post('/transactions/{id}/release', [InternalController::class, 'release']);
    Route::post('/transactions/{id}/remise-requise', [InternalController::class, 'remiseRequise']);
    Route::post('/transactions/{id}/remise-confirmee', [InternalController::class, 'remiseConfirmee']);
    Route::post('/transactions/{id}/refund', [InternalController::class, 'refund']);
    Route::post('/transactions/{id}/payout', [InternalController::class, 'payout']);
    Route::post('/webhooks/log', [InternalController::class, 'logWebhook']);
    Route::post('/souhait-match-email', [InternalController::class, 'souhaitMatchEmail']);
});
