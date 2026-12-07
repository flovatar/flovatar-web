<?php

namespace App\Chain\Solana;

use App\Models\SolEvent;
use App\Services\SolanaIslands\Decoder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Past history for the Solana site (`sol:backfill --events`, docs/SOLANA-SITE.md §Past history): walks
 * getSignaturesForAddress of the flovatar program and of every configured collection, reads each transaction
 * (getTransaction, json) and writes what happened to our items into sol_events (source `backfill`), so the activity
 * pages and the Portal arrivals are not empty for the time before the Helius webhook.
 *
 * - Idempotent: sol_events is unique on (signature, asset, type) and a signature already in sol_events is not read
 *   again. Resumable: one cursor row per address (sol_backfill_cursors): the walk back continues from `before`; a later
 *   run first reads what came after `newest`. Rate-limited: a pause between RPC calls (`rate` calls/s) and a page budget
 *   per run; 429 / unreachable answers are retried with backoff.
 * - What is read from a transaction (no current state is touched: sol_assets stays the webhook's / backfill's job):
 *   Anchor events of the flovatar program (`Minted` asset + owner + kind + flow id, `PackOpened`, `Equipped`,
 *   `Claimed[Attested]` without a mint = a ĐUST crossing) and mpl-core instructions, outer and inner (TransferV1 →
 *   new owner = account 4, BurnV1, CreateV2 → owner = account 4 or the payer). The type of the transaction comes from
 *   its logs (Indexer::eventType: claim, open_pack, equip, buy, list, …). Assets that are not ours are skipped.
 */
class EventBackfill
{
    public const MPL_CORE = 'CoREENxT6tW1HoK8ypY1SxRMZTcVPm7R94rH4PZNhX7d';

    private const CORE_TRANSFER_V1 = 14;

    private const CORE_BURN_V1 = 12;

    private const CORE_CREATE_V2 = 20;

    /** @var array<string, string> event discriminator => name */
    private static array $events = [];

    /** @var array<string, true> signatures handled in this run */
    private array $seen = [];

    /** @var callable(float): void */
    private $sleep;

    private int $calls = 0;

    public function __construct(private SolanaRpc $rpc, private float $rate = 8.0, private int $pageSize = 1000, ?callable $sleep = null)
    {
        $this->sleep = $sleep ?? fn (float $s) => usleep((int) round($s * 1e6));
    }

    public static function make(float $rate = 8.0, int $pageSize = 1000): self
    {
        return new self(SolanaRpc::make(), $rate, $pageSize);
    }

    /** Program first (claims, equips, packs), then the collections (transfers, market, burns). */
    public static function addresses(): array
    {
        return array_values(array_unique(array_filter(array_merge([Addresses::program()], array_keys(Addresses::collections())), fn ($a) => Addresses::isAddress($a))));
    }

    /**
     * @param  int  $maxPages  signature pages (of $pageSize) read in this run, over all addresses
     * @return array{signatures: int, transactions: int, events: int, pages: int, done: array<string, bool>}
     */
    public function run(int $maxPages = 20, ?array $addresses = null, ?callable $log = null): array
    {
        $log ??= fn () => null;
        $stats = ['signatures' => 0, 'transactions' => 0, 'events' => 0, 'pages' => 0, 'done' => []];
        foreach ($addresses ?? self::addresses() as $address) {
            $cur = $this->cursor($address);
            // 1) once the walk back is complete: what came after the newest signature (before that, the walk back
            //    still has to reach `newest`'s past, and new signatures wait for the run after it completes)
            if ($cur->done && $cur->newest && $stats['pages'] < $maxPages) {
                $before = null;
                $first = null;
                while ($stats['pages'] < $maxPages) {
                    $page = $this->signatures($address, ['until' => $cur->newest] + ($before ? ['before' => $before] : []));
                    $stats['pages']++;
                    if (! $page) {
                        break;
                    }
                    $first ??= $page[0]['signature'];
                    $this->page($page, $stats, $cur);
                    $before = end($page)['signature'];
                    if (count($page) < $this->pageSize) {
                        break;
                    }
                }
                if ($first) {
                    $cur->newest = $first;
                    $this->save($cur);
                }
            }
            // 2) the walk back to the address's first transaction
            while (! $cur->done && $stats['pages'] < $maxPages) {
                $page = $this->signatures($address, $cur->before ? ['before' => $cur->before] : []);
                $stats['pages']++;
                if ($page && ! $cur->newest) {
                    $cur->newest = $page[0]['signature'];
                }
                if ($page) {
                    $this->page($page, $stats, $cur);
                    $cur->before = end($page)['signature'];
                }
                if (count($page) < $this->pageSize) {
                    $cur->done = true;
                }
                $this->save($cur); // after every page: an interrupted run resumes here
            }
            $stats['done'][$address] = (bool) $cur->done;
            $log(sprintf('%s: %s, %d signatures, %d events so far', $address, $cur->done ? 'complete' : 'more to read', $cur->signatures, $cur->events));
        }
        $stats['rpc_calls'] = $this->calls;

        return $stats;
    }

