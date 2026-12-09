<?php

namespace App\Support;

use App\Chain\CrossChainMap;
use App\Chain\Solana\Addresses;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Flow-host side of the cross-chain UX (plan §3; docs/SOLANA-SITE.md §Flow host: links to Solana). Off unless
 * SOLANA_FLOW_CROSSLINKS=true (and the Solana host is configured): with it off the Flow host is byte-identical.
 *
 *  moved($kind, $ids)   which of these Flow ids crossed to Solana → their Solana item URLs. One query on the sol_assets
 *                       index (live, not burnt), no RPC: the Flow host needs the same index (shared DB or its own
 *                       `sol:backfill` + webhook).
 *  linked($flow)        Solana wallets a Flow address sent items to through the Portal (Portal service /history +
 *                       /job/{id}: sender → solanaAddress, crossings that reached the mint step) and the live items each
 *                       holds now (sol_assets). Cached 10 min; Portal down → none.
 */
class FlowCrosslinks
{
    public const KINDS = ['flovatar', 'flobit', 'flobot', 'collectible', 'pack'];

    /** Portal job states after the Flow lock was verified (the items were sent to that Solana wallet). */
    public const SENT_STATES = ['funded', 'minting', 'done', 'waiting_host'];

    public static function enabled(): bool
    {
        return (bool) config('solana_site.flow_crosslinks', false) && Chain::solanaSiteConfigured();
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, string> flow_id => Solana item URL
     */
    public static function moved(string $kind, array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('strval', $ids), fn ($i) => preg_match('/^\d{1,20}$/', $i))));
        if (! in_array($kind, self::KINDS, true) || ! $ids) {
            return [];
        }
        sort($ids);
        $ids = array_slice($ids, 0, 200);

        return Cache::remember('xlinks:moved:'.$kind.':'.md5(implode(',', $ids)), 60, function () use ($kind, $ids) {
            try {
                $hits = DB::table('sol_assets')->where('kind', $kind)->whereIn('flow_id', $ids)->where('burnt', false)->pluck('flow_id');
            } catch (Throwable) {
                return []; // no index on this host
            }
            $out = [];
            foreach ($hits as $id) {
                $url = CrossChainMap::itemUrl($kind, (string) $id, Chain::SOLANA);
                if ($url !== null) {
                    $out[(string) $id] = $url;
                }
            }
            ksort($out);

            return $out;
        });
    }

    /** @return list<array{address: string, items: int, url: string}> */
    public static function linked(string $flowAddress): array
    {
        $flow = strtolower(trim($flowAddress));
        if (! preg_match('/^0x[0-9a-f]{16}$/', $flow)) {
            return [];
        }

        return Cache::remember('xlinks:linked:'.$flow, 600, function () use ($flow) {
            $wallets = self::portalWallets($flow);
            if (! $wallets) {
                return [];
            }
            try {
                $counts = DB::table('sol_assets')->whereIn('owner', $wallets)->where('burnt', false)
                    ->groupBy('owner')->selectRaw('owner, count(*) as n')->pluck('n', 'owner')->all();
            } catch (Throwable) {
                $counts = [];
            }
            $origin = Chain::solanaUrl();
            $out = [];
            foreach ($wallets as $w) {
                $out[] = ['address' => $w, 'items' => (int) ($counts[$w] ?? 0), 'url' => $origin.'/collection/'.$w.'?flow='.$flow];
            }

            return $out;
        });
    }

    /** Distinct Solana wallets this Flow address sent items to (newest first, max 5). */
    private static function portalWallets(string $flow): array
    {
        $api = rtrim((string) config('solana_packs.portal_api'), '/');
        if ($api === '') {
            return [];
        }
        try {
            $jobs = Http::timeout(5)->acceptJson()->get($api.'/history', ['flow' => $flow])->throw()->json();
            $wallets = [];
            foreach (array_slice(is_array($jobs) ? $jobs : [], 0, 8) as $j) { // newest 8 crossings (one /job call each, cached 10 min)
                if (! is_array($j) || ! in_array($j['state'] ?? '', self::SENT_STATES, true) || ! preg_match('/^[0-9a-f]{32}([0-9a-f]{32})?$/', (string) ($j['job'] ?? ''))) {
                    continue;
                }
                $v = Http::timeout(5)->acceptJson()->get($api.'/job/'.$j['job'])->json();
                $to = (string) ($v['solanaAddress'] ?? '');
                if (strtolower((string) ($v['sender'] ?? '')) === $flow && Addresses::isAddress($to) && ! in_array($to, $wallets, true)) {
                    $wallets[] = $to;
                    if (count($wallets) >= 5) {
                        break;
                    }
                }
            }

            return $wallets;
        } catch (Throwable) {
            return [];
        }
    }
}
