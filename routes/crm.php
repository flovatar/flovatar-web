<?php

use App\Http\Controllers\Crm\ConfirmController;
use App\Http\Controllers\Crm\ResendWebhookController;
use App\Http\Controllers\Crm\UnsubscribeController;
use Illuminate\Support\Facades\Route;

/*
 * Email CRM public endpoints, included from routes/api.php (prefix /api/crm, api group: no session, no CSRF).
 * /api/* is proxied to the origin by the headless Worker and never edge-cached.
 */
Route::prefix('crm')->name('crm.')->group(function () {
    Route::get('unsubscribe/{token}', [UnsubscribeController::class, 'show'])->name('unsubscribe');
    Route::post('unsubscribe/{token}', [UnsubscribeController::class, 'unsubscribe'])->name('unsubscribe.post');
    Route::get('confirm/{token}', [ConfirmController::class, 'show'])->name('confirm');
    Route::post('confirm/{token}', [ConfirmController::class, 'confirm'])->name('confirm.post');

    // Resend webhooks (svix-signed): own limit instead of the 60/min-per-IP api limiter (bursts from one sender IP)
    Route::post('webhooks/resend', [ResendWebhookController::class, 'handle'])->name('webhooks.resend')
        ->withoutMiddleware('throttle:api')->middleware('throttle:1200,1');
});
