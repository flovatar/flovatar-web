<?php

namespace Tests\Feature;

use App\Http\Middleware\ThrottleRequestsPerRoute;
use App\Services\SolanaIslands\Decoder;
use App\Services\SolanaIslands\Pda;
use App\Support\SolanaPacks;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Packs on the Solana host (W1 slice 5, docs/SOLANA-SITE.md §Packs): /pack replaces the Flow pack pages' note when the
 * data pages are on; owned packs from the read model; open data from the Portal checked against the pack's on-chain
 * commitment (real devnet pack #16355 layout, synthetic salt); builders pack sales (PackSale account + packs held by the
 * sale PDA) only with SOLANA_BUILDERS. Fake Portal + RPC (Http::fake).
 */
class SolanaPacksTest extends TestCase
{
    private const SOL = 'solana.example.test';

    private const SOL_URL = 'http://'.self::SOL;

    private const OWNER = 'F2XD8qRCD7eEwqU5du6184hPdCCycuE4BD9dSrbwt3Ht';

    private const BUILDERS = 'BuwUzZezhJSsbQaB1vvcCQiy5GBKW7To7SAnUae1SZkS';

    private const SALT = 'abababababababababababababababababababababababababababababababab';

    private array $portal = [];

    private array $rpc = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMix();
        config([
            'database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:',
            'session.driver' => 'array', 'cache.default' => 'array', 'headless.enabled' => false, 'app.banner' => '',
            'services.flow.network' => 'testnet', 'render.legacy_fallback' => false,
            'portal.enabled' => false, 'portal.host' => '', 'portal.privy.app_id' => '',
            'solana_site.hosts' => [self::SOL], 'solana_site.url' => '', 'solana_site.flow_url' => '', 'solana_site.force_v2' => true,
            'solana_site.noindex' => true, 'solana_site.home_v2' => true, 'solana_site.flow_pill' => false,
            'solana_nav.welcome' => false, 'solana_islands.enabled' => false, 'solfub.enabled' => false, 'solana_market.enabled' => false,
            'solana_chain.rpc_url' => 'https://rpc.example.test/?api-key=secret', 'solana_chain.helius_key_file' => '',
            'solana_chain.flovatar_program' => '5x55XNDyeCaLyjyU8Snb3Amk5m8go6dEewsi7K5Roi5K', 'solana_chain.art_host' => '',
            'solana_chain.webhook_secret' => '', 'solana_chain.das' => true,
            'solana_packs.enabled' => true, 'solana_packs.portal_api' => 'https://portal.example.test/portal-api', 'solana_packs.buy' => false,
            'solana_packs.builders_program' => self::BUILDERS, 'solana_packs.sales' => [1],
            'stealth.features' => ['passkey' => null, 'dust_market' => null, 'quests' => null, 'swap' => null, 'terrakit' => null,
                'islands' => null, 'fub' => null, 'rewind' => null, 'site_v2' => null],
            'flovatar.dustSwap.enabled' => false, 'terrakit.check_enabled' => false,
        ]);
        DB::purge();
        Cache::flush();
        $this->withoutMiddleware(ThrottleRequestsPerRoute::class);
        foreach (['flovatars', 'flobots', 'dust_collectibles'] as $table) {
            Schema::create($table, function (Blueprint $t) {
                $t->increments('id');
                $t->string('name')->nullable();
                $t->unsignedBigInteger('flow_id')->nullable();
                $t->timestamps();
            });
        }
        (require base_path('database/migrations/2026_12_07_200001_create_sol_chain_tables.php'))->up();
        $items = [['flow_id' => '72096', 'template_id' => '69'], ['flow_id' => '72097', 'template_id' => '72'], ['flow_id' => '72098', 'template_id' => '243']];
        DB::table('sol_assets')->insert([
            ['address' => 'EDFESK2XHfPjGMToHtBTyoUH4REgnKewvo3cdAntGbJP', 'kind' => 'pack', 'flow_id' => 16355, 'owner' => self::OWNER, 'holder' => 'wallet',
                'name' => 'TerraKit Pack #16355', 'attrs' => json_encode(['flow_id' => '16355', 'type' => 'TerraKit', 'series' => '1', 'items' => '3',
                    'contents' => SolanaPacks::commitment(self::SALT, $items)]), 'burnt' => false, 'created_at' => now(), 'updated_at' => now()],
            ['address' => '5VQr2TLfA4cdxubSYQSuG1VWafszYtEVQddx9qxc6QNu', 'kind' => 'pack', 'flow_id' => 16357, 'owner' => self::OWNER, 'holder' => 'wallet',
                'name' => 'TerraKit Pack #16357', 'attrs' => json_encode(['flow_id' => '16357', 'type' => 'TerraKit', 'items' => '3', 'contents' => str_repeat('0', 64)]),
                'burnt' => false, 'created_at' => now(), 'updated_at' => now()],
            ['address' => 'BurntPackBurntPackBurntPackBurnt', 'kind' => 'pack', 'flow_id' => 1, 'owner' => self::OWNER, 'holder' => 'wallet',
                'name' => 'Pack #1', 'attrs' => '{}', 'burnt' => true, 'created_at' => now(), 'updated_at' => now()],
        ]);
        $this->portal = ['16355' => ['packId' => '16355', 'salt' => self::SALT, 'items' => array_map(fn ($i) => ['flowId' => $i['flow_id'], 'templateId' => $i['template_id']], $items)],
            '16357' => ['packId' => '16357', 'salt' => self::SALT, 'items' => [['flowId' => '1', 'templateId' => '2']]]];
        Http::fake([
            'portal.example.test/*' => function ($req) {
                $id = basename(parse_url($req->url(), PHP_URL_PATH));

                return isset($this->portal[$id]) ? Http::response($this->portal[$id]) : Http::response(['error' => 'unknown or not minted'], 404);
            },
            'rpc.example.test/*' => function ($req) {
                $b = $req->data();
                $this->rpc[] = $b['method'];

                return Http::response(['jsonrpc' => '2.0', 'id' => 1, 'result' => $this->rpcResult($b['method'], $b['params'] ?? [])]);
            },
        ]);
    }

    private function loadRoutes(array $config = []): void
    {
        config($config + ['solana_chain.enabled' => true]);
        Route::setRoutes(new RouteCollection);
        Route::middleware('web')->group(base_path('routes/web.php'));
        Route::getRoutes()->refreshNameLookups();
    }

    /** builders Config (treasury, ĐUST mint), PackSale #1 (0.01 SOL, 2 sold), one pack held by the sale PDA (+ a stray asset). */
    private function rpcResult(string $method, array $p)
    {
        $treasury = '6zHRCyEgNKJBkAHkniFz5kzyGDQqCdnGkbedyYhNwk66';
        $mint = 'GmPfRKzZQXXvuTk8jPDac2fbx3Z4qGiDAzSCqzdUTPJL';
        if ($method === 'getMultipleAccounts') {
            $out = [];
            foreach ($p[0] as $k) {
                if ($k === Pda::find(['dripstart', pack('v', 2)], self::BUILDERS)[0]) {
                    // chunk 2 = ids 5000..7499: entry for id 5012 = 1700000000
                    $entries = str_repeat("\0", 2500 * 4);
                    $entries = substr_replace($entries, pack('V', 1700000000), 12 * 4, 4);
                    $out[] = ['owner' => self::BUILDERS, 'lamports' => 1, 'data' => [base64_encode(substr(hash('sha256', 'account:DripStartChunk', true), 0, 8).pack('v', 2).chr(255).str_repeat("\0", 5).$entries), 'base64']];

                    continue;
                }
                if ($k === Pda::find(['builders'], self::BUILDERS)[0]) {
                    $out[] = ['owner' => self::BUILDERS, 'lamports' => 1, 'data' => [base64_encode(substr(hash('sha256', 'account:BuilderConfig', true), 0, 8).str_repeat("\1", 200).pack('q', 1690000000).str_repeat("\0", 56)), 'base64']];

                    continue;
                }
                if ($k === Pda::find(['config'], self::BUILDERS)[0]) {
                    $out[] = ['owner' => self::BUILDERS, 'lamports' => 1, 'data' => [base64_encode(str_repeat("\1", 72).Decoder::b58decode($treasury).Decoder::b58decode($mint).str_repeat("\0", 100)), 'base64']];
                } elseif ($k === SolanaPacks::salePda(1)) {
                    $sale = pack('C8', ...SolanaPacks::SALE_DISCRIMINATOR).pack('V', 1).chr(254).chr(0).pack('P', 10000000).pack('P', 0).str_repeat("\0", 32).pack('V', 2);
                    $out[] = ['owner' => self::BUILDERS, 'lamports' => 1, 'data' => [base64_encode($sale), 'base64']];
                } else {
                    $out[] = null;
                }
            }

            return ['context' => ['slot' => 1], 'value' => $out];
        }
        if ($method === 'getProgramAccounts') {
            $sale = SolanaPacks::salePda(1);
            $coll = Pda::find(['collection', chr(5)], self::BUILDERS)[0];
            $core = fn (string $name) => base64_encode(chr(1).Decoder::b58decode($sale).chr(2).Decoder::b58decode($coll).pack('V', strlen($name)).$name.pack('V', 0).chr(0));
            $packAddr = Pda::find(['asset', chr(5), \App\Chain\Solana\Addresses::u64('11349904')], self::BUILDERS)[0];

            return [
                ['pubkey' => $packAddr, 'account' => ['data' => [$core('TerraKit Pack #11349904'), 'base64']]],
                ['pubkey' => 'StrayAssetStrayAssetStrayAsset11', 'account' => ['data' => [$core('Something #5'), 'base64']]],
            ];
        }

        return null;
    }

    public function test_pack_page_replaces_the_flow_only_note_on_the_solana_host_with_the_data_pages(): void
    {
        // data pages off: the Flow-only note as before
        $this->loadRoutes(['solana_chain.enabled' => false]);
        $off = $this->get(self::SOL_URL.'/pack')->getContent();
        $this->assertStringNotContainsString('data-sol-page="packs"', $off);

        $this->loadRoutes();
        $html = $this->get(self::SOL_URL.'/pack')->assertOk()->getContent();
        $this->assertStringContainsString('data-sol-page="packs"', $html);
        $this->assertStringContainsString('window.SOL_PACKS', $html);
        $this->assertStringContainsString('"program":"5x55XNDyeCaLyjyU8Snb3Amk5m8go6dEewsi7K5Roi5K"', $html);
        $this->assertStringNotContainsString('data-flow-only', $html);
        $this->assertStringNotContainsString('data-sol-packs="sales"', $html, 'no "Buy packs" without SOLANA_BUILDERS');
        $this->get(self::SOL_URL.'/pack/buy')->assertRedirect('/pack');
        $this->get(self::SOL_URL.'/pack/dust/buy')->assertRedirect('/pack');

        // SOLANA_SITE_PACKS=false keeps the note
        $this->loadRoutes(['solana_packs.enabled' => false]);
        $this->assertStringNotContainsString('data-sol-page="packs"', $this->get(self::SOL_URL.'/pack')->getContent());

        // the buy section only with SOLANA_BUILDERS
        $this->loadRoutes(['solana_packs.enabled' => true, 'solana_packs.buy' => true]);
        $this->assertStringContainsString('data-sol-packs="sales"', $this->get(self::SOL_URL.'/pack')->getContent());
    }

    public function test_flow_host_pack_pages_are_untouched(): void
    {
        $this->loadRoutes();
        $this->assertNotSame('sol.packs', Route::getRoutes()->match(\Illuminate\Http\Request::create('http://flow.example.test/pack'))->getName());
        $this->assertSame('sol.packs', Route::getRoutes()->match(\Illuminate\Http\Request::create(self::SOL_URL.'/pack'))->getName());
        $this->get('http://flow.example.test/sol/api/packs/'.self::OWNER)->assertNotFound();
    }

    public function test_owned_packs_json(): void
    {
        $this->loadRoutes();
        $j = $this->getJson(self::SOL_URL.'/sol/api/packs/'.self::OWNER)->assertOk()->json();
        $this->assertSame(['16355', '16357'], array_column($j['packs'], 'flow_id'), 'the burnt (opened) pack is not listed');
        $this->assertSame('/images/pack-terrakit.svg', $j['packs'][0]['image']);
        $this->assertSame(3, $j['packs'][0]['items']);
        $this->assertSame([], $this->getJson(self::SOL_URL.'/sol/api/packs/CfxpWGoF8egmRM4NMs4TsuCuxe42vmzP1nQVoXUzbdcB')->json('packs'));
    }

    public function test_open_data_is_checked_against_the_on_chain_commitment(): void
    {
        $this->loadRoutes();
        $ok = $this->getJson(self::SOL_URL.'/sol/api/pack-open/16355')->assertOk()->json();
        $this->assertTrue($ok['ok']);
        $this->assertSame(self::SALT, $ok['salt']);
        $this->assertSame(['72096', '72097', '72098'], array_column($ok['items'], 'flow_id'));
        $this->assertSame(['69', '72', '243'], array_column($ok['items'], 'template_id'));
        $this->assertSame(self::OWNER, $ok['owner']);
        $this->assertSame('/components/72096', $ok['show'][0]['url']);

        $this->getJson(self::SOL_URL.'/sol/api/pack-open/16357')->assertStatus(409)->assertJson(['error' => 'mismatch']);
        $this->getJson(self::SOL_URL.'/sol/api/pack-open/1')->assertNotFound()->assertJson(['error' => 'not_found']);

        unset($this->portal['16355']);
        Cache::flush();
        $this->getJson(self::SOL_URL.'/sol/api/pack-open/16355')->assertNotFound()->assertJson(['error' => 'unknown']);

        $this->portal['16355'] = ['packId' => '16355', 'salt' => 'nothex', 'items' => []];
        Cache::flush();
        $this->getJson(self::SOL_URL.'/sol/api/pack-open/16355')->assertNotFound()->assertJson(['error' => 'unknown']);

        // the commitment itself: sha256(salt · n · (flow_id u64 LE, template u64 LE) × n)
        $pre = hex2bin(self::SALT).chr(1).pack('P', 72096).pack('P', 69);
        $this->assertSame(hash('sha256', $pre), SolanaPacks::commitment(self::SALT, [['flow_id' => '72096', 'template_id' => '69']]));
    }

    public function test_pack_sales_only_with_the_builders_flag(): void
    {
        $this->loadRoutes();
        $this->getJson(self::SOL_URL.'/sol/api/pack-sales')->assertOk()->assertJson(['enabled' => false, 'sales' => []]);
        $this->assertSame([], $this->rpc, 'no RPC without the flag');

        $this->loadRoutes(['solana_packs.buy' => true]);
        $j = $this->getJson(self::SOL_URL.'/sol/api/pack-sales')->assertOk()->json();
        $this->assertTrue($j['enabled']);
        $this->assertSame('6zHRCyEgNKJBkAHkniFz5kzyGDQqCdnGkbedyYhNwk66', $j['treasury']);
        $this->assertSame('GmPfRKzZQXXvuTk8jPDac2fbx3Z4qGiDAzSCqzdUTPJL', $j['dust_mint']);
        $this->assertCount(1, $j['sales']);
        $s = $j['sales'][0];
        $this->assertSame([1, false, '10000000', '0', false, 2], [$s['sale_id'], $s['paused'], $s['price_lamports'], $s['price_dust'], $s['reservation'], $s['sold']]);
        $this->assertSame('2KLYSz8nA9258LjfjVuM2LKU3RGPerCfaNBtajDozmRD', $s['address'], 'PDA ["psale", 1] of the builders program (localnet public.json)');
        $this->assertSame(['11349904'], array_column($s['packs'], 'flow_id'), 'only real pack PDAs held by the sale');
    }

    /** P1 spec v1.1: drip start = max(last_drip attribute, registry entry) → registry → drip_unknown_start → refuse. */
    public function test_drip_start_registry_v11(): void
    {
        $start = 1688768515;
        $now = 1765000000;
        $d = \App\Support\SolanaData::drip(['last_drip' => '0'], $now, 1700000000);
        $this->assertSame([1700000000, 'registry'], [$d['last'], $d['source']], 'the later of attribute (0 = start) and registry');
        $d = \App\Support\SolanaData::drip(['last_drip' => '1750000000'], $now, 1700000000);
        $this->assertSame([1750000000, 'attribute'], [$d['last'], $d['source']]);
        $d = \App\Support\SolanaData::drip(['rare' => '1'], $now, 1700000000);
        $this->assertSame([true, 1700000000, 'registry'], [$d['known'], $d['last'], $d['source']], 'no attribute: the registry');
        $d = \App\Support\SolanaData::drip([], $now, 0, $start);
        $this->assertSame([true, $start, 'default'], [$d['known'], $d['last'], $d['source']], 'neither: drip_unknown_start');
        $this->assertFalse(\App\Support\SolanaData::drip([], $now)['known'], 'nothing known: the program refuses');

        // chain read: only with SOLANA_BUILDERS; chunk ["dripstart", u16 LE id / 2500], entry at 16 + (id % 2500) × 4
        config(['solana_dust.claim' => false, 'solana_dust.builders_program' => self::BUILDERS]);
        $this->assertSame(['starts' => [], 'unknown' => 0], \App\Support\SolanaData::dripStarts(['5012']));
        $this->assertSame([], $this->rpc);
        config(['solana_dust.claim' => true]);
        $r = \App\Support\SolanaData::dripStarts(['5012', '5013', '12']);
        $this->assertSame(['5012' => 1700000000], $r['starts']);
        $this->assertSame(1690000000, $r['unknown'], 'BuilderConfig.drip_unknown_start = last i64 before 56 reserved bytes');
    }

    /** P1 spec v1.2: start never before the distribution start (M-2); last_drip parsed as u32; DripClaimed (partial days). */
    public function test_drip_v12_start_clamp_and_claimed_event(): void
    {
        $start = 1688768515;
        $now = 1765000000;
        $d = \App\Support\SolanaData::drip(['rare' => '1'], $now, 1600000000);
        $this->assertSame([$start, 'registry'], [$d['last'], $d['source']], 'a registry entry before 2023-07-07 starts at the distribution start');
        $this->assertSame($start, \App\Support\SolanaData::drip([], $now, 0, 1500000000)['last'], 'drip_unknown_start clamped too');
        $d = \App\Support\SolanaData::drip(['last_drip' => '1.5e9'], $now, 1700000000);
        $this->assertSame([1700000000, 'registry'], [$d['last'], $d['source']], 'an attribute that is not a u32 counts as missing (program: parse::<u32>)');
        $this->assertFalse(\App\Support\SolanaData::drip(['last_drip' => '-5'], $now)['known']);

        $disc = substr(hash('sha256', 'event:DripClaimed', true), 0, 8);
        $ev = fn (int $id, int $days) => 'Program data: '.base64_encode($disc.pack('P', $id).Decoder::b58decode(self::OWNER).pack('P', $days).pack('P', $days * 91447000).pack('q', $start + $days * 86400));
        $tx = ['meta' => ['err' => null, 'logMessages' => [
            'Program ComputeBudget111111111111111111111111111111 invoke [1]', 'Program ComputeBudget111111111111111111111111111111 success',
            'Program '.self::BUILDERS.' invoke [1]', 'Program log: Instruction: ClaimDrip',
            'Program TokenzQdBNbLqP5VEhdkAS6EPFLC1PHnBqCXEpPxuEb invoke [2]', $ev(99, 9), 'Program TokenzQdBNbLqP5VEhdkAS6EPFLC1PHnBqCXEpPxuEb success',
            $ev(12, 3), 'Program '.self::BUILDERS.' success',
        ]]];
        $this->assertSame([['flow_id' => '12', 'owner' => self::OWNER, 'days' => 3, 'amount_e8' => '274341000', 'last_claimed' => $start + 3 * 86400]],
            \App\Support\SolanaData::dripClaimedFromTx($tx, self::BUILDERS), 'only data logged by the builders program itself');
        $tx['meta']['err'] = ['InstructionError' => [1, ['Custom' => 6000]]];
        $this->assertSame([], \App\Support\SolanaData::dripClaimedFromTx($tx, self::BUILDERS), 'failed tx = nothing paid');
        $this->assertSame([], \App\Support\SolanaData::dripClaimed('not-a-signature'));
    }
}
