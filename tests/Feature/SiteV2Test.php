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
