<?php

namespace App\Http\Controllers;

use App\Support\Chain;
use App\Support\FlowCrosslinks;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Flow host → Solana links (App\Support\FlowCrosslinks; SOLANA_FLOW_CROSSLINKS). JSON for the Flow pages' small script
 * (partials/flow-crosslinks): read-only, index only, never on the Solana host.
 *
 *   GET /api/crosslinks/moved?kind=flovatar&ids=1,2,3   {moved: {flow_id: solana item url}}  (≤ 200 ids)
 *   GET /api/crosslinks/linked/{0x…}                     {flow, wallets: [{address, items, url}]}
 */
class FlowCrosslinksController extends Controller
{
    private function guard(Request $request): void
    {
        abort_unless(FlowCrosslinks::enabled() && ! Chain::isSolana($request), 404);
    }

    public function moved(Request $request): JsonResponse
    {
        $this->guard($request);
        $kind = (string) $request->query('kind', 'flovatar');
        $ids = array_slice(explode(',', (string) $request->query('ids', '')), 0, 200);

        return response()->json(['kind' => $kind, 'moved' => (object) FlowCrosslinks::moved($kind, $ids)])
            ->header('Cache-Control', 'public, max-age=60');
    }

    public function linked(Request $request, string $address): JsonResponse
    {
        $this->guard($request);

        return response()->json(['flow' => strtolower($address), 'wallets' => FlowCrosslinks::linked($address)])
            ->header('Cache-Control', 'public, max-age=300');
    }
}
