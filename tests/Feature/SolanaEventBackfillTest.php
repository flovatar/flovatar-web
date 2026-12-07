<?php

namespace Tests\Feature;

use App\Chain\Solana\EventBackfill;
use App\Chain\Solana\SolanaRpc;
use App\Models\SolEvent;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * `sol:backfill --events` (App\Chain\Solana\EventBackfill, docs/SOLANA-SITE.md §Past history) against RECORDED devnet
 * answers (tests/Fixtures/sol-events.json: getSignaturesForAddress pages of the flovatar program and two collections +
 * the getTransaction results: Portal claims with and without an address lookup table, equip / unequip / equip_host, a
 * ĐUST crossing, a metadata update, Tensor list + buy, a plain Core transfer, a burn by another program).
 */
class SolanaEventBackfillTest extends TestCase
{
    private const PROGRAM = '5x55XNDyeCaLyjyU8Snb3Amk5m8go6dEewsi7K5Roi5K';

    private const FLOVATAR_COL = 'GrrGfMfdi73js8m5xzKymEK78GUp1ndzMmGka4X4SUmg';

    private const FLOBIT_COL = '3HpAwe1LEVgExEi9W6DrUcxVxAUjgdvCSSuGBMGrRbeh';

    private array $fx;

    private array $calls = [];

