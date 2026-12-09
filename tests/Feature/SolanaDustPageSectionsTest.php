<?php

namespace Tests\Feature;

use App\Http\Middleware\ThrottleRequestsPerRoute;
use App\Support\DustPage;
use App\Support\Stealth;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * /dust announce-later sections on the Solana site (App\Support\DustPage, Solana-branch version): "Design with Desiglicious"
 * (DUST_PAGE_DESIGLICIOUS_MODE) and "The ĐUST marketplace" (DUST_PAGE_SOLANA_MARKET_MODE, Solana host + its market only),
 * each off | stealth | on. Off and stealth-anonymous = byte-identical page; stealth renders are never shared.
 */
class SolanaDustPageSectionsTest extends TestCase
{
    private const SECRET = 'test-stealth-secret-0123456789abcdef-XYZ';

    private const SOL = 'solana.example.test';

    private const SOL_URL = 'http://'.self::SOL;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'session.driver' => 'array',
            'cache.default' => 'array',
            'headless.enabled' => false,
            'app.banner' => '',
            'services.flow.network' => 'testnet',
            'flovatar.dustSwap.enabled' => false,
            'portal.enabled' => false, 'portal.host' => '',
            'solana_site.hosts' => [self::SOL], 'solana_site.url' => '', 'solana_site.flow_url' => '',
            'solana_site.force_v2' => true, 'solana_site.flow_pill' => false,
            'solana_nav.welcome' => false, 'solana_chain.enabled' => false,
            'solana_market.enabled' => true, 'solana_market.host' => self::SOL,
            'stealth.secret' => self::SECRET,
            'stealth.admin_addresses' => [],
            'stealth.features' => ['passkey' => null, 'dust_market' => null, 'quests' => null, 'swap' => null, 'terrakit' => null,
                'islands' => null, 'fub' => null, 'rewind' => null, 'site_v2' => null, 'dust_desig' => null, 'dust_sol_market' => null],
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

    private function anon(string $base = self::SOL_URL): string
    {
        $this->flushHeaders();

        return $this->get($base.'/dust')->assertOk()->getContent();
    }

    private function unlocked()
    {
        $this->flushHeaders();

        return $this->withUnencryptedCookie('fl_s', Stealth::makeCookie('s', null, 60)->getValue())->get(self::SOL_URL.'/dust')->assertOk();
    }

    public function test_flags_default_off_and_are_stealth_features(): void
    {
        $cfg = file_get_contents(base_path('config/stealth.php'));
        $this->assertStringContainsString("'dust_desig' => env('DUST_PAGE_DESIGLICIOUS_MODE')", $cfg);
        $this->assertStringContainsString("'dust_sol_market' => env('DUST_PAGE_SOLANA_MARKET_MODE')", $cfg);
        $this->assertContains(DustPage::DESIGLICIOUS, Stealth::FEATURES);
        $this->assertNotContains(DustPage::DESIGLICIOUS, Stealth::FLOW_CHAIN_FEATURES, 'visible on the Solana host');
        $this->assertNotContains(DustPage::SOLANA_MARKET, Stealth::FLOW_CHAIN_FEATURES);
        $this->assertSame('off', Stealth::mode(DustPage::DESIGLICIOUS));
        $this->assertSame('off', Stealth::mode(DustPage::SOLANA_MARKET));
    }

    public function test_off_renders_nothing_even_unlocked(): void
    {
        $this->modes('off', 'off');
        foreach ([$this->anon(), $this->unlocked()->getContent()] as $html) {
            $this->assertStringNotContainsString('data-dust-section', $html);
            $this->assertStringNotContainsString('Desiglicious', $html);
        }
    }

    public function test_stealth_is_byte_identical_for_anonymous_and_visible_unlocked(): void
    {
        $off = $this->anon();
        $this->modes('stealth', 'stealth');
        $this->assertSame($off, $this->anon(), 'stealth = off for anonymous visitors');

        $gated = $this->unlocked();
        $html = $gated->getContent();
        $this->assertStringContainsString('id="dust-desiglicious"', $html);
        $this->assertStringContainsString('href="'.self::SOL_URL.'/fub"', $html);
        $this->assertStringContainsString('<div class="row" id="dust-market"', $html);
        $this->assertStringContainsString('right here on Solana', $html);
        $this->assertStringContainsString('href="'.self::SOL_URL.'/market"', $html);
        $this->assertStringContainsString('no-store', (string) $gated->headers->get('Cache-Control'), 'stealth render never shared');
    }

    public function test_each_flag_on_its_own_and_market_needs_the_market_here(): void
    {
        $this->modes('on', 'off');
        $html = $this->anon();
        $this->assertStringContainsString('id="dust-desiglicious"', $html);
        $this->assertStringNotContainsString('id="dust-market"', $html);

        $this->modes('off', 'on');
        $html = $this->anon();
        $this->assertStringNotContainsString('id="dust-desiglicious"', $html);
        $this->assertStringContainsString('id="dust-market"', $html);

        config(['solana_market.enabled' => false]);
        $this->assertStringNotContainsString('id="dust-market"', $this->anon(), 'no market on this host = no row');
    }

    public function test_flow_host_of_this_branch_never_shows_the_market_row(): void
    {
        $this->modes('on', 'on');
        config(['stealth.features.site_v2' => 'on']);
        $html = $this->anon('http://localhost');
        $this->assertStringNotContainsString('id="dust-market"', $html);
    }
}
