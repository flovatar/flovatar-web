<?php

namespace Tests\Feature;

use Illuminate\Http\Request;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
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
        config(['session.driver' => 'array', 'cache.default' => 'array', 'services.flow.network' => 'testnet', 'app.banner' => '']);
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
        $this->expectException(NotFoundHttpException::class);
        $this->routeName('http://solana.example.test/portal');
    }

    public function test_portal_page_when_enabled(): void
    {
        $this->loadRoutes(['portal.enabled' => true, 'portal.host' => '']);

        $this->assertFalse(Route::has('portal.home'));
        $response = $this->get('/portal');
        $response->assertOk();
        $response->assertSee('x-data="portal"', false);
        $response->assertSee('x-ref="sparks"', false);
        $response->assertSee('"apiBase":"\/portal-api"', false);
        $response->assertSee('"network":"testnet"', false);
        // four numbered steps, the two actions of the crossing, the one-way warning
        foreach (['Choose your destination', 'Step into the portal', 'Cross', 'Arrival', 'Send through the portal', 'One way. Forever.', 'Your crossings'] as $text) {
            $response->assertSee($text);
        }
        $this->assertSame(4, substr_count($response->getContent(), 'class="pt-step"'));
        // testnet: never indexed; no session, no cookie (a static, cacheable page)
        $response->assertSee('<meta name="robots" content="noindex, nofollow">', false);
        $this->assertSame([], $response->headers->getCookies());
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
