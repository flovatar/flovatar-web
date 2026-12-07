<?php

use App\Http\Controllers\FlowCrosslinksController;
use Illuminate\Support\Facades\Route;

/*
 * Flow host → Solana links (W1, SOLANA_FLOW_CROSSLINKS; App\Support\FlowCrosslinks). Loaded by routes/web.php only with
 * the flag on; the controller answers 404 on the Solana host.
 */
Route::get('api/crosslinks/moved', [FlowCrosslinksController::class, 'moved'])->middleware('throttle:120,1')->name('crosslinks.moved');
Route::get('api/crosslinks/linked/{address}', [FlowCrosslinksController::class, 'linked'])
    ->where('address', '0x[0-9a-fA-F]{16}')->middleware('throttle:30,1')->name('crosslinks.linked');
