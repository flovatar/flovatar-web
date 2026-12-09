<?php

namespace App\Chain;

use App\Chain\Solana\Addresses;
use App\Chain\Solana\ChainReader;
use App\Support\Chain;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The flow_id <-> mint map between the two chains (docs/SOLANA-SITE.md §F2): an item keeps its Flow id on Solana
 * (Portal claim 1:1, new Solana mints continue the Flow sequence) and its Solana address is the PDA
 * ["asset", kind, flow_id] of the flovatar program, so the map is deterministic; sol_assets (indexer) says whether
 * that asset exists now.
 *
 *  chainOf($kind, $flowId, $live = false)  'solana' (live asset on Solana) | 'flow' (a Flow row and no Solana asset)
 *                                          | null (unknown id). $live = also read the PDA from chain when the index
 *                                          has no row (one RPC call, cached 60 s) — use it on item pages, not in lists.
 *  mintOf($kind, $flowId)                  Solana asset address (whether minted or not)
 *  flowIdOf($address)                      ['kind' => …, 'flow_id' => …] of a Solana asset address, or null
 *  itemUrl($kind, $flowId, ?$chain)        absolute item URL on the host of that chain (default: where it lives now)
 * Kinds: flovatar, flobit (Flow "components"), flobot, collectible, pack.
 */
class CrossChainMap
{
    public const FLOW_TABLES = ['flovatar' => 'flovatars', 'flobit' => 'flovatar_components', 'flobot' => 'flobots', 'collectible' => 'dust_collectibles', 'pack' => 'packs'];

    public const ITEM_PATHS = ['flovatar' => 'flovatars', 'flobit' => 'components', 'flobot' => 'flobots', 'collectible' => 'collectibles', 'pack' => 'packs'];

    public static function chainOf(string $kind, int|string $flowId, bool $live = false): ?string
    {
        $flowId = (string) $flowId;
        if (! isset(self::FLOW_TABLES[$kind]) || ! preg_match('/^\d{1,20}$/', $flowId)) {
            return null;
        }

        return Cache::remember('xchain:'.$kind.':'.$flowId.':'.($live ? 1 : 0), 60, function () use ($kind, $flowId, $live) {
            try {
                $row = DB::table('sol_assets')->where('kind', $kind)->where('flow_id', $flowId)->first(['burnt']);
            } catch (Throwable) {
                $row = null;
            }
            if ($row && ! $row->burnt) {
                return Chain::SOLANA;
            }
            if (! $row && $live && (string) config('solana_chain.flovatar_program') !== '') {
                try {
                    if (ChainReader::make()->asset(Addresses::asset($kind, $flowId))) {
                        return Chain::SOLANA;
                    }
                } catch (Throwable) {
                    // chain unreachable: fall back to the Flow row
                }
            }
            try {
                $onFlow = DB::table(FlowCatalog::table(self::FLOW_TABLES[$kind]))->where('flow_id', $flowId)->exists();
            } catch (Throwable) {
                $onFlow = false;
            }

            return $onFlow ? Chain::FLOW : null;
        }) ?: null;
    }

    public static function mintOf(string $kind, int|string $flowId): ?string
    {
        if (! isset(self::FLOW_TABLES[$kind]) || ! preg_match('/^\d{1,20}$/', (string) $flowId)) {
            return null;
        }
        try {
            return Addresses::asset($kind, (string) $flowId);
        } catch (Throwable) {
            return null;
        }
    }

    /** @return array{kind: string, flow_id: string}|null */
    public static function flowIdOf(string $address): ?array
    {
        if (! Addresses::isAddress($address)) {
            return null;
        }
        try {
            $row = DB::table('sol_assets')->where('address', $address)->first(['kind', 'flow_id']);
        } catch (Throwable) {
            return null;
        }

        return $row ? ['kind' => (string) $row->kind, 'flow_id' => (string) $row->flow_id] : null;
    }

    public static function itemUrl(string $kind, int|string $flowId, ?string $chain = null): ?string
    {
        $chain ??= self::chainOf($kind, $flowId);
        if ($chain === null || ! isset(self::ITEM_PATHS[$kind])) {
            return null;
        }
        $origin = $chain === Chain::SOLANA ? Chain::solanaUrl() : Chain::flowUrl();

        return $origin === '' ? null : $origin.'/'.self::ITEM_PATHS[$kind].'/'.$flowId;
    }
}
