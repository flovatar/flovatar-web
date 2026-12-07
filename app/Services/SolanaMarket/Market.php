<?php

namespace App\Services\SolanaMarket;

use App\Services\SolanaIslands\Decoder;
use App\Services\SolanaIslands\Pda;
use App\Services\SolanaIslands\Rpc;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;

/**
 * Reads the market straight from chain (no Tensor API, no key, no DB):
 *  - ĐUST listings: getProgramAccounts(TCMP, ListState discriminator + currency = Some(ĐUST mint)) — every TCMP listing
 *    priced in ĐUST, whichever site made it; kept when the asset is in one of our collections.
 *  - SOL (and any other) listings of our collections: every Core asset of each collection (owner bytes only), owners
 *    that are off the ed25519 curve (PDAs) are fetched; those owned by TCMP with the ListState discriminator are listings
 *    (a listed Core asset sits in Tensor's escrow: owner = its ListState PDA).
 *  - Activity: recent signatures of each collection account (TCMP's Core transfers touch it), with the TcompEvent of the
 *    noop CPI (list / delist = Maker event, buy = Taker event) and the outer TCMP instruction kind.
 */
class Market
{
    public function __construct(private Rpc $rpc) {}

    public static function make(): self
    {
        $url = (string) config('solana_market.rpc_url');

        return new self(new Rpc($url !== '' ? $url : \App\Chain\Solana\SolanaRpc::resolveUrl()));
    }

    /** The market's collections + the site's extra instances (SOLANA_CHAIN_EXTRA_PROGRAMS / builders) while the site data is on. */
    public function collections(): array
    {
        $own = (array) config('solana_market.collections');
        if (config('solana_chain.enabled')) {
            try {
                $own += \App\Chain\Solana\Addresses::extraCollections();
            } catch (\Throwable) {
            }
        }

        return $own;
    }

    /** Collection accounts (royalties, names), cached. */
    public function collectionInfo(): array
    {
        return Cache::remember('sol-market:collections:'.md5(json_encode($this->collections())), 300, function () {
            $out = [];
            foreach ($this->rpc->accounts(array_keys($this->collections())) as $addr => $a) {
                $c = $a && $a['owner'] === MarketDecoder::MPL_CORE ? MarketDecoder::core($a['data']) : null;
                $out[$addr] = ['kind' => $this->collections()[$addr], 'name' => $c['name'] ?? '', 'royalties' => $c['royalties'] ?? null];
            }

            return $out;
        });
    }

    public function pageConfig(): array
    {
        $info = $this->collectionInfo();

        return [
            'cluster' => (string) config('solana_market.cluster'),
            'program' => MarketDecoder::TCMP,
            'trading' => (bool) config('solana_market.trading'),
            'dust' => ['mint' => config('solana_market.dust.mint'), 'decimals' => 8, 'symbol' => 'ĐUST', 'tokenProgram' => config('solana_market.dust.token_program')],
            'treasury' => (string) config('solana_market.treasury'),
            'collections' => array_map(fn ($c) => ['kind' => $c['kind'], 'name' => $c['name'], 'royaltyBps' => $c['royalties']['basisPoints'] ?? 0,
                'creators' => array_column($c['royalties']['creators'] ?? [], 'address')], $info),
            'kinds' => config('solana_market.kinds'),
            'fees' => ['takerBps' => 200, 'brokerPct' => 50, 'makerBrokerPct' => 80],
        ];
    }

    /** Listed items of our collections. */
    public function listings(bool $fresh = false): array
    {
        $key = 'sol-market:listings:'.config('solana_market.cluster');
        if ($fresh) {
            Cache::forget($key);
        }

        if (config('solana_market.source') === 'index') {
            $indexed = \App\Chain\Solana\Listings::fromIndex($this);
            if ($indexed !== null) {
                return $indexed;
            }
        }

        return Cache::remember($key, max(5, (int) config('solana_market.listings_ttl')), fn () => $this->scan());
    }

    /** The chain scan without cache (sol:backfill --listings, App\Chain\Solana\Listings::sync). */
    public function scanFresh(): array
    {
        return $this->scan();
    }

    /** Card + listing fields from indexed rows (App\Chain\Solana\Listings::fromIndex): same shape as scan(). */
    public function cardFromIndex(string $asset, array $core, array $listState): array
    {
        $info = $this->collectionInfo();

        return $this->card($asset, $core, $info[$core['collection']] ?? null) + $this->listingFields($listState);
    }

