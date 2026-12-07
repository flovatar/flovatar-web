<?php

namespace App\Http\Controllers\Solana;

use App\Chain\Solana\Art;
use App\Chain\Solana\Reader;
use App\Chain\Solana\SolSite;
use App\Http\Controllers\Controller;
use App\Support\Chain;
use Illuminate\Http\Request;
use Throwable;

/**
 * /collection/{base58} on the Solana host: what a Solana wallet holds (live, DAS + raw reads), hosts with their worn
 * Flobits, and the "Still on Flow: N → Portal" box for the Flow address the visitor names (?flow=0x…, remembered by the
 * page in localStorage) — the crossed items sit in the Portal vault on Flow, so they don't count there any more.
 * /my-collection sends a connected wallet to its own page (client side: window.FlovatarWallet).
 */
class CollectionController extends Controller
{
    public function show(Request $r, string $address)
    {
        $error = null;
        $wallet = ['items' => [], 'listed' => [], 'count' => 0];
        try {
            $wallet = Reader::make()->wallet($address);
        } catch (Throwable $e) {
            report($e);
            $error = 'Solana is not answering right now. Try again in a moment.';
        }
        $flowAddress = strtolower(trim((string) $r->query('flow', '')));
        $flow = preg_match('/^0x[0-9a-f]{16}$/', $flowAddress) ? Reader::flowHoldings($flowAddress) + ['address' => $flowAddress] : null;
        foreach ($wallet['items'] as $kind => &$list) {
            foreach ($list as &$a) {
                $prog = $a['program'] ?? null;
                $a['image'] = $kind === 'flobit' ? Art::templateImage($a['template_id'], $prog) : Art::itemImage($kind, $a['flow_id'], true, Art::originFor($prog) === '', $a['image'] ?? null, $prog);
                // packs have no item page on this host: the market page of the asset (any asset), else the explorer
                $a['url'] = $kind === 'pack'
                    ? (\App\Chain\Solana\SolSite::marketEnabled() ? '/market/item/'.$a['address'] : \App\Chain\Solana\SolSite::explorer('address', $a['address']))
                    : '/'.(['flovatar' => 'flovatars', 'flobot' => 'flobots', 'flobit' => 'components', 'collectible' => 'collectibles'][$kind] ?? $kind).'/'.$a['flow_id'];
            }
            unset($a);
        }
        unset($list);

        return response()->view('sol-site.collection', [
            'address' => $address,
            'wallet' => $wallet,
            'error' => $error,
            'flow' => $flow,
            'portalUrl' => Chain::portalUrl(),
            'flowUrl' => Chain::flowUrl(),
            'labels' => (array) config('solana_chain.kind_labels'),
            'client' => SolSite::clientConfig(['collection' => $address]),
        ]);
    }

    public function mine()
    {
        return response()->view('sol-site.my-collection', ['client' => SolSite::clientConfig()]);
    }
}
