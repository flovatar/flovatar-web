<?php

use App\Http\Controllers\SolanaMarketController as C;
use Illuminate\Support\Facades\Route;

/*
 * Flovatar market on Solana (config/solana_market.php, docs/SOLANA-MARKET.md). Registered from routes/web.php only while
 * SOLANA_MARKET=true, on SOLANA_MARKET_HOST only, BEFORE the Flow marketplace routes (other hosts keep the Flow pages).
 */
Route::get('market', [C::class, 'index'])->name('sol-market.index');
Route::get('market/me', [C::class, 'me'])->name('sol-market.me');
Route::get('market/activity', [C::class, 'activityPage'])->name('sol-market.activity');
Route::get('market/item/{asset}', [C::class, 'item'])->where('asset', '[1-9A-HJ-NP-Za-km-z]{32,44}')->name('sol-market.item');
Route::get('get-dust', [C::class, 'getDust'])->name('sol-market.get-dust');

Route::prefix('market/api')->middleware('throttle:240,1')->group(function () {
    Route::get('config', [C::class, 'apiConfig'])->name('sol-market.api.config');
    Route::get('listings', [C::class, 'apiListings'])->name('sol-market.api.listings');
    Route::get('activity', [C::class, 'apiActivity'])->name('sol-market.api.activity');
    Route::get('item/{asset}', [C::class, 'apiItem'])->where('asset', '[1-9A-HJ-NP-Za-km-z]{32,44}')->name('sol-market.api.item');
    Route::get('wallet/{address}', [C::class, 'apiWallet'])->where('address', '[1-9A-HJ-NP-Za-km-z]{32,44}')->name('sol-market.api.wallet');
    Route::get('art/{asset}', [C::class, 'art'])->where('asset', '[1-9A-HJ-NP-Za-km-z]{32,44}')->name('sol-market.api.art');
    Route::post('rpc', [C::class, 'rpc'])->middleware('throttle:300,1')->name('sol-market.api.rpc');
    Route::post('send', [C::class, 'send'])->middleware('throttle:sol-send')->name('sol-market.api.send');
});
