<?php

namespace Tests\Feature;

use Illuminate\Http\Request;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * The Portal (config/portal.php, docs/PORTAL.md): off by default; /portal when enabled; the root of the portal host is
 * the portal while every other path of that host (and every other host) stays the normal site.
 */
class PortalTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMix();
        config(['session.driver' => 'array', 'cache.default' => 'array', 'services.flow.network' => 'testnet', 'app.banner' => '',
            'portal.privy.app_id' => '', 'portal.privy.client_id' => '', 'portal.privy.funding' => false]);
    }

    /** routes/web.php reads the portal config when it is loaded: load it again with this test's config. */
    private function loadRoutes(array $config): void
    {
        config($config);
        Route::setRoutes(new RouteCollection());
        Route::middleware('web')->group(base_path('routes/web.php'));
        Route::getRoutes()->refreshNameLookups();
    }

    private function routeName(string $url): ?string
    {
        return Route::getRoutes()->match(Request::create($url))->getName();
    }

    public function test_off_by_default_no_route_at_all(): void
    {
        $this->loadRoutes(['portal.enabled' => false, 'portal.host' => 'solana.example.test']);

        $this->assertFalse(Route::has('portal'));
        $this->assertFalse(Route::has('portal.home'));
        $this->assertSame('home', $this->routeName('http://solana.example.test/'));
        // with the Portal off, /portal is the Flow site's Portal page route (PORTAL_PAGE_MODE, 404 while that mode is off)
        $this->assertSame('portal.page', $this->routeName('http://solana.example.test/portal'));
    }

    public function test_portal_page_when_enabled(): void
    {
        $this->loadRoutes(['portal.enabled' => true, 'portal.host' => '']);

        $this->assertFalse(Route::has('portal.home'));
        $response = $this->get('/portal');
        $response->assertOk();
        $response->assertSee('x-data="portal"', false);
        $response->assertSee('x-ref="sparks"', false);
        // the WebGL porthole canvas, and the flat ring it falls back to
        $response->assertSee('x-ref="gl"', false);
        $response->assertSee('class="pt-gate is-gl-wait"', false);
        $response->assertSee('pt-swirl', false);
        $response->assertSee('"apiBase":"\/portal-api"', false);
        $response->assertSee('"network":"testnet"', false);
        // four numbered steps, the two actions of the crossing, the one-way warning
        foreach (['Choose your destination', 'Step into the portal', 'Cross', 'Arrival', 'Send through the portal', 'One way, for now.', 'Your crossings',
            'Create your Solana account with email', 'Send code', 'Sign in with Face ID / passkey', 'Add Face ID for faster sign-in next time', 'I already have a Solana wallet', 'First, add SOL to your account', 'Where are my Flovatars?'] as $text) {
            $response->assertSee($text);
        }
        $this->assertSame(4, substr_count($response->getContent(), 'class="pt-step"'));
        // email is the sign-up; no mandatory passkey step, no social buttons
        $response->assertDontSee('Save with Face ID');
        $response->assertDontSee('Continue with Google');
        // no Privy App ID configured: the Solana account is off (the page then offers the wallets only)
        $response->assertSee('"privy":null', false);
        // testnet: never indexed; no session, no cookie (a static, cacheable page)
        $response->assertSee('<meta name="robots" content="noindex, nofollow">', false);
        $this->assertSame([], $response->headers->getCookies());
        // not the Solana host: the page's own header and footer line, nothing of the site round it
        // (the Solana host: SolanaSiteTest::test_portal_on_the_solana_host_sits_under_the_site_navigation_and_footer)
        $html = $response->getContent();
        $this->assertStringContainsString('<body class="pt-body">', $html);
        $this->assertMatchesRegularExpression('#<header class="pt-top">\s*<a class="pt-logo" href="https://flovatar.com" aria-label="Flovatar">#', $html);
        $this->assertStringContainsString('<a class="pt-top__link" href="#crossings">Your crossings</a>', $html);
        $this->assertStringContainsString('<a href="https://flovatar.com">flovatar.com</a>', $html);
        foreach (['main-nav', 'portal-site.css', 'SOL_WALLET', 'sol-wallet.js', 'v2-chain', 'id="footer"', 'pt-hero__top', 'pt-site', 'site-v2', 'data-portal-site'] as $absent) {
            $this->assertStringNotContainsString($absent, $html, "$absent off the Solana host");
        }
    }

    public function test_root_of_the_portal_host_is_the_portal_and_the_rest_is_the_site(): void
    {
        $this->loadRoutes(['portal.enabled' => true, 'portal.host' => 'solana.example.test']);

        $this->assertSame('portal.home', $this->routeName('https://solana.example.test/'));
        $this->assertSame('portal', $this->routeName('https://solana.example.test/portal'));
        $this->assertSame('marketplace', $this->routeName('https://solana.example.test/marketplace'));
        $this->assertSame('collection', $this->routeName('https://solana.example.test/collection/0x27407eda8e2bb47c'));
        // other hosts keep their homepage
        $this->assertSame('home', $this->routeName('https://testnet.example.test/'));
        $this->assertSame('portal', $this->routeName('https://testnet.example.test/portal'));

        $response = $this->get('https://solana.example.test/');
        $response->assertOk();
        $response->assertSee('x-data="portal"', false);
    }

    public function test_face_id_account_needs_the_public_app_id_and_the_built_script(): void
    {
        $dir = 'js/portal-privy-test-'.bin2hex(random_bytes(4));
        $this->loadRoutes(['portal.enabled' => true, 'portal.host' => '', 'portal.privy.dir' => $dir,
            'portal.privy.app_id' => 'cmtestappid0000000000000', 'portal.privy.client_id' => '', 'portal.privy.funding' => false]);

        // App ID set but the script was never built (npm run portal:privy): still off
        $this->get('/portal')->assertOk()->assertSee('"privy":null', false);

        @mkdir(public_path($dir), 0777, true);
        file_put_contents(public_path($dir.'/manifest.json'), json_encode(['entry' => 'index.js', 'id' => 'abc123def456']));
        try {
            $response = $this->get('/portal');
            $response->assertOk();
            $response->assertSee('"privy":{"appId":"cmtestappid0000000000000","clientId":"","chunk":"\/'.str_replace('/', '\/', $dir).'\/index.js?id=abc123def456","funding":false,"loginMethods":["email"]}', false);
            // PORTAL_PRIVY_LOGIN_METHODS: filtered, fixed order; unknown names dropped; empty = email
            config(['portal.privy.login_methods' => 'Apple, email, sms, google']);
            $this->get('/portal')->assertSee('"loginMethods":["email","google","apple"]', false);
            config(['portal.privy.login_methods' => ' , nope']);
            $this->get('/portal')->assertSee('"loginMethods":["email"]', false);
            config(['portal.privy.login_methods' => 'email']);
            // the script itself is never referenced by the markup: the page imports it on first use
            $response->assertDontSee('<script src="/'.$dir, false);
            $this->assertSame([], $response->headers->getCookies());

            // a manifest naming anything but a plain .js file is ignored
            file_put_contents(public_path($dir.'/manifest.json'), json_encode(['entry' => '../x.js', 'id' => 'a']));
            $this->get('/portal')->assertSee('"privy":null', false);
            // a malformed App ID is ignored
            file_put_contents(public_path($dir.'/manifest.json'), json_encode(['entry' => 'index.js', 'id' => 'a']));
            config(['portal.privy.app_id' => 'not an id"<']);
            $this->get('/portal')->assertSee('"privy":null', false);
        } finally {
            @unlink(public_path($dir.'/manifest.json'));
            @rmdir(public_path($dir));
        }
    }

    public function test_banner_and_mainnet_meta(): void
    {
        $this->loadRoutes(['portal.enabled' => true, 'portal.host' => '', 'app.banner' => 'TESTNET - nothing here is real']);
        $this->get('/portal')->assertSee('id="env-banner"', false)->assertSee('TESTNET - nothing here is real');

        config(['services.flow.network' => 'mainnet', 'app.banner' => '']);
        $response = $this->get('/portal');
        $response->assertDontSee('name="robots"', false);
        $response->assertDontSee('id="env-banner"', false);
        $response->assertSee('"flowscan":"https:\/\/www.flowscan.io"', false);
    }
}
