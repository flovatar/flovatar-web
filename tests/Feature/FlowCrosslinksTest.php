<?php

namespace Tests\Feature;

use App\Http\Middleware\ThrottleRequestsPerRoute;
use App\Support\FlowCrosslinks;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Flow host → Solana links (W1, SOLANA_FLOW_CROSSLINKS; App\Support\FlowCrosslinks): off = Flow host byte-identical;
 * on = "Moved to Solana" JSON from the index, "On Solana: N items" via the Portal link, chain pill on the Flow host.
 */
class FlowCrosslinksTest extends TestCase
{
    private const SOL = 'solana.example.test';

    private const FLOW = 'http://localhost';

    private const FLOW_ADDR = '0x27407eda8e2bb47c';

    private const WALLET = 'F2XD8qRCD7eEwqU5du6184hPdCCycuE4BD9dSrbwt3Ht';

    private const PAGES = ['/', '/explore', '/dust', '/story', '/privacy'];

    private array $portal = [];

    private int $portalCalls = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMix();
        config([
            'database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:',
            'session.driver' => 'array', 'cache.default' => 'array', 'headless.enabled' => false, 'render.legacy_fallback' => false,
            'services.flow.network' => 'testnet', 'app.banner' => '', 'flovatar.dustSwap.enabled' => false, 'terrakit.check_enabled' => false,
            'stealth.features' => ['passkey' => null, 'dust_market' => null, 'quests' => null, 'swap' => null, 'terrakit' => null,
                'islands' => null, 'fub' => null, 'rewind' => null, 'site_v2' => null],
            'portal.enabled' => false, 'portal.host' => '', 'portal.privy.app_id' => '', 'portal.privy.client_id' => '', 'portal.privy.funding' => false,
            'solana_site.hosts' => [self::SOL], 'solana_site.url' => '', 'solana_site.flow_url' => '', 'solana_site.force_v2' => true,
            'solana_site.noindex' => true, 'solana_site.home_v2' => false, 'solana_site.flow_pill' => false, 'solana_site.flow_crosslinks' => false,
            'solana_nav.welcome' => false, 'solana_chain.enabled' => false,
            'solana_packs.portal_api' => 'https://portal.example.test/portal-api',
        ]);
        DB::purge();
        Cache::flush();
        $this->withoutMiddleware(ThrottleRequestsPerRoute::class);
        Schema::create('flovatars', function (Blueprint $t) {
            $t->increments('id');
            $t->string('name')->nullable();
            $t->longText('svg')->nullable();
            $t->unsignedBigInteger('flow_id')->nullable();
            $t->string('flow_address')->nullable();
            $t->json('flow_metadata')->nullable();
            $t->timestamps();
        });
        (require base_path('database/migrations/2026_12_07_200001_create_sol_chain_tables.php'))->up();
        $row = fn (string $addr, string $kind, int $id, string $owner, bool $burnt = false) => ['address' => $addr, 'kind' => $kind, 'flow_id' => $id,
            'owner' => $owner, 'holder' => 'wallet', 'name' => $kind.' #'.$id, 'attrs' => '{}', 'burnt' => $burnt, 'created_at' => now(), 'updated_at' => now()];
        DB::table('sol_assets')->insert([
            $row('AssetFlovatar12xxxxxxxxxxxxxxxxxxxx', 'flovatar', 12, self::WALLET),
            $row('AssetFlovatar13xxxxxxxxxxxxxxxxxxxx', 'flovatar', 13, self::WALLET),
            $row('AssetFlovatar14xxxxxxxxxxxxxxxxxxxx', 'flovatar', 14, self::WALLET, true),
            $row('AssetFlobit500xxxxxxxxxxxxxxxxxxxxx', 'flobit', 500, self::WALLET),
            $row('AssetOtherWalletxxxxxxxxxxxxxxxxxxx', 'flovatar', 99, 'CfxpWGoF8egmRM4NMs4TsuCuxe42vmzP1nQVoXUzbdcB'),
        ]);
        $this->portal = [
            'history' => [['job' => str_repeat('a', 32), 'state' => 'done'], ['job' => str_repeat('b', 32), 'state' => 'awaiting_payment'],
                ['job' => str_repeat('c', 32), 'state' => 'done'], ['job' => 'not-a-job', 'state' => 'done']],
            'job/'.str_repeat('a', 32) => ['state' => 'done', 'sender' => self::FLOW_ADDR, 'solanaAddress' => self::WALLET],
            'job/'.str_repeat('b', 32) => ['state' => 'awaiting_payment', 'sender' => self::FLOW_ADDR, 'solanaAddress' => 'FaQQtiVpLuytG8DUhYFHYb7mgDVt34WaoEksKdSoXmxT'],
            'job/'.str_repeat('c', 32) => ['state' => 'done', 'sender' => '0x1111111111111111', 'solanaAddress' => 'CfxpWGoF8egmRM4NMs4TsuCuxe42vmzP1nQVoXUzbdcB'],
        ];
        Http::fake(['portal.example.test/*' => function ($req) {
            $this->portalCalls++;
            $path = substr(parse_url($req->url(), PHP_URL_PATH), strlen('/portal-api/'));

            return isset($this->portal[$path]) ? Http::response($this->portal[$path]) : Http::response(['error' => 'x'], 404);
        }]);
    }

    private function loadRoutes(array $config = []): void
    {
        config($config);
        Route::setRoutes(new RouteCollection);
        Route::middleware('web')->group(base_path('routes/web.php'));
        Route::getRoutes()->refreshNameLookups();
    }

    public function test_flag_off_keeps_the_flow_host_byte_identical(): void
    {
        $this->loadRoutes();
        $before = [];
        foreach (self::PAGES as $p) {
            $before[$p] = $this->get(self::FLOW.$p)->assertOk()->getContent();
        }
        // explicit false = same bytes; nothing of the feature on the page; no JSON routes
        $this->loadRoutes(['solana_site.flow_crosslinks' => false]);
        foreach (self::PAGES as $p) {
            $html = $this->get(self::FLOW.$p)->getContent();
            $this->assertSame($before[$p], $html, $p);
            $this->assertStringNotContainsString('xc-moved', $html, $p);
            $this->assertStringNotContainsString('v2-chain', $html, $p.': no pill');
        }
        $this->get(self::FLOW.'/api/crosslinks/moved?kind=flovatar&ids=12')->assertNotFound();
        $this->get(self::FLOW.'/api/crosslinks/linked/'.self::FLOW_ADDR)->assertNotFound();
    }

    public function test_flag_on_adds_the_script_and_pill_on_the_flow_host_only(): void
    {
        $this->loadRoutes(['solana_site.flow_crosslinks' => true]);
        $flow = $this->get(self::FLOW.'/explore')->assertOk()->getContent();
        $this->assertStringContainsString("b.textContent = 'Moved to Solana \\u2192';", $flow);
        $this->assertStringContainsString('/api/crosslinks/linked/', $flow);
        $this->assertStringContainsString('v2-chain', $flow, 'old Flow navigation (site v2 off): the pill too (develop c8cf3aa: both navs)');
        config(['stealth.features.site_v2' => 'on']);
        $this->assertStringContainsString('v2-chain', $this->get(self::FLOW.'/explore')->getContent(), 'v2 Flow navigation: the chain pill (implies SOLANA_SITE_FLOW_PILL)');
        config(['stealth.features.site_v2' => null]);
        $this->assertStringNotContainsString('xc-moved', $this->get('http://'.self::SOL.'/privacy')->getContent(), 'never on the Solana host');
        $this->get('http://'.self::SOL.'/api/crosslinks/moved?kind=flovatar&ids=12')->assertNotFound();

        // no Solana host configured: nothing
        $this->loadRoutes(['solana_site.hosts' => [], 'solana_site.flow_crosslinks' => true]);
        $this->assertStringNotContainsString('xc-moved', $this->get(self::FLOW.'/explore')->getContent());
    }

    public function test_moved_json_from_the_index(): void
    {
        $this->loadRoutes(['solana_site.flow_crosslinks' => true]);
        $j = $this->getJson(self::FLOW.'/api/crosslinks/moved?kind=flovatar&ids=11,12,13,14,abc,99')->assertOk()->json();
        $this->assertSame(['12' => 'https://'.self::SOL.'/flovatars/12', '13' => 'https://'.self::SOL.'/flovatars/13', '99' => 'https://'.self::SOL.'/flovatars/99'], $j['moved'],
            'live assets only (14 was burnt = opened/burned on Solana), junk ids ignored');
        $this->assertSame(['500' => 'https://'.self::SOL.'/components/500'], $this->getJson(self::FLOW.'/api/crosslinks/moved?kind=flobit&ids=500,501')->json('moved'));
        $this->assertSame([], $this->getJson(self::FLOW.'/api/crosslinks/moved?kind=nope&ids=12')->json('moved'));
        $this->assertSame([], FlowCrosslinks::moved('flovatar', []));
    }

    public function test_linked_wallets_through_the_portal(): void
    {
        $this->loadRoutes(['solana_site.flow_crosslinks' => true]);
        $j = $this->getJson(self::FLOW.'/api/crosslinks/linked/'.self::FLOW_ADDR)->assertOk()->json();
        $this->assertSame([['address' => self::WALLET, 'items' => 3, 'url' => 'https://'.self::SOL.'/collection/'.self::WALLET.'?flow='.self::FLOW_ADDR]], $j['wallets'],
            'only crossings past the lock (done), sent by this Flow address; live items held now (2 Flovatars + 1 Flobit; burnt not counted)');
        $calls = $this->portalCalls;
        $this->getJson(self::FLOW.'/api/crosslinks/linked/'.self::FLOW_ADDR)->assertOk();
        $this->assertSame($calls, $this->portalCalls, 'cached');

        // Portal down → no box
        Cache::flush();
        $this->portal = [];
        $this->assertSame([], $this->getJson(self::FLOW.'/api/crosslinks/linked/'.self::FLOW_ADDR)->json('wallets'));
        $this->get(self::FLOW.'/api/crosslinks/linked/0x123')->assertNotFound();
    }
}
