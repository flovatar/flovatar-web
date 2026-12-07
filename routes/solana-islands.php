<?php

use App\Http\Controllers\SolanaIslandsController as C;
use Illuminate\Support\Facades\Route;

/*
 * Asteroid Islands on Solana (config/solana_islands.php, docs/SOLANA-ISLANDS.md). Registered from routes/web.php only
 * while SOLANA_ISLANDS=true, on SOLANA_ISLANDS_HOST only, BEFORE the Flow islands routes (so /islands of that host is the
 * Solana version and every other host keeps the Flow pages).
 */
// on the Solana site host: the WebGL belt in the site layout (SolanaIslandsBeltController); elsewhere / ?mock=1: C::index
Route::get('islands', [\App\Http\Controllers\SolanaIslandsBeltController::class, 'index'])->name('sol-islands.index');
// belt data: manifest + island art without the sky (content-keyed, immutable; no throttle: a big belt loads one per island)
Route::get('islands/api/belt', [\App\Http\Controllers\SolanaIslandsBeltController::class, 'manifest'])->name('sol-islands.api.belt');
Route::get('islands/api/belt/art/{serial}-{key}.svg', [\App\Http\Controllers\SolanaIslandsBeltController::class, 'art'])
    ->where(['serial' => '[0-9]{1,6}', 'key' => '[a-f0-9]{12}'])->name('sol-islands.api.belt.art');
Route::get('islands/terraform', [C::class, 'terraform'])->name('sol-islands.terraform');
Route::get('islands/build', fn () => redirect('/islands/terraform'));
Route::get('islands/meta/{serial}.json', [C::class, 'meta'])->whereNumber('serial')->name('sol-islands.meta');
Route::get('islands/{serial}/scene.svg', [C::class, 'sceneSvg'])->whereNumber('serial')->name('sol-islands.scene');
Route::get('islands/{serial}', [C::class, 'show'])->whereNumber('serial')->name('sol-islands.show');

Route::prefix('islands/api')->middleware('throttle:240,1')->group(function () {
    Route::get('config', [C::class, 'apiConfig'])->name('sol-islands.api.config');
    Route::get('templates/{id}', [C::class, 'apiTemplate'])->whereNumber('id')->name('sol-islands.api.template');
    Route::get('templates/{id}.svg', [C::class, 'templateSvg'])->whereNumber('id')->name('sol-islands.api.template-svg');
    Route::get('islands', [C::class, 'apiIslands'])->name('sol-islands.api.islands');
    Route::get('islands/{serial}', [C::class, 'apiIsland'])->whereNumber('serial')->name('sol-islands.api.island');
    Route::get('wallet/{address}', [C::class, 'apiWallet'])->where('address', '[1-9A-HJ-NP-Za-km-z]{32,44}')->name('sol-islands.api.wallet');
    Route::get('art/{asset}', [C::class, 'art'])->where('asset', '[1-9A-HJ-NP-Za-km-z]{32,44}')->name('sol-islands.api.art');
    Route::post('rpc', [C::class, 'rpc'])->middleware('throttle:300,1')->name('sol-islands.api.rpc');
    Route::post('send', [C::class, 'send'])->middleware('throttle:20,1')->name('sol-islands.api.send');
});
