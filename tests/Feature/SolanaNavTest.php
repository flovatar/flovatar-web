<?php

namespace Tests\Feature;

use App\Http\Middleware\ThrottleRequestsPerRoute;
use App\Support\CrossChain;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Between the two chain sites, phase F6 (config/solana_nav.php, App\Support\CrossChain, docs/SOLANA-SITE.md §Between
 * the hosts): deep links carrying the other chain's address format go to the other host (302), per-host canonical,
 * first-visit banner, Islands + FUB in the v2 navigation of the Solana host and the site around the Solana Islands
 * pages (pill, link back, banner). The Flow host stays byte-identical.
 */
class SolanaNavTest extends TestCase
{
    private const SOL = 'solana.example.test';

    private const SOL_URL = 'http://'.self::SOL;

    private const FLOW_ADDR = '0x27407eda8e2bb47c';

    private const SOL_ADDR = 'So11111111111111111111111111111111111111112';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'session.driver' => 'array',
            'cache.default' => 'array',
            'headless.enabled' => false,
            'render.legacy_fallback' => false,
            'services.flow.network' => 'testnet',
            'app.banner' => '',
            'flovatar.dustSwap.enabled' => false,
            'terrakit.check_enabled' => false,
            'stealth.features' => ['passkey' => null, 'dust_market' => null, 'quests' => null, 'swap' => null, 'terrakit' => null,
                'islands' => null, 'fub' => null, 'rewind' => null, 'site_v2' => null],
            'portal.enabled' => false,
            'portal.host' => '',
            'portal.privy.app_id' => '', 'portal.privy.client_id' => '', 'portal.privy.funding' => false,
            'solana_site.hosts' => [self::SOL],
            'solana_site.url' => '',
            'solana_site.flow_url' => '',
            'solana_site.force_v2' => true,
            'solana_site.noindex' => true,
            'solana_site.home_v2' => false,
            'solana_site.flow_pill' => false,
            'solana_nav.welcome' => true,
            'solana_nav.redirects' => true,
            'solana_nav.canonical' => 'flow',
            'solana_islands.enabled' => false,
            'solfub.enabled' => false,
        ]);
        DB::purge();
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
    }

    private function loadRoutes(array $config = []): void
    {
        config($config);
        Route::setRoutes(new RouteCollection());
        Route::middleware('web')->group(base_path('routes/web.php'));
        Route::getRoutes()->refreshNameLookups();
    }

    private function nav(string $html): string
    {
        preg_match('#<nav id="main-nav".*?</nav>#s', $html, $m);

        return $m[0] ?? '';
    }

    // ------------------------------------------------------------------ deep links

    public function test_item_and_collection_links_with_the_other_chains_address_go_to_the_other_host(): void
    {
        // Flow host, Solana address -> Solana host (same path + query)
        foreach (['/flovatars/12/'.self::SOL_ADDR, '/flobots/3/'.self::SOL_ADDR, '/collection/'.self::SOL_ADDR, '/flovatars/12/'.self::SOL_ADDR.'?ref=x'] as $path) {
            $this->get('http://localhost'.$path)->assertStatus(302)->assertRedirect('https://'.self::SOL.$path);
        }
        // Solana host, Flow address -> Flow host
        foreach (['/flovatars/12/'.self::FLOW_ADDR, '/components/9/'.self::FLOW_ADDR, '/collection/'.self::FLOW_ADDR, '/transactions/'.self::FLOW_ADDR] as $path) {
            $r = $this->get(self::SOL_URL.$path)->assertStatus(302)->assertRedirect('https://testnet.flovatar.com'.$path);
            $this->assertSame('noindex, nofollow', $r->headers->get('X-Robots-Tag'), 'redirects of the Solana host keep noindex');
        }
        // own-chain addresses and names stay put
        $this->assertNotSame(302, $this->get(self::SOL_URL.'/flovatars/12/'.self::SOL_ADDR)->getStatusCode());
        $this->assertNotSame(302, $this->get('http://localhost/collection/somefindname')->getStatusCode());
        $this->assertNotSame(302, $this->get(self::SOL_URL.'/collection/somefindname')->getStatusCode());
        // not a base58 public key (bad checksum / length): no redirect
        $this->assertNotSame(302, $this->get('http://localhost/collection/'.str_repeat('1', 40))->getStatusCode());
        // writes are never redirected
        $this->assertNotSame(302, $this->post('http://localhost/flovatars/12/'.self::SOL_ADDR)->getStatusCode());

        // W2's Solana data pages on: the Solana host shows any item by id (chain badge), only collections still redirect
        config(['solana_chain.enabled' => true]);
        $this->assertNotSame(302, $this->get(self::SOL_URL.'/flovatars/12/'.self::FLOW_ADDR)->getStatusCode());
        $this->get(self::SOL_URL.'/collection/'.self::FLOW_ADDR)->assertStatus(302);
        $this->get('http://localhost/flovatars/12/'.self::SOL_ADDR)->assertStatus(302);
    }

    public function test_no_redirect_without_a_solana_host_or_with_the_switch_off(): void
    {
        config(['solana_site.hosts' => []]);
        $this->assertNotSame(302, $this->get('http://localhost/flovatars/12/'.self::SOL_ADDR)->getStatusCode());
        config(['solana_site.hosts' => [self::SOL], 'solana_nav.redirects' => false]);
        $this->assertNotSame(302, $this->get('http://localhost/flovatars/12/'.self::SOL_ADDR)->getStatusCode());
        $this->assertNotSame(302, $this->get(self::SOL_URL.'/flovatars/12/'.self::FLOW_ADDR)->getStatusCode());
    }

    // ------------------------------------------------------------------ canonical

    public function test_canonical_per_host(): void
    {
        $this->assertStringContainsString('<link rel="canonical" href="https://flovatar.com/" />', $this->get('http://localhost/privacy')->getContent(), 'Flow host unchanged');
        $html = $this->get(self::SOL_URL.'/privacy?x=1')->getContent();
        $this->assertStringContainsString('<link rel="canonical" href="https://testnet.flovatar.com/privacy" />', $html, 'generic Solana page -> Flow site until launch');
        $this->assertSame(1, substr_count($html, 'rel="canonical"'));

        config(['solana_nav.canonical' => 'self']);
        $this->assertStringContainsString('<link rel="canonical" href="'.self::SOL_URL.'/privacy" />', $this->get(self::SOL_URL.'/privacy')->getContent());

        // an item page names the host where the item lives
        Route::get('__canon_probe', function () {
            CrossChain::setCanonical('https://flovatar.com/flovatars/12/'.self::FLOW_ADDR);

            return view('privacy');
        })->middleware('web');
        $this->assertStringContainsString('<link rel="canonical" href="https://flovatar.com/flovatars/12/'.self::FLOW_ADDR.'" />', $this->get(self::SOL_URL.'/__canon_probe')->getContent());
    }

    // ------------------------------------------------------------------ first-visit banner

    public function test_first_visit_banner_on_the_solana_host_only(): void
    {
        $html = $this->get(self::SOL_URL.'/privacy')->assertOk()->getContent();
        $this->assertSame(1, substr_count($html, 'data-sol-welcome>'));
        $this->assertStringContainsString(' x-show="show" x-cloak hidden x-bind:hidden="!show" ', $html, 'hidden until JS checks localStorage (edge-cache safe)');
        $this->assertStringContainsString("localStorage.getItem('flovatar.sol-welcome.v1')", $html);
        $this->assertStringContainsString('You\'re on <b>Flovatar Solana</b>. Sign in with Phantom, Solflare, Backpack or another Solana wallet.', $html, 'no Privy in the test env: no email promise');
        $this->assertStringContainsString('href="/portal">Portal</a>', $html);
        $this->assertStringContainsString('href="https://testnet.flovatar.com/privacy">Flow site</a>', $html);

        $this->assertStringNotContainsString('sol-welcome', $this->get('http://localhost/privacy')->getContent());
        config(['solana_nav.welcome' => false]);
        $this->assertStringNotContainsString('sol-welcome', $this->get(self::SOL_URL.'/privacy')->getContent());
    }

    // ------------------------------------------------------------------ Islands + FUB in the v2 navigation

    public function test_islands_and_fub_in_the_solana_nav(): void
    {
        $this->assertStringNotContainsString('nav-sol-worlds', $this->nav($this->get(self::SOL_URL.'/privacy')->getContent()), 'neither served here: no entry');

        config(['solana_islands.enabled' => true, 'solana_islands.host' => self::SOL]);
        $html = $this->get(self::SOL_URL.'/privacy')->getContent();
        $nav = $this->nav($html);
        $this->assertStringContainsString('id="nav-sol-worlds" data-sol-nav="worlds"', $nav);
        $this->assertStringContainsString('<a href="/islands">Islands</a>', $nav);
        $this->assertStringContainsString('<li><a href="/islands/terraform">Terraform</a></li>', $nav);
        $this->assertStringNotContainsString('/fub/studio', $nav);
        $this->assertStringContainsString('data-sol-nav="footer-islands"', $html);

        config(['solfub.enabled' => true, 'solfub.host' => self::SOL, 'solfub.cluster' => 'devnet', 'solfub.program_id' => '83hJbmm6erKXeBHMLk6XNDLnzFTfUzJW3KUUPkKAEXHz']);
        $html = $this->get(self::SOL_URL.'/privacy')->getContent();
        $nav = $this->nav($html);
        $this->assertStringContainsString('<li><a href="/fub/studio">FUB studio</a></li>', $nav);
        $this->assertStringContainsString('data-sol-nav="footer-fub"', $html);

        // the Flow host never gets the Solana entries, even sharing the config
        $flow = $this->get('http://localhost/privacy')->getContent();
        $this->assertStringNotContainsString('nav-sol-worlds', $flow);
        $this->assertStringNotContainsString('data-sol-nav', $flow);

        // FUB only
        config(['solana_islands.enabled' => false]);
        $nav = $this->nav($this->get(self::SOL_URL.'/privacy')->getContent());
        $this->assertStringContainsString('<a href="/fub">FUB</a>', $nav);
    }

    public function test_solana_islands_pages_get_the_site_around_them(): void
    {
        $this->withoutMix();
        $this->loadRoutes(['solana_islands.enabled' => true, 'solana_islands.host' => self::SOL, 'solana_islands.art_file' => '', 'solana_islands.rpc_url' => 'https://rpc.example.test/?k=x']);
        $html = $this->get(self::SOL_URL.'/islands')->assertOk()->getContent();
        $this->assertStringContainsString('<a href="/" class="si-site" data-sol-nav="site">Flovatar</a>', $html);
        $this->assertStringContainsString('<details class="v2-chain v2-chain--solana" data-chain="solana"', $html);
        $this->assertMatchesRegularExpression('#</div>\s*<details class="v2-chain.*?</details>\s*</header>#s', $html, 'pill at the end of the islands bar');
        $this->assertStringContainsString('data-sol-welcome>', $html);

        // islands host that is not the Solana site host (older setup): page unchanged
        $this->loadRoutes(['solana_site.hosts' => [], 'solana_islands.enabled' => true, 'solana_islands.host' => self::SOL]);
        $html = $this->get(self::SOL_URL.'/islands')->assertOk()->getContent();
        $this->assertStringNotContainsString('si-site', $html);
        $this->assertStringNotContainsString('v2-chain', $html);
        $this->assertStringNotContainsString('sol-welcome', $html);
    }

    public function test_flow_host_pages_stay_byte_identical_with_the_nav_features_on(): void
    {
        foreach ([null, 'on'] as $v2) {
            foreach (['/', '/privacy', '/get-started', '/dust'] as $path) {
                config(['stealth.features.site_v2' => $v2, 'solana_site.hosts' => [], 'solana_islands.enabled' => false]);
                $before = $this->get('http://localhost'.$path)->assertOk()->getContent();
                config(['solana_site.hosts' => [self::SOL], 'solana_islands.enabled' => true, 'solana_islands.host' => self::SOL]);
                $this->assertSame($before, $this->get('http://localhost'.$path)->assertOk()->getContent(), "Flow $path (v2 ".($v2 ?? 'unset').')');
            }
        }
    }
}
