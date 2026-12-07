<?php

namespace App\Http\Controllers;

use App\Support\SolanaPointers;
use Illuminate\Http\Request;

/**
 * GET /passkey on the Flow host while SOLANA_POINTERS is on: the Flow passkey accounts are on hold, sign-ups go to the
 * Solana site's account (email + Face ID / passkey, no wallet needed). Registered before the passkey routes, so it wins
 * over the Flow passkey demo page; StealthRoutes lets this one path through (App\Support\SolanaPointers::passkeyRedirect).
 */
class SolanaSignupController extends Controller
{
    public function __invoke(Request $request)
    {
        abort_unless(SolanaPointers::enabled($request), 404);

        return redirect()->away(SolanaPointers::signupUrl(), 302)->header('Cache-Control', 'private, no-store');
    }
}
