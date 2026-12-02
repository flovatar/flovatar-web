<?php

namespace Tests\Feature;

use App\Http\Middleware\ThrottleRequestsPerRoute;
use App\Support\SiteV2;
use App\Support\Stealth;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Site v2 flag (App\Support\SiteV2, SITE_V2_MODE = off | stealth | on, Stealth feature `site_v2`).
 * off = every page byte-identical to before (no `site-v2` body class, no v2.css); stealth = the same for anonymous
 * visitors and static builds, v2 only with the stealth gate (private response); on = class + stylesheet for everyone.
 */
class SiteV2Test extends TestCase
{
    private const SECRET = 'test-stealth-secret-0123456789abcdef-XYZ';

    /** Key public pages that render without item data. */
    private const PAGES = ['/', '/get-started', '/explore', '/dust', '/story', '/privacy'];

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'session.driver' => 'array',
            'cache.default' => 'array',
            'headless.enabled' => false,
            'services.flow.network' => 'testnet',
            'flovatar.dustSwap.enabled' => false,
            'terrakit.check_enabled' => false,
            'stealth.secret' => self::SECRET,
            'stealth.admin_addresses' => ['0x989eaeed9ce94cd2'],
            'stealth.features' => ['passkey' => null, 'dust_market' => null, 'quests' => null, 'swap' => null, 'terrakit' => null, 'site_v2' => null],
        ]);
        DB::purge();
        $this->withoutMiddleware(ThrottleRequestsPerRoute::class);
        // the home page reads the featured Flovatars (empty table = deterministic page)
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

    private function mode(?string $mode): void
    {
        config(['stealth.features.site_v2' => $mode]);
    }

    private function cookieValue(): string
    {
        return Stealth::makeCookie('s', null, 60)->getValue();
    }

    private function assertNoV2(string $html, string $why): void
    {
        $this->assertStringNotContainsString('site-v2', $html, $why);
        $this->assertStringNotContainsString('v2.css', $html, $why);
    }

    public function test_flag_is_a_stealth_feature_and_defaults_to_off(): void
    {
        $this->assertContains('site_v2', Stealth::FEATURES);
        $this->assertNull((require base_path('config/stealth.php'))['features']['site_v2'] ?? null, 'SITE_V2_MODE unset in the test env');
        $this->assertSame('off', SiteV2::mode());
        $this->assertFalse(SiteV2::active());
        $this->assertSame('', SiteV2::bodyClass());
        $this->mode('public');
        $this->assertSame('off', SiteV2::mode(), 'invalid value fails closed');
        $this->mode('on');
        $this->assertTrue(SiteV2::active());
        $this->assertSame(' site-v2', SiteV2::bodyClass());
    }

    public function test_off_and_anonymous_stealth_render_byte_identical_pages(): void
    {
        foreach (self::PAGES as $path) {
            $this->mode(null);
            $unset = $this->get($path)->assertOk()->getContent();
            $this->assertNoV2($unset, "$path with the flag unset");

            $this->mode('off');
            $this->assertSame($unset, $this->get($path)->assertOk()->getContent(), "$path: off = unset");

            $this->mode('stealth');
            $anon = $this->get($path)->assertOk();
            $this->assertSame($unset, $anon->getContent(), "$path: stealth without the unlock = byte-identical to off");
            $this->assertStringContainsString('s-maxage', (string) $anon->headers->get('Cache-Control'), "$path stays edge-cacheable");
            $this->assertCount(0, $anon->headers->getCookies(), "$path: no cookie for anonymous visitors");

            $forged = $this->withUnencryptedCookie('fl_s', 'eyJrIjoicyJ9.bogus')->get($path)->assertOk();
            $this->assertSame($unset, $forged->getContent(), "$path: forged cookie = public page");
            $this->unencryptedCookies = [];
        }
    }

    public function test_stealth_unlock_gets_the_body_class_and_stylesheet_privately(): void
    {
        $this->mode('stealth');
        foreach (self::PAGES as $path) {
            $r = $this->withUnencryptedCookie('fl_s', $this->cookieValue())->get($path)->assertOk();
            $html = $r->getContent();
            $this->assertMatchesRegularExpression('/<body class="[^"]* site-v2">/', $html, $path);
            $this->assertMatchesRegularExpression('#<link rel="stylesheet" href="/css/v2\.css[^"]*">#', $html, $path);
            $this->assertStringContainsString('no-store', (string) $r->headers->get('Cache-Control'), "$path: stealth render never shared");
        }
    }

    public function test_on_shows_v2_to_everyone_and_keeps_pages_cacheable(): void
    {
        $this->mode('on');
        foreach (self::PAGES as $path) {
            $r = $this->get($path)->assertOk();
            $html = $r->getContent();
            $this->assertMatchesRegularExpression('/<body class="[^"]* site-v2">/', $html, $path);
            $this->assertSame(1, substr_count($html, 'v2.css'), "$path links the stylesheet once");
            $this->assertLessThan(strpos($html, 'v2.css'), strpos($html, 'css/app.css'), "$path: v2.css after app.css");
            $this->assertStringContainsString('s-maxage', (string) $r->headers->get('Cache-Control'), "$path: public v2 stays edge-cacheable");
        }
    }

    public function test_v2_navigation_and_footer_replace_the_v1_chrome(): void
    {
        $v1 = $this->get('/privacy')->assertOk()->getContent();
        $this->assertStringContainsString('FUD news', $v1, 'v1 footer untouched while off');
        $this->assertStringContainsString('class="powered-by"', $this->get('/dust')->assertOk()->getContent());

        $this->mode('on');
        $html = $this->get('/privacy')->assertOk()->getContent();
        preg_match('#<nav id="main-nav".*?</nav>#s', $html, $nav);
        preg_match('#<footer id="footer".*?</footer>#s', $html, $foot);
        $this->assertNotEmpty($nav);
        $this->assertNotEmpty($foot);
        // Builder · Marketplace · Showroom · ĐUST · (Islands when enabled) · Story, in this order
        preg_match_all('#<li class="[^"]*"(?: id="nav-[a-z]+")?>\s*<a href="[^"]*">([^<]+)</a>#', $nav[0], $top);
        $this->assertSame(['Builder', 'Marketplace', 'Showroom', 'ĐUST', 'Story'], $top[1]);
        $this->assertStringContainsString('Connect wallet', $nav[0]);
        foreach (['fudnews.com', 'x.com/flovatar', 'instagram.com/flovatar_nft', 'youtube.com/@flovatar_live', 'Discord', 'Powered by', 'Flow Wallet', 'Dapper', 'Emerald City', '.find'] as $needle) {
            $this->assertStringContainsString($needle, $foot[0], "footer: $needle");
        }
        foreach (['MoonPay', 'moonpay', 'apps.apple.com', 'play.google.com', 'C_3PFLO', 'meme-maker', 'land-sale', 'class="powered-by"', "\u{00D0}"] as $gone) {
            $this->assertStringNotContainsString($gone, $html, "v2 page still shows $gone");
        }

        // every internal v1 navigation destination is still linked from the v2 chrome
        preg_match('#<nav id="main-nav".*?</nav>#s', $v1, $oldNav);
        preg_match_all('#href="(/[^"\#]*|https?://localhost/[^"\#]*)"#', $oldNav[0], $old);
        foreach (array_unique($old[1]) as $href) {
            $this->assertStringContainsString('href="'.$href, $nav[0].$foot[0], "v1 nav destination $href is unreachable in v2");
        }
    }

    public function test_v2_sign_up_opens_the_passkey_form_directly(): void
    {
        // Luca, 2 Dec 2026: the nav "Sign up" goes straight to the passkey form; wallets use "Connect wallet".
        config(['stealth.features.site_v2' => 'on', 'stealth.features.passkey' => 'on', 'passkey.login_enabled' => true,
            'passkey.enabled' => true, 'services.flow.network' => 'testnet', 'services.flow.rest' => 'https://rest-testnet.onflow.org']);
        $html = $this->get('/privacy')->assertOk()->getContent();
        preg_match('#<nav id="main-nav".*?</nav>#s', $html, $nav);
        $this->assertNotEmpty($nav);
        $this->assertGreaterThanOrEqual(1, substr_count($nav[0], "\$dispatch('open-signin', { step: 'passkey' })"));
        $this->assertStringNotContainsString("\$dispatch('open-signin')\"", $nav[0], 'no Sign up left on the chooser');
        $this->assertStringContainsString('Connect wallet', $nav[0]);
        $this->assertStringContainsString('@open-signin.window="openSignin($event.detail)"', $html, 'modal reads the requested step');
    }

    public function test_islands_entry_follows_its_own_flag_in_the_v2_navigation(): void
    {
        config(['stealth.features.site_v2' => 'on', 'stealth.features.islands' => 'on', 'islands.contract' => '0x2c6a4c4342aeca55']);
        $html = $this->get('/privacy')->assertOk()->getContent();
        $this->assertStringContainsString('data-islands="nav"', $html);
        $this->assertMatchesRegularExpression('#ĐUST</a>.*?id="nav-islands".*?id="nav-explore"#s', $html, 'Islands sits between ĐUST and Story');
    }

    public function test_explore_v2_drops_the_retired_tiles_only_in_v2(): void
    {
        // FUD News stays (Luca, 2 Dec 2026: "you removed fudnews.com from the Explore page. put it back")
        $retired = ['LAND SALE', 'Mobile app', 'C-3PFLO', 'Treasure Hunt', 'Meme Generator', 'Github'];
        $v1 = $this->get('/explore')->assertOk()->getContent();
        foreach ($retired as $t) {
            $this->assertStringContainsString($t, $v1, "v1 explore keeps $t");
        }
        $this->mode('on');
        $v2 = $this->get('/explore')->assertOk()->getContent();
        foreach ($retired as $t) {
            $this->assertStringNotContainsString($t, $v2, "v2 explore still shows $t");
        }
        foreach (['Get Started', 'Story', 'The Blog', 'Flova Labs', 'FUD News', 'Flov Dev', 'Showroom', 'Flova Wiki', 'Social channels'] as $kept) {
            $this->assertStringContainsString('<h2>'.$kept.'</h2>', $v2, "v2 explore keeps $kept");
        }
        $this->assertSame(9, substr_count($v2, '<div class="row'), 'same row markup, 9 tiles');
        $this->assertStringContainsString('href="https://fudnews.com/"', $v2, 'FUD News link in the explore list');
    }

    public function test_dust_page_v2_spells_the_token_with_a_stroke_and_promises_nothing(): void
    {
        $this->mode('on');
        $html = $this->get('/dust')->assertOk()->getContent();
        $this->assertStringContainsString('What is ĐUST?', $html);
        $this->assertStringNotContainsString("\u{00D0}", $html, 'no Ð (U+00D0) left');
        foreach (['Coming soon', 'Ordinals', 'Series 2 NFT', 'Terrakit™'] as $gone) {
            $this->assertStringNotContainsString($gone, $html);
        }
        foreach (['How to earn ĐUST', 'Upgrade Flobits', 'Name your Flovatar', 'Write a Bio', 'Add a Location', 'Unlock 3D Assets', 'Fully Tradable'] as $kept) {
            $this->assertStringContainsString($kept, $html);
        }
    }

    public function test_swap_widget_stays_on_the_dust_page_in_v2(): void
    {
        config(['stealth.features.site_v2' => 'on', 'stealth.features.swap' => 'on']);
        $html = $this->get('/dust')->assertOk()->getContent();
        $this->assertStringContainsString('class="dust-swap-section" id="swap" x-data="dustSwapWidget()"', $html, 'swap widget partial rendered');
        $this->assertStringContainsString('href="/dust#swap" class="dust-rate-chip"', $html, 'rate chip in the navigation');
        $this->assertStringContainsString('<a href="/dust#swap">Swap ĐUST</a>', $html, 'swap entry in the menus');
        $this->assertStringContainsString('window.DUST_SWAP', $html);
        $this->assertLessThan(strpos($html, 'class="explore-features dust-features"'), strpos($html, 'dust-swap-section'), 'widget keeps its place above the feature rows');
    }

    public function test_polish_maps_the_eth_glyph_only(): void
    {
        $this->assertSame("ĐUST 'Đ '+price DUST", SiteV2::polish("\u{00D0}UST '\u{00D0} '+price DUST"));
        $this->assertSame('ĐUST', SiteV2::polish("\u{00D0}UST"));
        $this->assertSame('DUST Đ', SiteV2::polish('DUST Đ'));
    }

    public function test_static_builds_see_v2_only_when_on(): void
    {
        $this->mode('stealth');
        $this->assertFalse(SiteV2::active(\Illuminate\Http\Request::create('/')), 'static/console renders = off in stealth');
        $this->mode('on');
        $this->assertTrue(SiteV2::active(\Illuminate\Http\Request::create('/')));
    }

    public function test_stylesheet_url_survives_a_manifest_without_the_entry(): void
    {
        $this->assertStringStartsWith('/css/v2.css', SiteV2::cssUrl());
    }

    public function test_every_rule_of_the_stylesheet_is_scoped_to_the_body_class(): void
    {
        $css = public_path('css/v2.css');
        if (! is_file($css)) {
            $this->markTestSkipped('public/css/v2.css not built (npm run production)');
        }
        $src = (string) preg_replace('#/\*.*?\*/#s', '', (string) file_get_contents($css));
        // drop at-rule preludes and keyframe/font-face bodies, keep style-rule selectors
        $src = (string) preg_replace('#@(keyframes|font-face|property)[^{]*\{(?:[^{}]*\{[^{}]*\})*[^{}]*\}#', '', $src);
        $src = (string) preg_replace('#@(media|supports|container|layer)[^{]*\{#', '', $src);
        preg_match_all('#([^{}]+)\{[^{}]*\}#', $src, $m);
        $bad = [];
        foreach ($m[1] as $selectors) {
            foreach (explode(',', $selectors) as $sel) {
                $sel = trim($sel);
                if ($sel !== '' && ! str_contains($sel, '.site-v2')) {
                    $bad[] = $sel;
                }
            }
        }
        $this->assertSame([], array_slice(array_values(array_unique($bad)), 0, 10), 'unscoped selectors in v2.css');
    }
}
