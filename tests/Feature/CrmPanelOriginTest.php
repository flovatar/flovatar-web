<?php

namespace Tests\Feature;

use App\Services\Crm\PreviewFonts;
use Illuminate\Support\Facades\Http;
use Livewire\Mechanisms\HandleRequests\EndpointResolver;
use Tests\CrmTestCase;

/**
 * Admin panel behind the headless Worker: the page, the Livewire update endpoint, Livewire JS and the Filament assets
 * must all be same-origin with the host the browser is on (the Worker's frontend host), not the origin host the
 * request reaches Laravel on. The Livewire endpoint carries the panel gate (404 + no cookie for anonymous visitors).
 * The email preview inlines its web fonts (sandboxed srcdoc iframe = opaque origin, remote fonts would need CORS).
 */
class CrmPanelOriginTest extends CrmTestCase
{
    private const WORKER_IP = '2a06:98c0:3600::103';

    protected function setUp(): void
    {
        parent::setUp();
        config(['headless.frontend_url' => 'https://front.example.test', 'headless.worker_ips' => ['2a06:98c0::/29']]);
    }

    private function viaWorker(string $forwardedHost = 'front.example.test'): static
    {
        return $this->withServerVariables(['REMOTE_ADDR' => self::WORKER_IP])->withHeaders([
            'X-Headless-Proxy' => '1', 'X-Forwarded-Host' => $forwardedHost, 'X-Forwarded-Proto' => 'https',
            'X-Headless-Client-IP' => '203.0.113.5',
        ]);
    }

    /** A well-formed update request (bogus checksum): past the gate Livewire rejects it with a non-404 error. */
    private function livewirePost(): \Illuminate\Testing\TestResponse
    {
        $component = ['snapshot' => json_encode(['data' => [], 'memo' => ['id' => 'x', 'name' => 'x'], 'checksum' => 'bogus']),
            'updates' => [], 'calls' => []];

        return $this->postJson(EndpointResolver::updatePath(), ['_token' => 'x', 'components' => [$component]], ['X-Livewire' => '1']);
    }

    public function test_panel_through_the_worker_uses_the_frontend_host_for_livewire_and_filament_assets(): void
    {
        $html = $this->asAdmin()->viaWorker()->get('https://origin.example.test/admin')->assertOk()->getContent();

        $this->assertStringContainsString('data-update-uri="https://front.example.test'.EndpointResolver::updatePath().'"', $html);
        $this->assertMatchesRegularExpression('~src="https://front\.example\.test/livewire-[0-9a-f]{8}/livewire(\.min)?\.js~', $html);
        $this->assertStringContainsString('https://front.example.test/css/filament/', $html);
        $this->assertStringContainsString('https://front.example.test/js/filament/', $html);
        // (Livewire's snapshot memo keeps the request's own scheme+host JSON-escaped, "https:\/\/origin…": a server-side
        // consistency check between page and update request, both of which reach the origin host — not a browser URL)
        $this->assertStringNotContainsString('https://origin.example.test', $html, 'no panel URL may point at the origin host');
        $this->assertStringNotContainsString('//origin.example.test/', $html);
    }

    public function test_an_unknown_forwarded_host_falls_back_to_the_frontend_url(): void
    {
        $html = $this->asAdmin()->viaWorker('evil.example.net')->get('https://origin.example.test/admin')->assertOk()->getContent();

        $this->assertStringContainsString('data-update-uri="https://front.example.test/', $html);
        $this->assertStringNotContainsString('evil.example.net', $html);
    }

    public function test_the_app_url_host_is_accepted_as_forwarded_host(): void
    {
        $html = $this->asAdmin()->viaWorker('example.test')->get('https://origin.example.test/admin')->assertOk()->getContent();

        $this->assertStringContainsString('data-update-uri="https://example.test/', $html);
    }

    public function test_direct_origin_requests_keep_their_own_host(): void
    {
        // not from the Workers range: the proxy headers are ignored (spoofing them changes nothing)
        $html = $this->asAdmin()->withHeaders(['X-Headless-Proxy' => '1', 'X-Forwarded-Host' => 'front.example.test'])
            ->get('https://origin.example.test/admin')->assertOk()->getContent();

        $this->assertStringContainsString('data-update-uri="https://origin.example.test/', $html);
        $this->assertStringNotContainsString('front.example.test', $html);
    }