    private int $fail429 = 0;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'cache.default' => 'array',
            'solana_chain.rpc_url' => 'https://rpc.example.test/?api-key=secret', 'solana_chain.helius_key_file' => '',
            'solana_chain.flovatar_program' => self::PROGRAM, 'solana_chain.das' => true,
            'solana_chain.collections' => [self::FLOVATAR_COL => 'flovatar', self::FLOBIT_COL => 'flobit',
                'BX2RrKkyCwoceobyTzyK2UXGtYbyqKysY3sMgzdcS3PL' => 'flobot', '8kzYkPtQhi6DXCQx86GKiztAnAPYSG7UwgL5uaE2FXLF' => 'pack'],
        ]);
        DB::purge();
        Cache::flush();
        (require base_path('database/migrations/2026_12_07_200001_create_sol_chain_tables.php'))->up();
        (require base_path('database/migrations/2026_12_08_100001_create_sol_backfill_cursors_table.php'))->up();
        $this->fx = json_decode(file_get_contents(base_path('tests/Fixtures/sol-events.json')), true);
        foreach ($this->fx['assets'] as $address => $a) {
            DB::table('sol_assets')->insert(['address' => $address, 'kind' => $a['kind'], 'flow_id' => $a['flow_id'], 'owner' => $a['owner'],
                'holder' => 'wallet', 'name' => ucfirst($a['kind']).' #'.$a['flow_id'], 'burnt' => false, 'created_at' => now(), 'updated_at' => now()]);
        }
        $this->app->forgetInstance(SolanaRpc::class);
        Http::fake(fn (HttpRequest $r) => $this->answer($r));
    }

    /** Fake RPC from the fixture; getSignaturesForAddress honours limit / before / until like the real node. */
    private function answer(HttpRequest $r)
    {
        $body = $r->data();
        $method = $body['method'] ?? '';
        $p = $body['params'] ?? [];
        $this->calls[] = $method;
        if ($this->fail429 > 0) {
            $this->fail429--;

            return Http::response('Too Many Requests', 429);
        }
        if ($method === 'getSignaturesForAddress') {
            $list = $this->fx['signatures'][$p[0]] ?? [];
            $o = $p[1] ?? [];
            $sigs = array_column($list, 'signature');
            if (! empty($o['before'])) {
                $i = array_search($o['before'], $sigs, true);
                $list = $i === false ? [] : array_slice($list, $i + 1);
            }
            if (! empty($o['until'])) {
                $cut = [];
                foreach ($list as $s) {
                    if ($s['signature'] === $o['until']) {
                        break;
                    }
                    $cut[] = $s;
                }
                $list = $cut;
            }

            return Http::response(['jsonrpc' => '2.0', 'id' => 1, 'result' => array_slice($list, 0, (int) ($o['limit'] ?? 1000))]);
        }
        if ($method === 'getTransaction') {
            return Http::response(['jsonrpc' => '2.0', 'id' => 1, 'result' => $this->fx['transactions'][$p[0]] ?? null]);
        }

        return Http::response(['jsonrpc' => '2.0', 'id' => 1, 'error' => ['code' => -32601, 'message' => 'unexpected '.$method]]);
    }

    private function backfill(int $pageSize = 1000): EventBackfill
    {
        return new EventBackfill(SolanaRpc::make(), 0, $pageSize, fn () => null);
    }

    private function sigOf(string $prefix): string
    {
        foreach (array_keys($this->fx['transactions']) as $s) {
            if (str_starts_with($s, $prefix)) {
                return $s;
            }
        }
        $this->fail('no fixture tx '.$prefix);
    }

    public function test_parse_reads_claims_equips_dust_market_and_burns_from_real_transactions(): void
    {
        $known = fn (array $a) => EventBackfill::knownAssets($a);
        $tx = fn (string $p) => $this->fx['transactions'][$this->sigOf($p)];

        // Portal claim through an address lookup table: the Flobit arrives already worn (Minted wins over Equipped)
        $claim = EventBackfill::parse($tx('29XVM176'), $known);
        $this->assertNotEmpty($claim);
        $this->assertSame('claim', $claim[0]['type']);
        $this->assertNotNull($claim[0]['flow_id']);
        $this->assertTrue(\App\Chain\Solana\Addresses::isAddress($claim[0]['owner']));
        $this->assertCount(count(array_unique(array_column($claim, 'asset_address'))), $claim, 'one row per asset');

        $plain = EventBackfill::parse($tx('5EfjcC7W'), $known);
        $this->assertSame(['claim'], array_column($plain, 'type'));

        // equip: owner = the host's equip PDA; unequip: owner = the wallet the Flobit went back to
        $eq = EventBackfill::parse($tx('3vQ2SA5F'), $known);
        $this->assertSame('equip', $eq[0]['type']);
        $this->assertSame('flobit', $eq[0]['kind']);
        $this->assertSame(\App\Chain\Solana\Addresses::equip($eq[0]['extra']['host']), $eq[0]['owner']);
        $un = EventBackfill::parse($tx('2MyUHZk3'), $known);
        $this->assertSame('unequip', $un[0]['type']);
        $this->assertNotSame(\App\Chain\Solana\Addresses::equip($un[0]['extra']['host']), $un[0]['owner']);
        $this->assertCount(2, EventBackfill::parse($tx('j6xLBHzg'), $known), 'equip_host: two Flobits');

        // ĐUST crossing: no asset, the recipient as owner
        $dust = EventBackfill::parse($tx('3rDgKMJq'), $known);
        $this->assertSame([['dust_claim', null, 'dust']], array_map(fn ($e) => [$e['type'], $e['asset_address'], $e['kind']], $dust));

        // metadata update: nothing for the activity pages
        $this->assertSame([], EventBackfill::parse($tx('4G5GLu6Z'), $known));

        // Tensor list (into escrow) and buy, a plain Core transfer, a Flobit burned by another program
        $this->assertSame('list', EventBackfill::parse($tx('42NV3C69'), $known)[0]['type']);
        $buy = EventBackfill::parse($tx('3n5Bnfzy'), $known);
        $this->assertSame('buy', $buy[0]['type']);
        $this->assertSame($this->fx['assets'][$buy[0]['asset_address']]['kind'], $buy[0]['kind']);
        $this->assertSame('transfer', EventBackfill::parse($tx('3vtKwKDX'), $known)[0]['type']);
        $burn = EventBackfill::parse($tx('2aUkD3eb'), $known);
        $this->assertSame([['burn', 'flobit']], array_map(fn ($e) => [$e['type'], $e['kind']], $burn), 'the new asset of the other program\'s collection is not ours');
    }

    public function test_run_writes_events_once_and_a_second_run_reads_nothing_again(): void
    {
        $stats = $this->backfill()->run(20, null);
        $this->assertTrue(collect($stats['done'])->every(fn ($d) => $d === true));
        $this->assertSame(11, $stats['transactions'], '11 recorded transactions; the failed signature is never fetched');
        $this->assertSame(SolEvent::count(), $stats['events']);
        $types = SolEvent::pluck('type')->countBy()->all();
        foreach (['claim', 'equip', 'unequip', 'dust_claim', 'list', 'buy', 'transfer', 'burn'] as $t) {
            $this->assertArrayHasKey($t, $types);
        }
        $this->assertSame(0, SolEvent::where('source', '!=', 'backfill')->count());
        $this->assertSame(0, SolEvent::whereNull('block_time')->count());
        $this->assertSame(0, DB::table('sol_events')->where('signature', 'like', '111111%')->count());
        $this->assertSame(11, collect($this->calls)->filter(fn ($m) => $m === 'getTransaction')->count());

        // the same run again: one "anything new?" page per address, no transaction read, no row added
        $before = SolEvent::count();
        $this->calls = [];
        $again = $this->backfill()->run(20, null);
        $this->assertSame(0, $again['events']);
        $this->assertSame($before, SolEvent::count());
        $this->assertNotContains('getTransaction', $this->calls);
    }

    public function test_the_walk_is_resumable_page_by_page_and_picks_up_new_signatures(): void
    {
        // pages of 3 and one page per run: the program list (7 + 1 failed signatures) needs 3 runs
        $bf = fn () => $this->backfill(3);
        $this->assertCount(8, $this->fx['signatures'][self::PROGRAM]);
        $r1 = $bf()->run(1, [self::PROGRAM]);
        $cur = DB::table('sol_backfill_cursors')->where('address', self::PROGRAM)->first();
        $this->assertFalse((bool) $cur->done);
        $this->assertSame($this->fx['signatures'][self::PROGRAM][2]['signature'], $cur->before);
        $this->assertSame($this->fx['signatures'][self::PROGRAM][0]['signature'], $cur->newest);
        $this->assertFalse($bf()->run(1, [self::PROGRAM])['done'][self::PROGRAM]);
        $r4 = $bf()->run(1, [self::PROGRAM]);
        $this->assertTrue($r4['done'][self::PROGRAM]);
        $all = SolEvent::count();
        $this->assertGreaterThan($r1['events'], $all);

        // a newer signature appears: the next run reads only it (until = newest), the walk back stays complete
        $newest = $this->fx['signatures'][self::PROGRAM][0];
        $later = $this->fx['transactions'][$newest['signature']];
        $sig = str_repeat('2', 87).'N';
        $later['transaction']['signatures'][0] = $sig;
        $this->fx['transactions'][$sig] = $later;
        array_unshift($this->fx['signatures'][self::PROGRAM], ['signature' => $sig, 'slot' => $newest['slot'] + 1, 'err' => null, 'blockTime' => $newest['blockTime'] + 60]);
        $this->calls = [];
        $r5 = $bf()->run(5, [self::PROGRAM]);
        $this->assertSame(1, $r5['transactions']);
        $this->assertGreaterThan(0, $r5['events']);
        $this->assertSame($sig, DB::table('sol_backfill_cursors')->where('address', self::PROGRAM)->value('newest'));
        $this->assertSame(1, collect($this->calls)->filter(fn ($m) => $m === 'getTransaction')->count());
    }

    public function test_rate_limit_pauses_between_calls_and_429_is_retried(): void
    {
        $sleeps = [];
        $this->fail429 = 2;
        $bf = new EventBackfill(SolanaRpc::make(), 4.0, 1000, function (float $s) use (&$sleeps) {
            $sleeps[] = $s;
        });
        $stats = $bf->run(1, [self::FLOVATAR_COL]);
        $this->assertTrue($stats['done'][self::FLOVATAR_COL]);
        $this->assertContains(1.0, $sleeps, 'backoff 1 s');
        $this->assertContains(2.0, $sleeps, 'backoff 2 s');
        $this->assertContains(0.25, $sleeps, '4 calls/s');
    }

    public function test_artisan_option(): void
    {
        $this->artisan('sol:backfill', ['--events' => true, '--max-pages' => 10, '--rate' => 0])->assertSuccessful();
        $this->assertGreaterThan(0, SolEvent::count());
        $this->assertSame(5, DB::table('sol_backfill_cursors')->where('done', true)->count(), 'program + 4 collections');
    }
}