    private function scan(): array
    {
        $colls = $this->collections();
        $states = [];
        // 1. every TCMP listing priced in ĐUST
        $mint = (string) config('solana_market.dust.mint');
        foreach ($this->rpc->programAccounts(MarketDecoder::TCMP, [
            ['memcmp' => ['offset' => 0, 'bytes' => Decoder::b58encode(MarketDecoder::LIST_STATE)]],
            ['memcmp' => ['offset' => 82, 'bytes' => '2']], // Option tag Some = 0x01
            ['memcmp' => ['offset' => 83, 'bytes' => $mint]],
        ]) as $addr => $d) {
            if ($l = MarketDecoder::listState($addr, $d)) {
                $states[$l['asset']] = $l;
            }
        }
        // 2. our collections' assets whose owner is a PDA: candidates for TCMP escrow
        $owners = [];
        foreach (array_keys($colls) as $coll) {
            $rows = $this->rpc->call('getProgramAccounts', [MarketDecoder::MPL_CORE, ['encoding' => 'base64', 'commitment' => 'confirmed',
                'dataSlice' => ['offset' => 1, 'length' => 32],
                'filters' => [['memcmp' => ['offset' => 0, 'bytes' => '2']], ['memcmp' => ['offset' => 33, 'bytes' => '3']], ['memcmp' => ['offset' => 34, 'bytes' => $coll]]]]], 60);
            foreach ((array) $rows as $row) {
                $raw = base64_decode((string) ($row['account']['data'][0] ?? ''));
                if (strlen($raw) === 32 && ! Pda::onCurve($raw)) {
                    $owners[Decoder::b58encode($raw)] = true;
                }
            }
        }
        foreach ($this->rpc->accounts(array_keys($owners)) as $addr => $a) {
            if ($a && $a['owner'] === MarketDecoder::TCMP && ($l = MarketDecoder::listState($addr, $a['data']))) {
                $states[$l['asset']] = $l;
            }
        }
        if (! $states) {
            return ['listings' => [], 'floor' => (object) [], 'updatedAt' => time()];
        }
        // 3. the assets themselves (collection check, name, attributes, royalties)
        $info = $this->collectionInfo();
        $out = [];
        foreach ($this->rpc->accounts(array_keys($states)) as $asset => $a) {
            $core = $a && $a['owner'] === MarketDecoder::MPL_CORE ? MarketDecoder::core($a['data']) : null;
            $l = $states[$asset];
            if (! $core || $core['kind'] !== 'asset' || ! isset($colls[$core['collection'] ?? '']) || $core['owner'] !== $l['listState']) {
                continue; // not ours, or a stale state
            }
            $out[] = $this->card($asset, $core, $info[$core['collection']] ?? null) + $this->listingFields($l);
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

        return ['listings' => $out, 'floor' => (object) $floor, 'updatedAt' => time()];
    }

    private function listingFields(array $l): array
    {
        $treasury = (string) config('solana_market.treasury');

        return ['listState' => $l['listState'], 'owner' => $l['owner'], 'amount' => $l['amount'], 'currency' => $l['currency'], 'expiry' => $l['expiry'],
            'expired' => $l['expiry'] > 0 && $l['expiry'] < time(), 'makerBroker' => $l['makerBroker'], 'rentPayer' => $l['rentPayer'],
            'privateTaker' => $l['privateTaker'], 'cosigner' => $l['cosigner'],
            'venue' => $l['makerBroker'] === $treasury ? 'flovatar' : ($l['makerBroker'] === null ? 'tcmp' : 'tensor')];
    }

    private function card(string $asset, array $core, ?array $coll): array
    {
        $roy = MarketDecoder::royalties($core, $coll ? ['royalties' => $coll['royalties']] : null);
        $attrs = $core['attributes'];

        return ['asset' => $asset, 'collection' => $core['collection'], 'kind' => $coll['kind'] ?? 'other', 'name' => $core['name'],
            'flowId' => (string) ($attrs['flow_id'] ?? ''), 'templateId' => (string) ($attrs['template_id'] ?? ''),
            'attributes' => (object) array_diff_key($attrs, ['flow_id' => 1, 'template_id' => 1]),
            'royaltyBps' => (int) $roy['basisPoints'], 'creators' => array_column($roy['creators'], 'address')];
    }

    /** One asset: its card + the listing if it sits in TCMP escrow. */
    public function item(string $asset): array
    {
        if (! Decoder::isAddress($asset)) {
            throw new InvalidArgumentException('bad address');
        }
        $a = $this->rpc->accounts([$asset])[$asset] ?? null;
        $core = $a && $a['owner'] === MarketDecoder::MPL_CORE ? MarketDecoder::core($a['data']) : null;
        if (! $core || $core['kind'] !== 'asset' || ! isset($this->collections()[$core['collection'] ?? ''])) {
            throw new InvalidArgumentException('unknown item');
        }
        $card = $this->card($asset, $core, $this->collectionInfo()[$core['collection']] ?? null);
        $listing = null;
        [$pda] = Pda::find(['list_state', Decoder::b58decode($asset)], MarketDecoder::TCMP);
        if ($core['owner'] === $pda) {
            $s = $this->rpc->accounts([$pda])[$pda] ?? null;
            $l = $s && $s['owner'] === MarketDecoder::TCMP ? MarketDecoder::listState($pda, $s['data']) : null;
            $listing = $l ? $this->listingFields($l) : null;
        }

        return $card + ['holder' => $listing['owner'] ?? $core['owner'], 'listing' => $listing];
    }

    /** What an address holds in our collections (unlisted) + its listings + SOL / ĐUST balances. */
    public function wallet(string $owner): array
    {
        if (! Decoder::isAddress($owner)) {
            throw new InvalidArgumentException('bad address');
        }
        $colls = $this->collections();
        $info = $this->collectionInfo();
        $items = [];
        foreach ($this->rpc->programAccounts(MarketDecoder::MPL_CORE, [['memcmp' => ['offset' => 1, 'bytes' => $owner]]]) as $addr => $d) {
            $core = MarketDecoder::core($d);
            if ($core && $core['kind'] === 'asset' && $core['owner'] === $owner && isset($colls[$core['collection'] ?? ''])) {
                $items[] = $this->card($addr, $core, $info[$core['collection']] ?? null);
            }
        }
        usort($items, fn ($a, $b) => [$a['kind'], (float) ($a['flowId'] ?: 0)] <=> [$b['kind'], (float) ($b['flowId'] ?: 0)]);
        $mine = array_values(array_filter($this->listings()['listings'], fn ($l) => $l['owner'] === $owner));
        $dust = '0';
        $res = $this->rpc->call('getTokenAccountsByOwner', [$owner, ['mint' => (string) config('solana_market.dust.mint')], ['encoding' => 'jsonParsed', 'commitment' => 'confirmed']]);
        foreach ((array) ($res['value'] ?? []) as $v) {
            $dust = bcadd($dust, (string) ($v['account']['data']['parsed']['info']['tokenAmount']['amount'] ?? '0'));
        }

        return ['address' => $owner, 'items' => $items, 'listings' => $mine, 'dust' => $dust,
            'balance' => (int) (($this->rpc->call('getBalance', [$owner, ['commitment' => 'confirmed']])['value'] ?? 0))];
    }

    /** Recent list / delist / buy events of our collections (newest first). */
    public function activity(): array
    {
        return Cache::remember('sol-market:activity:'.config('solana_market.cluster'), max(10, (int) config('solana_market.activity_ttl')), function () {
            $sigs = [];
            foreach (array_keys($this->collections()) as $coll) {
                foreach ((array) $this->rpc->call('getSignaturesForAddress', [$coll, ['limit' => 25, 'commitment' => 'confirmed']]) as $s) {
                    if (empty($s['err'])) {
                        $sigs[$s['signature']] = (int) ($s['blockTime'] ?? 0);
                    }
                }
            }
            arsort($sigs);
            $events = [];
            foreach (array_slice($sigs, 0, 40, true) as $sig => $time) {
                try {
                    $tx = $this->rpc->call('getTransaction', [$sig, ['encoding' => 'json', 'maxSupportedTransactionVersion' => 0, 'commitment' => 'confirmed']]);
                } catch (\Throwable $e) {
                    continue;
                }
                foreach ($this->eventsOf($tx) as $e) {
                    $events[] = $e + ['signature' => $sig, 'time' => $time];
                }
            }

            return ['events' => $events];
        });
    }

    /** TCMP events of one getTransaction(json) result. */
    public function eventsOf(?array $tx): array
    {
        if (! $tx) {
            return [];
        }
        $msg = $tx['transaction']['message'] ?? [];
        $keys = array_merge((array) ($msg['accountKeys'] ?? []), (array) ($tx['meta']['loadedAddresses']['writable'] ?? []), (array) ($tx['meta']['loadedAddresses']['readonly'] ?? []));
        $all = [];
        foreach ((array) ($msg['instructions'] ?? []) as $ix) {
            $all[] = $ix;
        }
        foreach ((array) ($tx['meta']['innerInstructions'] ?? []) as $inner) {
            foreach ((array) ($inner['instructions'] ?? []) as $ix) {
                $all[] = $ix;
            }
        }
        $kinds = [];
        $events = [];
        foreach ($all as $ix) {
            if (($keys[$ix['programIdIndex'] ?? -1] ?? '') !== MarketDecoder::TCMP) {
                continue;
            }
            try {
                $data = Decoder::b58decode((string) ($ix['data'] ?? ''));
            } catch (InvalidArgumentException) {
                continue;
            }
            $k = MarketDecoder::IX[substr($data, 0, 8)] ?? null;
            if ($k) {
                $kinds[] = $k;
            } elseif ($e = MarketDecoder::event($data)) {
                $events[] = $e;
            }
        }
        $colls = $this->collections();
        $out = [];
        foreach ($events as $i => $e) {
            $type = $e['type'] === 'taker' ? 'buy' : (in_array('delist', $kinds, true) ? 'delist' : (in_array('edit', $kinds, true) ? 'edit' : 'list'));
            $out[] = ['type' => $type, 'asset' => $e['asset'], 'who' => $e['who'], 'amount' => $e['amount'], 'currency' => $e['currency']];
        }

        return $out;
    }
}
