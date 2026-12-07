<?php

use App\Http\Controllers\SolFub\SolFubAuthController;
use App\Http\Controllers\SolFub\SolFubDraftController;
use App\Http\Controllers\SolFub\SolFubOperatorController;
use App\Http\Controllers\SolFub\SolFubPagesController;
use App\Support\SolFub;
use Illuminate\Support\Facades\Route;

/*
 * FUB on Solana (docs/SOLANA-FUB.md). Loaded from routes/web.php only while App\Support\SolFub::active(), and every
 * route is bound to SOLANA_FUB_HOST: other hosts never see any of it. Wallet transactions (commit, publish, mint) are
 * signed in the browser; the server verifies the resulting accounts. The operator API is token-only.
 */
Route::domain(SolFub::host())->group(function () {
    Route::get('fub', [SolFubPagesController::class, 'index'])->name('solfub.index');
    // the creator studio lives in the Builder menu (testnet FUB v1 UI on Solana); the old studio URLs redirect there
    Route::get('builder/fub', [SolFubPagesController::class, 'builder'])->name('solfub.builder');
    Route::get('builder/fub/{draft}', [SolFubPagesController::class, 'builder'])->whereNumber('draft')->name('solfub.builder.draft');
    Route::get('fub/studio', [SolFubPagesController::class, 'studio'])->name('solfub.studio');
    Route::get('fub/studio/{draft}', [SolFubPagesController::class, 'studio'])->whereNumber('draft')->name('solfub.studio.draft');
    Route::get('fub/{ref}', [SolFubPagesController::class, 'show'])->where('ref', '[0-9]{1,12}|[1-9A-HJ-NP-Za-km-z]{32,44}')->name('solfub.show');
    Route::get('fub/{ref}/fun/{serial}', [SolFubPagesController::class, 'fun'])->where('ref', '[0-9]{1,12}|[1-9A-HJ-NP-Za-km-z]{32,44}')->where('serial', '[0-9]{1,10}')->name('solfub.fun');

    // user SVG: image/svg+xml + sandbox CSP, referenced only via <img>
    Route::get('fub-content/sol/item/{sha}.svg', [SolFubPagesController::class, 'itemSvg'])->where('sha', '[0-9a-f]{64}');
    Route::get('fub-content/sol/compose.svg', [SolFubPagesController::class, 'composeSvg']);
    Route::get('api/solfub/meta/{fub}', [SolFubPagesController::class, 'meta']);

    Route::middleware('throttle:30,1')->prefix('api/solfub/auth')->group(function () {
        Route::post('challenge', [SolFubAuthController::class, 'challenge']);
        Route::post('verify', [SolFubAuthController::class, 'verify']);
        Route::post('logout', [SolFubAuthController::class, 'logout']);
        Route::get('me', [SolFubAuthController::class, 'me']);
    });

    Route::middleware('throttle:120,1')->prefix('api/solfub/drafts')->group(function () {
        Route::get('/', [SolFubDraftController::class, 'index']);
        Route::post('/', [SolFubDraftController::class, 'store']);
        Route::post('validate-svg', [SolFubDraftController::class, 'validateSvg']);
        Route::get('{id}', [SolFubDraftController::class, 'show'])->whereNumber('id');
        Route::patch('{id}', [SolFubDraftController::class, 'update'])->whereNumber('id');
        Route::delete('{id}', [SolFubDraftController::class, 'destroy'])->whereNumber('id');
        Route::post('{id}/layers', [SolFubDraftController::class, 'addLayer'])->whereNumber('id');
        Route::post('{id}/layers/reorder', [SolFubDraftController::class, 'reorderLayers'])->whereNumber('id');
        Route::patch('{id}/layers/{key}', [SolFubDraftController::class, 'updateLayer'])->whereNumber('id');
        Route::delete('{id}/layers/{key}', [SolFubDraftController::class, 'deleteLayer'])->whereNumber('id');
        Route::post('{id}/items', [SolFubDraftController::class, 'addItem'])->whereNumber('id');
        Route::patch('{id}/items/{item}', [SolFubDraftController::class, 'updateItem'])->whereNumber(['id', 'item']);
        Route::post('{id}/items/{item}/svg', [SolFubDraftController::class, 'replaceSvg'])->whereNumber(['id', 'item']);
        Route::delete('{id}/items/{item}', [SolFubDraftController::class, 'deleteItem'])->whereNumber(['id', 'item']);
        Route::post('{id}/commit', [SolFubDraftController::class, 'commit'])->whereNumber('id');
        Route::post('{id}/sync', [SolFubDraftController::class, 'sync'])->whereNumber('id');
        Route::post('{id}/published', [SolFubDraftController::class, 'published'])->whereNumber('id');
        Route::post('{id}/additions', [SolFubDraftController::class, 'additions'])->whereNumber('id');
    });

    // operator CLI (bin/solfub-operator.mjs): bearer SOLANA_FUB_OPERATOR_TOKEN, no session, no CSRF
    Route::middleware('throttle:600,1')->prefix('api/solfub/operator')->withoutMiddleware([\App\Http\Middleware\VerifyCsrfToken::class])->group(function () {
        Route::get('pending', [SolFubOperatorController::class, 'pending']);
        Route::get('drafts/{id}', [SolFubOperatorController::class, 'show'])->whereNumber('id');
        Route::post('drafts/{id}/report', [SolFubOperatorController::class, 'report'])->whereNumber('id');
        Route::post('drafts/{id}/done', [SolFubOperatorController::class, 'done'])->whereNumber('id');
    });
});

require __DIR__.'/solfub-tools.php';
