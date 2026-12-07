<?php

namespace App\Chain\Solana;

use App\Models\SolAsset;
use App\Models\SolListing;
use App\Services\SolanaIslands\Decoder;
use App\Services\SolanaIslands\Pda;
use App\Services\SolanaMarket\Market;
use App\Services\SolanaMarket\MarketDecoder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Market listings in the read model (docs/SOLANA-SITE.md §F5): sol_listings mirrors the Tensor Marketplace (TCMP)
 * listings of our collections, so /market can read a table instead of scanning every asset owner (the chain scan stays
 * the fallback). A listed Core asset sits in TCMP escrow: its owner is the ListState PDA ["list_state", asset].
 *  - sync(): full refresh from the chain scan (sol:backfill --listings, schedule).
 *  - syncAsset(): one asset after a webhook delivery (list / edit / buy / delist).
 *  - fromIndex(): the /market listings payload (same shape as Market::listings()) or null when the index is not usable.
 */
class Listings
{
    public const SYNC_MARK = 'sol-listings:synced-at';

    public function __construct(private Market $market) {}

    public static function make(): self
    {
        return new self(Market::make());
    }

    public static function listStatePda(string $asset): string
    {
        return Cache::rememberForever('sol-pda:list_state:'.$asset, fn () => Pda::find(['list_state', Decoder::b58decode($asset)], MarketDecoder::TCMP)[0]);
    }

    /** @return array{listed: int, removed: int} */
    public function sync(): array
    {
        $scan = $this->market->scanFresh();
        $seen = [];
        foreach ($scan['listings'] as $l) {
            $this->store($l);
            $seen[] = $l['asset'];
        }
        $gone = SolListing::whereNotIn('asset_address', $seen ?: ['-'])->pluck('asset_address')->all();
        SolListing::whereIn('asset_address', $gone)->delete();
        SolAsset::whereIn('address', $gone)->where('holder', 'listing')->update(['holder' => 'wallet']);
        Cache::forever(self::SYNC_MARK, time());

        return ['listed' => count($seen), 'removed' => count($gone)];
    }

    /** Re-read one asset's listing (after a TCMP transaction touched it). Returns true when it is listed now. */
    public function syncAsset(string $asset): bool
    {
        try {
            $item = $this->market->item($asset);
        } catch (Throwable) {
            SolListing::where('asset_address', $asset)->delete();

            return false;
        }
        if (! ($item['listing'] ?? null)) {
            SolListing::where('asset_address', $asset)->delete();
            SolAsset::where('address', $asset)->where('holder', 'listing')->update(['holder' => 'wallet', 'owner' => $item['holder'] ?? null]);

            return false;
        }
        $this->store($item + $item['listing']);
        if (Cache::has(self::SYNC_MARK)) {
            Cache::forever(self::SYNC_MARK, time());
        }

        return true;
    }

    private function store(array $l): void
    {
        SolListing::updateOrCreate(['asset_address' => $l['asset']], [
            'list_state' => $l['listState'],
            'kind' => $l['kind'] ?? null,
            'flow_id' => preg_match('/^\d{1,20}$/', (string) ($l['flowId'] ?? '')) ? $l['flowId'] : null,
            'seller' => $l['owner'],
            'currency' => $l['currency'],
            'amount' => (string) $l['amount'],
            'maker_broker' => $l['makerBroker'],
            'expiry' => ($l['expiry'] ?? 0) > 0 ? Carbon::createFromTimestamp((int) $l['expiry']) : null,
            'chain_seen_at' => Carbon::now(),
            'data' => ['name' => $l['name'] ?? '', 'collection' => $l['collection'] ?? null, 'templateId' => $l['templateId'] ?? '',
                'attributes' => (array) ($l['attributes'] ?? []), 'rentPayer' => $l['rentPayer'] ?? null,
                'privateTaker' => $l['privateTaker'] ?? null, 'cosigner' => $l['cosigner'] ?? null],
        ]);
        SolAsset::where('address', $l['asset'])->update(['holder' => 'listing', 'owner' => $l['listState']]);
    }

    /** Market::listings() shape from sol_listings, or null (never synced / stale without a webhook). */
    public static function fromIndex(Market $market): ?array
    {
        $mark = Cache::get(self::SYNC_MARK);
        if (! $mark) {
            return null;
        }
        $fresh = time() - (int) $mark < max(30, (int) config('solana_market.index_max_age', 900));
        if (! $fresh && (string) config('solana_chain.webhook_secret') === '') {
            return null;
        }
        $mint = (string) config('solana_market.dust.mint');
        $out = [];
        foreach (SolListing::all() as $row) {
            $d = (array) ($row->data ?? []);
            $attrs = (array) ($d['attributes'] ?? []);
            $attrs['flow_id'] = (string) $row->flow_id;
            if (($d['templateId'] ?? '') !== '') {
                $attrs['template_id'] = (string) $d['templateId'];
            }
            $core = ['collection' => $d['collection'] ?? Addresses::collectionOf((string) $row->kind), 'name' => (string) ($d['name'] ?? ''), 'attributes' => $attrs];
            $state = ['listState' => $row->list_state, 'owner' => $row->seller, 'amount' => (string) $row->amount, 'currency' => $row->currency,
                'expiry' => $row->expiry ? $row->expiry->getTimestamp() : 0, 'makerBroker' => $row->maker_broker, 'rentPayer' => $d['rentPayer'] ?? null,
                'privateTaker' => $d['privateTaker'] ?? null, 'cosigner' => $d['cosigner'] ?? null];
            $out[] = $market->cardFromIndex($row->asset_address, $core, $state);
        }
        $floor = [];
        foreach ($out as $l) {
            if ($l['expired']) {
                continue;
            }
            $cur = $l['currency'] === null ? 'sol' : ($l['currency'] === $mint ? 'dust' : 'other');
            $f = &$floor[$l['kind']][$cur];
            if ($f === null || bccomp($l['amount'], $f) < 0) {
                $f = $l['amount'];
            }
            unset($f);
        }
        usort($out, fn ($a, $b) => [$a['kind'], strlen($a['amount']), $a['amount']] <=> [$b['kind'], strlen($b['amount']), $b['amount']]);

        return ['listings' => $out, 'floor' => (object) $floor, 'updatedAt' => (int) $mark, 'source' => 'index'];
    }
}
