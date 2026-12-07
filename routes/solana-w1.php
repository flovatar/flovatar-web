<?php

use App\Http\Controllers\SolanaPagesController;
use Illuminate\Support\Facades\Route;

/*
 * W1 Solana-host pages (docs/SOLANA-SITE.md §ĐUST, rankings, activity). Registered by App\Chain\Solana\SolSite::routes()
 * from routes/web.php only while SOLANA_SITE_DATA=true, on the Solana host(s) only, before the Flow routes (so these
 * win over the Flow /transactions on that host; every other host keeps the Flow pages).
 */
$b58 = '[1-9A-HJ-NP-Za-km-z]{32,44}';

Route::get('rankings', [SolanaPagesController::class, 'rankings'])->name('sol.rankings');
Route::get('transactions', [SolanaPagesController::class, 'activityHome'])->name('sol.transactions.home');
Route::get('transactions/{address}', [SolanaPagesController::class, 'activity'])->where('address', $b58)->name('sol.transactions');
Route::get('sol/api/dust/{address}', [SolanaPagesController::class, 'dust'])->where('address', $b58)->middleware('throttle:120,1')->name('sol.api.dust');
