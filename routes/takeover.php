<?php

use App\Http\Controllers\TakeoverController;
use App\Support\Stealth;
use App\Support\Takeover;
use Illuminate\Support\Facades\Route;

/*
 * Avatar overlay tool + hidden code page (App\Support\Takeover, docs/TAKEOVER.md). Loaded from routes/web.php only while
 * one of TAKEOVER_MODE / PFP_TOOL_MODE / PUZZLE_MODE is stealth or on. The runtime-config API is in routes/api.php.
 */
if (Stealth::active('pfp')) {
    Route::get(Takeover::toolPath(), [TakeoverController::class, 'tool'])->middleware('stealth:pfp')->name('takeover.tool');
}

// the code lives in the server .env only; without it the route does not exist
if (Stealth::active('puzzle') && Takeover::puzzleCode()) {
    Route::get(Takeover::toolPath().'/{code}', [TakeoverController::class, 'puzzle'])
        ->where('code', '[A-Za-z0-9-]{8,64}')
        ->middleware(['stealth:puzzle', 'throttle:30,1'])
        ->name('takeover.puzzle');
}
