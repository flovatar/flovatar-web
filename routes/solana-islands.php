<?php

use App\Http\Controllers\SolanaIslandsController as C;
use Illuminate\Support\Facades\Route;

/*
 * Asteroid Islands on Solana (config/solana_islands.php, docs/SOLANA-ISLANDS.md). Registered from routes/web.php only
 * while SOLANA_ISLANDS=true, on SOLANA_ISLANDS_HOST only, BEFORE the Flow islands routes (so /islands of that host is the
 * Solana version and every other host keeps the Flow pages).
 *
 * Terraforming = the Islands builder v2 at /builder/asteroid (Luca, 7 Dec 2026: the testnet builder, on Solana only; the
 * old /islands/terraform page is gone): host-bound, so it wins over the Flow asteroid builder and the Flow-only list on
 * this host. It needs the site layout of the Solana site host (wallet, v2 navigation), so it is registered only when
 * the islands host IS the Solana site host (SOLANA_SITE_HOST); elsewhere the old paths lead to /islands.
 */
$solBuilder = \App\Support\Chain::forHost(config('solana_islands.host')) === \App\Support\Chain::SOLANA;
if ($solBuilder) {
    Route::get('builder/asteroid', [C::class, 'builder'])->name('sol-islands.builder');
}
Route::redirect('islands/terraform', $solBuilder ? '/builder/asteroid' : '/islands')->name('sol-islands.terraform');
Route::redirect('islands/build', $solBuilder ? '/builder/asteroid' : '/islands')->name('sol-islands.build');
// on the Solana site host: the WebGL belt in the site layout (SolanaIslandsBeltController); elsewhere / ?mock=1: C::index
Route::get('islands', [\App\Http\Controllers\SolanaIslandsBeltController::class, 'index'])->name('sol-islands.index');
// belt data: manifest + island art without the sky (content-keyed, immutable; no throttle: a big belt loads one per island)
Route::get('islands/api/belt', [\App\Http\Controllers\SolanaIslandsBeltController::class, 'manifest'])->name('sol-islands.api.belt');
Route::get('islands/api/belt/art/{serial}-{key}.svg', [\App\Http\Controllers\SolanaIslandsBeltController::class, 'art'])
    ->where(['serial' => '[0-9]{1,6}', 'key' => '[a-f0-9]{12}'])->name('sol-islands.api.belt.art');
Route::get('islands/meta/{serial}.json', [C::class, 'meta'])->whereNumber('serial')->name('sol-islands.meta');
Route::get('islands/{serial}/scene.svg', [C::class, 'sceneSvg'])->whereNumber('serial')->name('sol-islands.scene');
Route::get('islands/{serial}', [C::class, 'show'])->whereNumber('serial')->name('sol-islands.show');

Route::prefix('islands/api')->middleware('throttle:240,1')->group(function () {
    Route::get('config', [C::class, 'apiConfig'])->name('sol-islands.api.config');
    Route::get('templates/{id}', [C::class, 'apiTemplate'])->whereNumber('id')->name('sol-islands.api.template');
    Route::get('templates/{id}.svg', [C::class, 'templateSvg'])->whereNumber('id')->name('sol-islands.api.template-svg');
    Route::get('islands', [C::class, 'apiIslands'])->name('sol-islands.api.islands');
    Route::get('islands/{serial}', [C::class, 'apiIsland'])->whereNumber('serial')->name('sol-islands.api.island');
    // the island of an asset (the FUB page's "Built on island K313/0004" link)
    Route::get('asset/{asset}', [C::class, 'apiIslandByAsset'])->where('asset', '[1-9A-HJ-NP-Za-km-z]{32,44}')->name('sol-islands.api.asset');
    Route::get('wallet/{address}', [C::class, 'apiWallet'])->where('address', '[1-9A-HJ-NP-Za-km-z]{32,44}')->name('sol-islands.api.wallet');
    Route::get('art/{asset}', [C::class, 'art'])->where('asset', '[1-9A-HJ-NP-Za-km-z]{32,44}')->name('sol-islands.api.art');
    Route::post('rpc', [C::class, 'rpc'])->middleware('throttle:300,1')->name('sol-islands.api.rpc');
    Route::post('send', [C::class, 'send'])->middleware('throttle:sol-send')->name('sol-islands.api.send');
});