    /** Events (rows for sol_events) of one getTransaction result. Public + static for the tests. */
    public static function parse(array $tx, ?callable $known = null): array
    {
        $known ??= fn (array $addresses) => [];
        $sig = (string) ($tx['transaction']['signatures'][0] ?? '');
        if ($sig === '' || ($tx['meta']['err'] ?? null) !== null) {
            return [];
        }
        $msg = $tx['transaction']['message'] ?? [];
        $keys = array_merge(array_map(fn ($k) => is_array($k) ? (string) ($k['pubkey'] ?? '') : (string) $k, (array) ($msg['accountKeys'] ?? [])),
            (array) ($tx['meta']['loadedAddresses']['writable'] ?? []), (array) ($tx['meta']['loadedAddresses']['readonly'] ?? []));
        $logs = (array) ($tx['meta']['logMessages'] ?? []);
        $type = Indexer::eventType('', implode("\n", $logs));
        $time = isset($tx['blockTime']) ? (int) $tx['blockTime'] : null;
        $slot = isset($tx['slot']) ? (int) $tx['slot'] : null;
        $kindName = fn (int $k) => Addresses::kindName($k & 0x7f);

        $out = []; // asset (or '' for ĐUST) => row; the first (most specific) row of an asset wins
        $put = function (string $asset, string $etype, ?string $kind, ?string $flowId, ?string $owner, array $extra = []) use (&$out) {
            $k = $asset.'|'.$etype;
            if ($asset !== '' && ! isset($out[$k])) {
                foreach ($out as $row) {
                    if ($row['asset_address'] === $asset) {
                        return;
                    }
                }
            }
            $out[$k] ??= ['asset_address' => $asset !== '' ? $asset : null, 'type' => $etype, 'kind' => $kind, 'flow_id' => $flowId, 'owner' => $owner, 'extra' => $extra];
        };

        // Anchor events of the flovatar program
        $minted = [];
        $claims = [];
        $equips = [];
        foreach ($logs as $l) {
            if (! str_starts_with($l, 'Program data: ')) {
                continue;
            }
            $b = base64_decode(substr($l, 14), true);
            if ($b === false || strlen($b) < 8) {
                continue;
            }
            $name = self::eventName(substr($b, 0, 8));
            if ($name === 'Minted' && strlen($b) >= 81) {
                $minted[] = ['kind' => ord($b[8]), 'flow_id' => self::u64(substr($b, 9, 8)), 'asset' => Decoder::b58encode(substr($b, 17, 32)), 'owner' => Decoder::b58encode(substr($b, 49, 32))];
            } elseif ($name === 'PackOpened' && strlen($b) >= 80) {
                $put(Decoder::b58encode(substr($b, 8, 32)), 'open_pack', 'pack', self::u64(substr($b, 40, 8)), Decoder::b58encode(substr($b, 48, 32)));
            } elseif ($name === 'Equipped' && strlen($b) >= 73) {
                $equips[] = ['host' => Decoder::b58encode(substr($b, 8, 32)), 'flobit' => Decoder::b58encode(substr($b, 40, 32)), 'on' => ord($b[72]) === 1];
            } elseif ($name === 'ClaimedAttested' && strlen($b) >= 121) {
                $claims[] = ['kind' => ord($b[40]), 'flow_id' => self::u64(substr($b, 41, 8)), 'recipient' => Decoder::b58encode(substr($b, 49, 32))];
            } elseif ($name === 'Claimed' && strlen($b) >= 93) {
                $claims[] = ['kind' => ord($b[44]), 'flow_id' => self::u64(substr($b, 45, 8)), 'recipient' => Decoder::b58encode(substr($b, 61, 32)), 'amount' => self::u64(substr($b, 53, 8))];
            }
        }

        // mpl-core instructions (outer + inner): owner changes, burns, creations
        $core = [];
        $ixs = (array) ($msg['instructions'] ?? []);
        foreach ((array) ($tx['meta']['innerInstructions'] ?? []) as $g) {
            foreach ((array) ($g['instructions'] ?? []) as $ix) {
                $ixs[] = $ix;
            }
        }
        foreach ($ixs as $ix) {
            if (($keys[$ix['programIdIndex'] ?? -1] ?? '') !== self::MPL_CORE) {
                continue;
            }
            $data = Decoder::b58decode((string) ($ix['data'] ?? ''));
            $acc = array_map(fn ($i) => $keys[$i] ?? '', (array) ($ix['accounts'] ?? []));
            $op = $data !== '' ? ord($data[0]) : -1;
            if ($op === self::CORE_TRANSFER_V1 && isset($acc[4])) {
                $core[$acc[0]] = (($core[$acc[0]]['op'] ?? '') === 'create' ? $core[$acc[0]] : ['op' => 'transfer']) + ['owner' => null];
                $core[$acc[0]]['owner'] = $acc[4];
            } elseif ($op === self::CORE_BURN_V1 && isset($acc[0])) {
                $core[$acc[0]] = ['op' => 'burn', 'owner' => null, 'collection' => $acc[1] ?? null];
            } elseif ($op === self::CORE_CREATE_V2 && isset($acc[0])) {
                $owner = ($acc[4] ?? self::MPL_CORE) !== self::MPL_CORE ? $acc[4] : ($acc[3] ?? null);
                $core[$acc[0]] = ['op' => 'create', 'owner' => $owner, 'collection' => $acc[1] ?? null];
            }
        }

        $mintType = in_array($type, ['claim', 'open_pack'], true) ? $type : 'mint';
        foreach ($minted as $m) {
            $put($m['asset'], $mintType, $kindName($m['kind']), $m['flow_id'], $m['owner']);
        }
        $mintedIds = array_map(fn ($m) => ($m['kind'] & 0x7f).':'.$m['flow_id'], $minted);
        foreach ($claims as $c) {
            if (! in_array(($c['kind'] & 0x7f).':'.$c['flow_id'], $mintedIds, true) && $kindName($c['kind']) === null) {
                $put('', 'dust_claim', 'dust', null, $c['recipient'], isset($c['amount']) ? ['amount_e8' => $c['amount']] : []);
            }
        }

        // the rest needs to know which accounts are our items
        $rest = array_values(array_unique(array_merge(array_column($equips, 'flobit'), array_keys($core))));
        $rows = $rest ? $known($rest) : [];
        foreach ($equips as $e) {
            $r = $rows[$e['flobit']] ?? null;
            $put($e['flobit'], $e['on'] ? 'equip' : 'unequip', $r['kind'] ?? 'flobit', $r['flow_id'] ?? null,
                $e['on'] ? Addresses::equip($e['host']) : ($core[$e['flobit']]['owner'] ?? null), ['host' => $e['host']]);
        }
        foreach ($core as $asset => $c) {
            $r = $rows[$asset] ?? null;
            $kind = $r['kind'] ?? Addresses::kindOfCollection($c['collection'] ?? null);
            if (! $kind) {
                continue; // not one of ours
            }
            $etype = match ($c['op']) {
                'burn' => 'burn',
                'create' => $mintType,
                default => in_array($type, ['buy', 'list', 'delist', 'edit', 'equip', 'unequip', 'open_pack'], true) ? $type : 'transfer',
            };
            $put($asset, $etype, $kind, $r['flow_id'] ?? null, $c['owner']);
        }

        return array_map(fn ($row) => $row + ['signature' => $sig, 'slot' => $slot, 'block_time' => $time], array_values($out));
    }

