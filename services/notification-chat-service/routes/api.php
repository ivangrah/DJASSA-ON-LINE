<?php
use App\Http\Controllers\AdminSupportController;
use App\Http\Controllers\ConversationController;
use App\Http\Controllers\DealController;
use App\Http\Controllers\MessageController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\SupportController;
use Illuminate\Support\Facades\Route;
Route::get('/api/v1/messages/conversations',[MessageController::class,'conversations']);
Route::get('/api/v1/messages/thread',[MessageController::class,'thread']);
Route::get('/api/v1/messages/unread-count',[MessageController::class,'unreadCount']);
Route::post('/api/v1/messages',[MessageController::class,'store']);
Route::post('/api/v1/messages/{message}/read',[MessageController::class,'read']);
Route::post('/api/v1/conversations',[ConversationController::class,'store']);
Route::get('/api/v1/deals',[DealController::class,'index']);
Route::post('/api/v1/deals',[DealController::class,'store']);
Route::patch('/api/v1/deals/{deal}/respond',[DealController::class,'respond']);
Route::get('/api/v1/notifications',[NotificationController::class,'index']);
Route::post('/api/v1/notifications/{notification}/read',[NotificationController::class,'markRead']);
Route::post('/api/v1/admin/notifications/broadcast',[\App\Http\Controllers\AdminCampaignController::class,'broadcast']);
Route::get('/api/v1/admin/campaigns',[\App\Http\Controllers\AdminCampaignController::class,'index']);
Route::post('/api/v1/admin/campaigns',[\App\Http\Controllers\AdminCampaignController::class,'broadcast']);
Route::post('/api/v1/admin/campaigns/estimate',[\App\Http\Controllers\AdminCampaignController::class,'estimate']);

// Service client — espace du demandeur (particulier, vendeur_pro, livreur).
// L'admin ne demande pas le support : il le traite (cf. AdminSupportController).
Route::get('/api/v1/support/tickets',[SupportController::class,'index']);
Route::post('/api/v1/support/tickets',[SupportController::class,'store']);
Route::get('/api/v1/support/tickets/{id}',[SupportController::class,'show']);
Route::post('/api/v1/support/tickets/{id}/messages',[SupportController::class,'storeMessage']);

// Service client — back-office admin (rôle admin vérifié côté contrôleur).
Route::get('/api/v1/admin/support/tickets',[AdminSupportController::class,'index']);
Route::get('/api/v1/admin/support/tickets/{id}',[AdminSupportController::class,'show']);
Route::post('/api/v1/admin/support/tickets/{id}/messages',[AdminSupportController::class,'storeMessage']);
Route::patch('/api/v1/admin/support/tickets/{id}/statut',[AdminSupportController::class,'updateStatut']);
Route::get('/api/v1/admin/support/tickets/{id}/audit',[AdminSupportController::class,'audit']);
