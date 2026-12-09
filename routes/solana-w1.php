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
// what a claim_drip tx paid (DripClaimed event; spec v1.2 partial days), only with SOLANA_BUILDERS
Route::get('sol/api/drip-claimed/{signature}', [SolanaPagesController::class, 'dripClaimed'])->where('signature', '[1-9A-HJ-NP-Za-km-z]{64,90}')->middleware('throttle:30,1')->name('sol.api.drip-claimed');

// Packs (config/solana_packs.php): the Solana /pack page replaces the Flow pack pages' "lives on Flow" note
if (config('solana_packs.enabled')) {
    Route::get('pack', [SolanaPagesController::class, 'packs'])->name('sol.packs');
    Route::get('pack/buy', fn () => redirect('/pack'))->name('sol.packs.buy');
    Route::get('pack/dust/buy', fn () => redirect('/pack'))->name('sol.packs.dustbuy');
    Route::get('sol/api/packs/{address}', [SolanaPagesController::class, 'ownedPacks'])->where('address', $b58)->middleware('throttle:120,1')->name('sol.api.packs');
    Route::get('sol/api/pack-open/{id}', [SolanaPagesController::class, 'packOpen'])->where('id', '[0-9]{1,20}')->middleware('throttle:30,1')->name('sol.api.pack-open');
    Route::get('sol/api/pack-sales', [SolanaPagesController::class, 'packSales'])->middleware('throttle:60,1')->name('sol.api.pack-sales');
    Route::post('sol/api/pack-reserve', [SolanaPagesController::class, 'packReserve'])->middleware('throttle:10,1')->name('sol.api.pack-reserve');
}

// Twitter/X profile picture from a Flovatar on Solana (the Flow route only takes 0x… addresses)
Route::get('flovatars/{id}/{address}/twitter', [\App\Http\Controllers\SolanaTwitterController::class, 'profile'])
    ->whereNumber('id')->where('address', $b58)->middleware('throttle:10,1')->name('sol.twitter.profile');