    // ------------------------------------------------------------------ internals

    private function page(array $page, array &$stats, object $cur): void
    {
        $sigs = array_values(array_filter($page, fn ($s) => ($s['err'] ?? null) === null && isset($s['signature'])));
        $stats['signatures'] += count($page);
        $cur->signatures += count($page);
        $have = SolEvent::whereIn('signature', array_column($sigs, 'signature'))->pluck('signature')->flip()->all();
        foreach ($sigs as $s) {
            $sig = (string) $s['signature'];
            if (isset($this->seen[$sig]) || isset($have[$sig])) {
                continue;
            }
            $this->seen[$sig] = true;
            $tx = $this->call('getTransaction', [$sig, ['encoding' => 'json', 'maxSupportedTransactionVersion' => 0, 'commitment' => 'confirmed']]);
            if (! is_array($tx)) {
                continue;
            }
            $stats['transactions']++;
            $tx['blockTime'] ??= $s['blockTime'] ?? null;
            foreach (self::parse($tx, fn (array $a) => self::knownAssets($a)) as $e) {
                try {
                    $row = SolEvent::firstOrCreate(
                        ['signature' => $e['signature'], 'asset_address' => $e['asset_address'], 'type' => $e['type']],
                        ['slot' => $e['slot'], 'block_time' => $e['block_time'] ? Carbon::createFromTimestamp($e['block_time']) : null, 'kind' => $e['kind'],
                            'flow_id' => $e['flow_id'], 'source' => 'backfill', 'data' => array_filter(['owner' => $e['owner']] + $e['extra'], fn ($v) => $v !== null)]
                    );
                    if ($row->wasRecentlyCreated) {
                        $stats['events']++;
                        $cur->events++;
                    }
                } catch (Throwable $ex) {
                    Log::warning('sol events backfill: event not stored: '.$ex->getMessage());
                }
            }
        }
    }

