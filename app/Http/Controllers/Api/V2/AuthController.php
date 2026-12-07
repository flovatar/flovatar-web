<?php

namespace App\Http\Controllers\Api\V2;

use App\Http\Controllers\LoginController;
use App\Support\Chain;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Wallet login for the headless frontend (web middleware group: session cookie + CSRF).
 * The static site is served by the Worker on its own host, which proxies /api/v2/auth/* to this app on the
 * SAME origin, so the session cookie is first-party (no third-party cookies, no CORS credentials needed).
 * Same verification as /login (FCL account-proof via FCLCrypto, nonce single-use, origin allowlist
 * FLOVATAR_ACCOUNT_PROOF_ORIGINS must contain the frontend origin). Responses: private, no-store.
 *
 * On the Solana host (App\Support\Chain) every endpoint is Sign In With Solana instead (SolanaAuthController); the
 * Flow host path below is unchanged.
 */
class AuthController extends LoginController
{
    public function nonce()
    {
        if (Chain::isSolana()) {
            return app(SolanaAuthController::class)->nonce(request());
        }

        return parent::nonce();
    }

    public function me()
    {
        if (Chain::isSolana()) {
            return app(SolanaAuthController::class)->me(request());
        }
        $address = $this->authenticatedFlowAddress();
        $this->syncLoginMarker($address !== null);

        return response()->json(['authenticated' => $address !== null, 'address' => $address])
            ->header('Cache-Control', 'private, no-store');
    }

    public function loginJson(Request $request)
    {
        if (Chain::isSolana($request)) {
            return app(SolanaAuthController::class)->login($request);
        }
        $result = $this->submit($request);

        return response()->json($result + ['address' => $this->authenticatedFlowAddress()])
            ->header('Cache-Control', 'private, no-store');
    }

    public function logoutJson(Request $request)
    {
        if (Chain::isSolana($request)) {
            return app(SolanaAuthController::class)->logout($request);
        }
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        $this->syncLoginMarker(false);

        return response()->json(['result' => true])->header('Cache-Control', 'private, no-store');
    }
}
