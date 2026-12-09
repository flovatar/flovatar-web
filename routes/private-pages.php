<?php

use App\Http\Controllers\PrivatePageAnswerController;
use App\Http\Controllers\PrivatePageController;
use App\Support\PrivatePages;
use Illuminate\Support\Facades\Route;

/*
 * Private pages (App\Support\PrivatePages, docs/PRIVATE-PAGES.md). Loaded from routes/web.php only while
 * PRIVATE_PAGES_MODE is stealth or on; `stealth:pages` 404s every request the feature is not visible to.
 * Answers (PrivatePageAnswerController) additionally require the stealth gate itself, whatever the mode.
 */
Route::middleware('stealth:pages')->group(function () {
    Route::get(PrivatePages::path(), [PrivatePageController::class, 'index'])->name('private-pages.index');
    Route::get(PrivatePages::path().'/answers.json', [PrivatePageAnswerController::class, 'index'])
        ->middleware('throttle:120,1')->name('private-pages.answers.index');
    Route::post(PrivatePages::path().'/answers', [PrivatePageAnswerController::class, 'store'])
        ->middleware('throttle:30,1')->name('private-pages.answers.store');
    Route::get(PrivatePages::path().'/{slug}/{file?}', [PrivatePageController::class, 'show'])
        ->where('slug', PrivatePages::SLUG_RE)
        ->where('file', '.*')
        ->name('private-pages.show');
});