    /** @return array<string, array{kind: string, flow_id: ?string}> */
    public static function knownAssets(array $addresses): array
    {
        $out = [];
        foreach (DB::table('sol_assets')->whereIn('address', $addresses)->get(['address', 'kind', 'flow_id']) as $r) {
            $out[$r->address] = ['kind' => (string) $r->kind, 'flow_id' => $r->flow_id !== null ? (string) $r->flow_id : null];
        }

        return $out;
    }

    private function signatures(string $address, array $opts): array
    {
        $res = $this->call('getSignaturesForAddress', [$address, ['limit' => $this->pageSize, 'commitment' => 'confirmed'] + $opts]);

        return is_array($res) ? array_values($res) : [];
    }

    /** One RPC call, paced to `rate` calls/s; 429 / network errors retried 4× with backoff (1, 2, 4, 8 s). */
    private function call(string $method, array $params)
    {
        for ($try = 0; ; $try++) {
            if ($this->calls > 0 && $this->rate > 0) {
                ($this->sleep)(1 / $this->rate);
            }
            $this->calls++;
            try {
                return $this->rpc->call($method, $params, 30);
            } catch (RuntimeException $e) {
                $transient = ! ($e instanceof \App\Services\SolanaIslands\RpcError) || in_array($e->rpcCode, [-32005, -32429, 429], true);
                if (! $transient || $try >= 4) {
                    throw $e;
                }
                ($this->sleep)(2 ** $try);
            }
        }
    }

    private function cursor(string $address): object
    {
        $row = DB::table('sol_backfill_cursors')->where('address', $address)->first();
        if (! $row) {
            DB::table('sol_backfill_cursors')->insert(['address' => $address, 'created_at' => now(), 'updated_at' => now()]);
            $row = DB::table('sol_backfill_cursors')->where('address', $address)->first();
        }
        $row->done = (bool) $row->done;

        return $row;
    }

    private function save(object $cur): void
    {
        DB::table('sol_backfill_cursors')->where('id', $cur->id)->update(['before' => $cur->before, 'newest' => $cur->newest, 'done' => $cur->done,
            'signatures' => $cur->signatures, 'events' => $cur->events, 'updated_at' => now()]);
    }

    private static function eventName(string $disc): ?string
    {
        if (! self::$events) {
            foreach (['Claimed', 'ClaimedAttested', 'Minted', 'Equipped', 'PackOpened'] as $n) {
                self::$events[substr(hash('sha256', 'event:'.$n, true), 0, 8)] = $n;
            }
        }

        return self::$events[$disc] ?? null;
    }

    private static function u64(string $le): string
    {
        return gmp_strval(gmp_import(strrev($le), 1, GMP_MSW_FIRST | GMP_BIG_ENDIAN));
    }
}
