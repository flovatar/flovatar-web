<?php

use App\Http\Controllers\SolFub\SolFubToolController;
use App\Http\Controllers\SolFub\SolFubToolGrantController;
use App\Http\Middleware\VerifyCsrfToken;
use App\Support\SolFub;
use App\Support\SolFubTools;
use Illuminate\Support\Facades\Route;

/*
 * Design-assistant (Desiglicious) access to ONE Solana FUB draft (docs/SOLFUB-GRANTS.md). Required once at the end of
 * routes/solfub.php. Only on SOLANA_FUB_HOST, only on devnet, only with a valid FUB_TOOL_TOKEN (distinct from the
 * operator token); otherwise none of these routes exist. The controllers check the same again per request.
 *  - api/solfub/tool-grant/{id}: the signed-in draft owner (wallet session + CSRF) mints / refreshes / revokes the grant.
 *  - api/solfub-tools/*: server-to-server, FUB_TOOL_TOKEN bearer AND X-Fub-Grant on every route; no session, no CSRF.
 */
if (SolFubTools::enabled()) {
    Route::domain(SolFub::host())->group(function () {
        Route::middleware('throttle:30,1')->prefix('api/solfub/tool-grant')->group(function () {
            Route::get('{id}', [SolFubToolGrantController::class, 'show'])->whereNumber('id');
            Route::post('{id}', [SolFubToolGrantController::class, 'store'])->whereNumber('id');
            Route::post('{id}/refresh', [SolFubToolGrantController::class, 'refresh'])->whereNumber('id');
            Route::delete('{id}', [SolFubToolGrantController::class, 'destroy'])->whereNumber('id');
        });

        Route::middleware('throttle:240,1')->prefix('api/solfub-tools')->withoutMiddleware([VerifyCsrfToken::class])->group(function () {
            Route::get('grant', [SolFubToolController::class, 'grant']);
            Route::get('draft', [SolFubToolController::class, 'draft']);
            Route::patch('draft', [SolFubToolController::class, 'updateDraft']);
            Route::post('validate-svg', [SolFubToolController::class, 'validateSvg']);
            Route::post('layers', [SolFubToolController::class, 'addLayer']);
            Route::post('layers/reorder', [SolFubToolController::class, 'reorderLayers']);
            Route::patch('layers/{key}', [SolFubToolController::class, 'updateLayer'])->where('key', '[a-z0-9_-]{1,16}');
            Route::delete('layers/{key}', [SolFubToolController::class, 'deleteLayer'])->where('key', '[a-z0-9_-]{1,16}');
            Route::post('items', [SolFubToolController::class, 'addItem']);
            Route::get('items/{id}/svg', [SolFubToolController::class, 'itemSvg'])->whereNumber('id');
            Route::put('items/{id}/svg', [SolFubToolController::class, 'replaceSvg'])->whereNumber('id');
            Route::patch('items/{id}', [SolFubToolController::class, 'updateItem'])->whereNumber('id');
            Route::delete('items/{id}', [SolFubToolController::class, 'deleteItem'])->whereNumber('id');
        });
    });
}
