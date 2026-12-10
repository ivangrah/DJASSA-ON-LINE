<?php
use App\Http\Controllers\AdminPubliciteController;
use App\Http\Controllers\BoutiqueController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\PubliciteController;
use App\Http\Controllers\SouhaitController;
use Illuminate\Support\Facades\Route;

// Catalogue public (aucun JWT, cache Redis)
Route::get('/api/v1/products', [ProductController::class, 'index']);
// Variantes flash : la route force le filtre `flash=1` (la route littérale ne
// capture pas le paramètre de requête du front sur cette URL).
Route::get('/api/v1/products/flash', fn (\Illuminate\Http\Request $r) => app(ProductController::class)->index($r->merge(['flash' => true])));
Route::get('/api/v1/products/populaires', fn (\Illuminate\Http\Request $r) => app(ProductController::class)->index($r->merge(['sort' => 'popular'])));
// Agrégats réels du catalogue (barre de réassurance de l'accueil).
Route::get('/api/v1/products/stats', [ProductController::class, 'stats']);
// Route littérale AVANT {product} (sinon « mine » capturé comme UUID → 500).
Route::get('/api/v1/products/mine', function (Illuminate\Http\Request $request) {
    $page = \App\Models\Article::where('utilisateur_id', (string) $request->header('X-User-Id'))
        ->select(['id','titre','prix','statut','created_at'])->paginate(20);
    return response()->json(['data' => $page->items(), 'meta' => ['total' => $page->total()]]);
});
Route::get('/api/v1/products/{product}', [ProductController::class, 'show']);
// Super Dashboard Admin — boutiques & finances (X-User-Role injecté par la gateway).
Route::middleware('admin.catalog')->prefix('/api/v1/admin/catalog')->group(function () {
    Route::get('/boutiques', [App\Http\Controllers\AdminBoutiqueController::class, 'index']);
    Route::get('/boutiques/finances', [App\Http\Controllers\AdminBoutiqueController::class, 'finances']);
    Route::get('/boutiques/{id}', [App\Http\Controllers\AdminBoutiqueController::class, 'show']);
    Route::post('/boutiques', [App\Http\Controllers\AdminBoutiqueController::class, 'store']);
    Route::put('/boutiques/{id}', [App\Http\Controllers\AdminBoutiqueController::class, 'update']);
    Route::delete('/boutiques/{id}', [App\Http\Controllers\AdminBoutiqueController::class, 'destroy']);
});
// Super Dashboard Admin — publicités & promos de la page d'accueil.
Route::middleware('admin.catalog')->prefix('/api/v1/admin')->group(function () {
    Route::get('/publicites', [AdminPubliciteController::class, 'index']);
    Route::post('/publicites', [AdminPubliciteController::class, 'store']);
    Route::get('/publicites/{id}', [AdminPubliciteController::class, 'show']);
    Route::put('/publicites/{id}', [AdminPubliciteController::class, 'update']);
    Route::delete('/publicites/{id}', [AdminPubliciteController::class, 'destroy']);
    Route::post('/publicites/{id}/toggle', [AdminPubliciteController::class, 'toggle']);
});

Route::get('/api/v1/boutiques', [BoutiqueController::class, 'index']);
Route::get('/api/v1/boutiques/{boutique:slug}', [BoutiqueController::class, 'show']);
Route::get('/api/v1/souhaits', [SouhaitController::class, 'index']);
// Route littérale AVANT {souhait} (sinon « mine » capturé comme UUID → 500).
Route::get('/api/v1/souhaits/mine', function (Illuminate\Http\Request $request) {
    $page = \App\Models\Souhait::where('utilisateur_id', (string) $request->header('X-User-Id'))
        ->select(['id','titre','statut','created_at'])->paginate(20);
    return response()->json(['data' => $page->items(), 'meta' => ['total' => $page->total()]]);
});
Route::get('/api/v1/souhaits/{souhait}', function (string $souhait) {
    return \App\Http\Resources\SouhaitResource::make(\App\Models\Souhait::findOrFail($souhait));
});
// Publicités & promos publiques (carrousel de la page d'accueil, aucun JWT).
Route::get('/api/v1/publicites', [PubliciteController::class, 'index']);

// Écritures : le gateway a validé le JWT et injecté X-User-Id / X-User-Role.
Route::post('/api/v1/products', [ProductController::class, 'store']);
Route::put('/api/v1/products/{product}', [ProductController::class, 'update']);
Route::delete('/api/v1/products/{product}', [ProductController::class, 'destroy']);
Route::get('/api/v1/boutiques/me/dashboard', function (Illuminate\Http\Request $request) {
    $b = \App\Models\Boutique::where('utilisateur_id', (string) $request->header('X-User-Id'))->firstOrFail();
    return \App\Http\Resources\BoutiqueResource::make($b);
});
Route::post('/api/v1/boutiques', [BoutiqueController::class, 'store']);
Route::put('/api/v1/boutiques/{boutique}', [BoutiqueController::class, 'update']);
Route::post('/api/v1/boutiques/{boutique}/banniere', [BoutiqueController::class, 'uploadBanniere']);
Route::post('/api/v1/souhaits', [SouhaitController::class, 'store']);
Route::delete('/api/v1/souhaits/{souhait}', [SouhaitController::class, 'destroy']);
