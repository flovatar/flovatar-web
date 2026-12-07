<?php

namespace App\Http\Middleware;

use App\Support\Chain;
use Closure;
use Illuminate\Http\Request;

/**
 * Flow-only features on the Solana host (config solana_site.flow_only, docs/SOLANA-SITE.md): instead of the Flow page
 * (which would talk to Flow wallets and contracts) the visitor gets "This feature lives on Flow" with a link to the same
 * path on the Flow host. Other methods (form posts, API calls) get a 409 JSON answer with the same link.
 * Never runs on the Flow host.
 */
class FlowOnlyOnSolana
{
    public function handle(Request $request, Closure $next)
    {
        if (! Chain::isSolana($request) || ! Chain::isFlowOnlyPath($request)) {
            return $next($request);
        }
        // a Solana page registered on the same path (host-bound group or a sol* route name: Solana builders, market…)
        // wins over the Flow-only list
        $route = $request->route();
        if ($route instanceof \Illuminate\Routing\Route && ($route->getDomain() || preg_match('/^sol[.-]/', (string) $route->getName()))) {
            return $next($request);
        }

        $flowUrl = Chain::samePageOnFlow($request);
        if (! $request->isMethod('GET') && ! $request->isMethod('HEAD')) {
            return response()->json(['error' => 'flow_only', 'message' => 'This feature lives on Flow.', 'url' => $flowUrl], 409);
        }

        return response()->view('v2.flow-only', ['flowUrl' => $flowUrl, 'flowHost' => (string) parse_url(Chain::flowUrl(), PHP_URL_HOST)]);
    }
}
