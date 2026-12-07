<?php

namespace App\Http\Middleware;

use App\Support\CrossChain;
use Closure;
use Illuminate\Http\Request;

/**
 * Deep links between the chain sites (App\Support\CrossChain::redirectFor, docs/SOLANA-SITE.md §Between the hosts): an
 * item or collection URL carrying the other chain's address format goes to the same path on the other host (302).
 * Global stack, after ChainContext and before routing (the Flow routes only accept 0x… addresses, so the redirect must
 * happen before a 404). Does nothing without a Solana host (SOLANA_SITE_HOST).
 */
class CrossChainRedirect
{
    public function handle(Request $request, Closure $next)
    {
        $target = CrossChain::redirectFor($request);
        if ($target !== null) {
            return redirect()->away($target, 302)->header('Cache-Control', 'public, max-age=300');
        }

        return $next($request);
    }
}
