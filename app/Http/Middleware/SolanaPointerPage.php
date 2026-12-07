<?php

namespace App\Http\Middleware;

use App\Support\Fub;
use App\Support\Islands;
use App\Support\SolanaPointers;
use Closure;
use Illuminate\Http\Request;

/**
 * Route middleware `solana.pointer:<islands|fub>` (App\Support\SolanaPointers, SOLANA_POINTERS): with the pointers on,
 * the Flow host answers the Islands / FUB pages with the "now lives on the other side" panel (same layout + navigation),
 * so old links land on it. Runs after the stealth gate and only for requests that can see the feature: a request that
 * got a 404 before still gets it. Flag off = the page as before.
 */
class SolanaPointerPage
{
    public const FEATURES = ['islands', 'fub'];

    public function handle(Request $request, Closure $next, string $feature)
    {
        if (! in_array($feature, self::FEATURES, true) || ! $request->isMethod('GET') || ! SolanaPointers::enabled($request)) {
            return $next($request);
        }
        $visible = $feature === 'islands' ? Islands::enabled() : Fub::enabled();
        if (! $visible) {
            return $next($request);
        }

        return response()->view('solana-pointer', ['feature' => $feature])
            ->header('X-Robots-Tag', 'noindex, nofollow');
    }
}