    public function test_public_pages_through_the_worker_are_not_affected(): void
    {
        $this->viaWorker()->get('https://origin.example.test/csrf-token');
        $this->assertSame('https://origin.example.test/x', url('/x'), 'root URL forced outside the panel');
    }

    public function test_anonymous_livewire_update_is_a_plain_404_without_cookies(): void
    {
        config(['session.driver' => 'file']);
        $r = $this->livewirePost();
        $r->assertNotFound();
        $this->assertSame([], $r->headers->getCookies(), 'the Livewire endpoint must not start a session for anonymous visitors');
    }

    public function test_livewire_update_is_404_for_non_admin_sessions_and_when_crm_is_disabled(): void
    {
        $this->asWallet(self::OTHER)->withCredentials()->livewirePost()->assertNotFound();
        config(['crm.enabled' => false]);
        $this->asAdmin()->withCredentials()->livewirePost()->assertNotFound();
    }

    public function test_livewire_update_reaches_livewire_for_admins(): void
    {
        $r = $this->asAdmin()->withCredentials()->livewirePost();
        $this->assertNotSame(404, $r->status(), substr((string) $r->getContent(), 0, 300));
    }

    public function test_update_route_is_the_gated_one(): void
    {
        $route = app('router')->getRoutes()->getByName('crm.livewire.update');
        $this->assertNotNull($route);
        $mw = $route->gatherMiddleware();
        $this->assertContains(\App\Http\Middleware\CrmPanelPrecheck::class, $mw);
        $this->assertContains(\App\Http\Middleware\EnsureCrmAdmin::class, $mw);
        $this->assertSame(EndpointResolver::updatePath(), '/'.ltrim(app('livewire')->getUpdateUri(), '/'));
    }

    public function test_preview_fonts_are_inlined_and_unreachable_fonts_dropped(): void
    {
        Http::fake([
            'fonts.example.test/ok.woff2' => Http::response('wOF2'.str_repeat("\0", 60), 200),
            'fonts.example.test/html.woff2' => Http::response('<html>challenge</html>', 200),
            'fonts.example.test/gone.woff2' => Http::response('', 404),
        ]);
        $css = "@font-face{src:url('https://fonts.example.test/ok.woff2') format('woff2')}"
            .'@font-face{src:url("https://fonts.example.test/html.woff2") format("woff2")}'
            .'@font-face{src:url(https://fonts.example.test/gone.woff2) format("woff2")}';
        $out = app(PreviewFonts::class)->inline('<style>'.$css.'</style><p style="background:url(https://img.example.test/a.png)">x</p>');

        $this->assertStringContainsString("url('data:font/woff2;base64,".base64_encode('wOF2'.str_repeat("\0", 60))."')", $out);
        $this->assertSame(2, substr_count($out, "local('crm-preview-unavailable')"));
        $this->assertStringNotContainsString('fonts.example.test', $out);
        $this->assertStringContainsString('https://img.example.test/a.png', $out, 'images are left alone');

        app(PreviewFonts::class)->inline($css);
        Http::assertSentCount(3); // cached, hits and misses alike
    }

    public function test_campaign_preview_has_no_remote_font_urls(): void
    {
        Http::fake(['brand.example.test/*' => Http::response('wOF2'.str_repeat('a', 40), 200)]);
        $c = \App\Models\Crm\Campaign::create(['name' => 'Issue', 'subject' => 'Hi', 'html' => '<html><head><style>'
            ."@font-face{font-family:'B';src:url('https://brand.example.test/fonts/b.woff2') format('woff2')}"
            .'</style></head><body><p>Hello {{first_name}}</p></body></html>']);

        $html = $this->asAdmin()->get('/admin/campaigns/'.$c->id)->assertOk()->getContent();
        $this->assertStringContainsString('data:font/woff2;base64,', $html);
        $this->assertStringNotContainsString('brand.example.test/fonts', $html);
        $this->assertStringContainsString('https://brand.example.test/fonts/b.woff2', $c->fresh()->html, 'stored/sent HTML untouched');
    }
}
