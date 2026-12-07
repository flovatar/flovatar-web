<?php

namespace Tests\Feature;

use App\Http\Middleware\ThrottleRequestsPerRoute;
use App\Support\DustPage;
use App\Support\Stealth;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * /dust announce-later sections (App\Support\DustPage): "Design with Desiglicious" (DUST_PAGE_DESIGLICIOUS_MODE) and
 * "The ĐUST marketplace" on Solana (DUST_PAGE_SOLANA_MARKET_MODE + SOLANA_POINTERS), each off | stealth | on on its own.
 * Off and stealth-anonymous = byte-identical page; stealth renders only for the unlock cookie and are never shared.
 */
class DustPageSectionsTest extends TestCase
{
    private const SECRET = 'test-stealth-secret-0123456789abcdef-XYZ';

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
            'stealth.secret' => self::SECRET,
            'stealth.admin_addresses' => [],
            'stealth.features' => ['site_v2' => 'on', 'dust_desig' => null, 'dust_sol_market' => null],
            'solana_site.hosts' => [],
            'solana_site.url' => '',
            'solana_pointers.enabled' => true,
            'solana_pointers.url' => 'https://solana.flovatar.com',
            'solana_pointers.portal_url' => 'https://solana.flovatar.com/',
            'dust_page.desiglicious_url' => '',
            'dust_page.solana_market_url' => '',
        ]);
        DB::purge();
        $this->withoutMiddleware(ThrottleRequestsPerRoute::class);
    }

    private function modes(?string $desig, ?string $market): void
    {
        config(['stealth.features.dust_desig' => $desig, 'stealth.features.dust_sol_market' => $market]);
    }

    private function anon(): string
    {
        $this->flushHeaders();

        return $this->get('/dust')->assertOk()->getContent();
    }

    private function unlocked()
    {
        $this->flushHeaders();

        return $this->withUnencryptedCookie('fl_s', Stealth::makeCookie('s', null, 60)->getValue())->get('/dust')->assertOk();
    }

    public function test_flags_default_off_and_are_stealth_features(): void
    {
        $cfg = file_get_contents(base_path('config/stealth.php'));
        $this->assertStringContainsString("'dust_desig' => env('DUST_PAGE_DESIGLICIOUS_MODE')", $cfg);
        $this->assertStringContainsString("'dust_sol_market' => env('DUST_PAGE_SOLANA_MARKET_MODE')", $cfg);
        $this->assertContains(DustPage::DESIGLICIOUS, Stealth::FEATURES);
        $this->assertContains(DustPage::SOLANA_MARKET, Stealth::FEATURES);
        $this->assertSame('off', Stealth::mode(DustPage::DESIGLICIOUS));
        $this->assertSame('off', Stealth::mode(DustPage::SOLANA_MARKET));
    }

    public function test_off_renders_nothing_even_unlocked(): void
    {
        $this->modes('off', 'off');
        foreach ([$this->anon(), $this->unlocked()->getContent()] as $html) {
            $this->assertStringNotContainsString('data-dust-section', $html);
            $this->assertStringNotContainsString('Desiglicious', $html);
            $this->assertStringNotContainsString('dust-market', $html);
        }
    }

    public function test_stealth_is_byte_identical_for_anonymous_and_visible_unlocked(): void
    {
        $off = $this->anon();
        $this->modes('stealth', 'stealth');
        $anon = $this->get('/dust')->assertOk();
        $this->assertSame($off, $anon->getContent(), 'stealth = off for anonymous visitors');
        $this->assertStringContainsString('s-maxage', (string) $anon->headers->get('Cache-Control'));

        $gated = $this->unlocked();
        $html = $gated->getContent();
        $this->assertStringContainsString('id="dust-desiglicious"', $html);
        $this->assertStringContainsString('Design with Desiglicious', $html);
        $this->assertStringContainsString('href="https://solana.flovatar.com/fub"', $html);
        $this->assertStringContainsString('id="dust-market"', $html);
        $this->assertStringContainsString('The ĐUST marketplace', $html);
        $this->assertStringContainsString('href="https://solana.flovatar.com/market"', $html);
        $this->assertStringContainsString('no-store', (string) $gated->headers->get('Cache-Control'), 'stealth render never shared');
    }

    public function test_each_flag_on_its_own(): void
    {
        $this->modes('on', 'off');
        $html = $this->anon();
        $this->assertStringContainsString('id="dust-desiglicious"', $html);
        $this->assertStringNotContainsString('id="dust-market"', $html);

        $this->modes('off', 'on');
        $html = $this->anon();
        $this->assertStringNotContainsString('id="dust-desiglicious"', $html);
        $this->assertStringContainsString('id="dust-market"', $html);
        // after the "Next stop" Portal row (row) → alt
        $this->assertStringContainsString('<div class="row alt" id="dust-market"', $html);
        $this->assertLessThan(strpos($html, 'id="dust-market"'), strpos($html, 'id="dust-solana"'));
    }

    public function test_market_needs_the_solana_pointers_and_desiglicious_falls_back_to_this_site(): void
    {
        config(['solana_pointers.enabled' => false]);
        $this->modes('on', 'on');
        $html = $this->anon();
        $this->assertStringNotContainsString('id="dust-market"', $html, 'nothing on Flow names Solana without the pointers');
        $this->assertStringNotContainsString('solana.flovatar.com', $html);
        $this->assertStringContainsString('id="dust-desiglicious"', $html);
        $this->assertMatchesRegularExpression('#href="https?://[^"]+/fub" class="btn-pink">Open Desiglicious#', $html);
    }

    public function test_cta_urls_from_config(): void
    {
        config(['dust_page.desiglicious_url' => 'https://x.example/studio', 'dust_page.solana_market_url' => 'https://y.example/m']);
        $this->modes('on', 'on');
        $html = $this->anon();
        $this->assertStringContainsString('href="https://x.example/studio"', $html);
        $this->assertStringContainsString('href="https://y.example/m"', $html);
    }

    public function test_v1_page_unchanged_with_site_v2_off(): void
    {
        config(['stealth.features.site_v2' => 'off']);
        $off = $this->anon();
        $this->modes('on', 'on');
        $this->assertSame($off, $this->anon(), 'the legacy /dust view has no new sections');
    }
}
