<?php

use App\Http\Controllers\Solana\WalletController;
use Illuminate\Support\Facades\Route;

/*
 * Wallet of the Solana host (config/solana_wallet.php, docs/SOLANA-SITE.md §Wallet page): the /wallet page, its QR code,
 * the narrow send relay (SOL / ĐUST transfers only, App\Chain\Solana\WalletSendGuard) and the devnet test-SOL faucet.
 * Registered from routes/web.php on the Solana host(s) only (SOLANA_WALLET_PAGE, default on); the Flow host never has them.
 */
$b58 = '[1-9A-HJ-NP-Za-km-z]{32,44}';

Route::get('wallet', [WalletController::class, 'page'])->name('sol.wallet.page');
Route::get('sol/api/qr/{address}.svg', [WalletController::class, 'qr'])->where('address', $b58)->middleware('throttle:60,1')->name('sol.wallet.qr');
Route::post('sol/api/wallet/simulate', [WalletController::class, 'simulate'])->middleware('throttle:60,1')->name('sol.wallet.simulate');
Route::post('sol/api/wallet/send', [WalletController::class, 'send'])->middleware('throttle:sol-send')->name('sol.wallet.send');
if (\App\Chain\Solana\WalletFaucet::enabled()) {
    Route::post('sol/api/faucet', [WalletController::class, 'faucet'])->middleware('throttle:6,1')->name('sol.wallet.faucet');
}
