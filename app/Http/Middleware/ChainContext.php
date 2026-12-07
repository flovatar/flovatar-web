<?php

namespace App\Http\Middleware;

use App\Support\Chain;
use Closure;
use Illuminate\Http\Request;

/**
 * Chain context (App\Support\Chain, docs/SOLANA-SITE.md): resolves the chain of the request from its host once (request
 * attribute `chain`: 'solana' on SOLANA_SITE_HOST, 'flow' everywhere else) and, on the Solana host while
 * SOLANA_SITE_NOINDEX is on, adds `X-Robots-Tag: noindex, nofollow` to every response. The Flow host is not touched.
 */
class ChainContext
{
    public function handle(Request $request, Closure $next)
    {
        $request->attributes->set(Chain::ATTRIBUTE, Chain::forHost($request->getHost()));

        $response = $next($request);

        if (Chain::noindex($request) && $response && property_exists($response, 'headers')) {
            $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
        }

        return $response;
    }
}
