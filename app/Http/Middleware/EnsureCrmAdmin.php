<?php

namespace App\Http\Middleware;

use App\Support\Stealth;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Admin panel gate: only an admin WALLET session (Stealth::adminWalletSession — account-proof login of an address in
 * STEALTH_ADMIN_ADDRESSES; passkey sessions never count) gets through. Everyone else gets a plain 404, so the panel
 * leaves no trace (no login page, no redirect). Every panel response is private and noindex.
 */
class EnsureCrmAdmin
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! config('crm.enabled') || Stealth::adminWalletSession($request) === null) {
            abort(404);
        }

        $response = $next($request);
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');

        return $response;
    }
}
