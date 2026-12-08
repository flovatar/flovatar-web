<?php

namespace Tests\Feature;

use App\Support\SolFubAssistant;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Desiglicious assistant panel gate on the Solana FUB studio (docs/SOLFUB-ASSISTANT.md): only devnet, only the FUB
 * host, only with grants on and a distinct approved API URL; the page carries public config only.
 */
class SolFubAssistantTest extends TestCase
{
    private const HOST = 'solana.example.test';

    // the devnet rehearsal FUB instance (8 Dec 2026); the first devnet instance 83hJ… is closed
    private const PROGRAM = 'HbqHtr3PByc2PhFfT4GHpwQZc521RghtwKFCvPS9iaEW';

    private const OLD_PROGRAM = '83hJbmm6erKXeBHMLk6XNDLnzFTfUzJW3KUUPkKAEXHz';

    private const MINT = '5Q2GN8CkjpZQo2nQJ56LRToSiwbogqhYiCf1ND7ibsiR';

    private const OPERATOR = 'operator-token-0123456789abcdef0123456789';

    private const TOOL = 'tool-token-abcdef0123456789abcdef0123456789';

    private const API = 'https://desig-test.example.test/api/v1';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMix();
        config(['cache.default' => 'array', 'session.driver' => 'array', 'services.flow.network' => 'testnet', 'app.banner' => '', 'portal.privy.app_id' => '', 'fub.contract' => '']);
        $this->app['router']->aliasMiddleware('throttle', ThrottleRequests::class);
    }

    /** @param array<string, mixed> $extra */
    private function on(array $extra = []): void
    {
        config($extra + ['solfub.enabled' => true, 'solfub.host' => self::HOST, 'solfub.cluster' => 'devnet', 'solfub.program_id' => self::PROGRAM,
            'solfub.rpc' => 'https://rpc.devnet.example.test', 'solfub.operator_token' => self::OPERATOR, 'fub.tool_token' => self::TOOL,
            'solfub_assistant.api_url' => self::API, 'solfub_assistant.programs' => [], 'solfub_assistant.dust_mint' => '',
            'solana_market.dust.mint' => self::MINT]);
        Route::setRoutes(new RouteCollection);
        Route::middleware('web')->group(base_path('routes/web.php'));
        Route::getRoutes()->refreshNameLookups();
    }

    private function studio(string $host = self::HOST): TestResponse
    {
        return $this->get('http://'.$host.'/builder/fub/1');
    }

    public function test_panel_renders_with_public_config_only(): void
    {
        $this->on();
        $this->assertTrue(SolFubAssistant::enabled());
        $r = $this->studio()->assertOk();
        $r->assertSee('window.SOLFUB_ASSISTANT', false);
        $r->assertSee('desig-test.example.test', false);
        $r->assertSee('data-fub="tab-assistant"', false);
        $r->assertSee('aBind(wallet, signedIn, d && d.id)', false);
        $r->assertDontSee(self::TOOL, false);
        $r->assertDontSee(self::OPERATOR, false);
        $this->assertSame(['apiBase' => self::API, 'apiOrigin' => 'https://desig-test.example.test', 'allowLoopback' => false, 'siteHost' => self::HOST, 'cluster' => 'devnet',
            'program' => self::PROGRAM, 'dustMint' => self::MINT],
            $this->app->call(fn () => SolFubAssistant::bootstrap()));
        $r->assertSee('"program":"'.self::PROGRAM.'"', false);
    }

    public function test_panel_follows_the_configured_devnet_program(): void
    {
        // no explicit allowlist: the configured devnet FUB program (rehearsal HbqH…, or the old 83hJ… on an old env)
        $this->on();
        $this->assertTrue(SolFubAssistant::enabled());
        $this->studio()->assertOk()->assertSee('window.SOLFUB_ASSISTANT', false);

        $this->on(['solfub.program_id' => self::OLD_PROGRAM]);
        $this->assertTrue(SolFubAssistant::enabled());
        $this->assertSame(self::OLD_PROGRAM, $this->app->call(fn () => SolFubAssistant::bootstrap())['program']);
    }

    public function test_explicit_allowlist_refuses_other_programs(): void
    {
        $this->on(['solfub_assistant.programs' => [self::PROGRAM]]);
        $this->assertTrue(SolFubAssistant::enabled());

        $this->on(['solfub_assistant.programs' => [self::OLD_PROGRAM], 'solfub.program_id' => self::PROGRAM]);
        $this->assertFalse(SolFubAssistant::enabled());
        $this->studio()->assertOk()->assertDontSee('window.SOLFUB_ASSISTANT', false);
    }

    public function test_never_on_mainnet_even_when_allowlisted(): void
    {
        $this->on(['solfub.cluster' => 'mainnet', 'solfub_assistant.programs' => [self::PROGRAM]]);
        $this->assertFalse(SolFubAssistant::enabled());

        $this->on(['solfub.cluster' => 'mainnet-beta', 'solfub_assistant.programs' => [self::PROGRAM]]);
        $this->assertFalse(SolFubAssistant::enabled());
    }

    public function test_dust_mint_override_and_bad_values(): void
    {
        $this->on(['solfub_assistant.dust_mint' => self::OLD_PROGRAM]);
        $this->assertSame(self::OLD_PROGRAM, $this->app->call(fn () => SolFubAssistant::bootstrap())['dustMint']);

        $this->on(['solana_market.dust.mint' => 'not-a-mint']);
        $this->assertFalse(SolFubAssistant::enabled());

        $this->on(['solfub.program_id' => 'bad program"id']);
        $this->assertFalse(SolFubAssistant::enabled());
    }

    public function test_panel_off_without_api_url_or_grants(): void
    {
        $this->on(['solfub_assistant.api_url' => '']);
        $this->studio()->assertOk()->assertDontSee('window.SOLFUB_ASSISTANT', false);

        $this->on(['fub.tool_token' => '']);
        $this->assertFalse(SolFubAssistant::enabled());
        $this->studio()->assertOk()->assertDontSee('window.SOLFUB_ASSISTANT', false);

        $this->on(['fub.tool_token' => self::OPERATOR]); // tool token = operator token -> grants off
        $this->assertFalse(SolFubAssistant::enabled());
    }

    public function test_panel_refuses_other_clusters_and_programs(): void
    {
        $this->on(['solfub.cluster' => 'localnet', 'solfub.program_id' => self::PROGRAM]);
        $this->assertFalse(SolFubAssistant::enabled());
        $this->studio()->assertOk()->assertDontSee('window.SOLFUB_ASSISTANT', false);

        $this->on(['solfub.program_id' => '11111111111111111111111111111111', 'solfub_assistant.programs' => [self::PROGRAM]]);
        $this->assertFalse(SolFubAssistant::enabled());

        $this->on(['solfub.cluster' => 'mainnet']);
        $this->assertFalse(SolFubAssistant::enabled());
    }

    public function test_panel_only_on_the_solana_host(): void
    {
        $this->on();
        $this->studio('www.example.test')->assertNotFound();
    }

    /** @return array<string, array{0: string, 1: bool}> */
    public static function apiUrls(): array
    {
        return [
            'https base' => ['https://desig.example.test/api/v1', true],
            'https with port' => ['https://desig.example.test:8443/api/v1/', true],
            'plain http' => ['http://desig.example.test/api/v1', false],
            'loopback http in testing' => ['http://127.0.0.1:18470/api/v1', true],
            'userinfo' => ['https://u:p@desig.example.test/api/v1', false],
            'query' => ['https://desig.example.test/api/v1?token=x', false],
            'fragment' => ['https://desig.example.test/api/v1#x', false],
            'javascript' => ['javascript:alert(1)', false],
            'relative' => ['/api/v1', false],
            'own tool api' => ['https://solana.example.test/api/solfub-tools', false],
            'quote' => ['https://desig.example.test/a"b', false],
        ];
    }

    #[DataProvider('apiUrls')]
    public function test_api_url_rules(string $url, bool $ok): void
    {
        $this->on(['solfub_assistant.api_url' => $url]);
        $this->assertSame($ok, SolFubAssistant::api() !== null, $url);
    }

    public function test_loopback_http_refused_in_production(): void
    {
        $this->on(['solfub_assistant.api_url' => 'http://127.0.0.1:18470/api/v1']);
        $this->app['env'] = 'production';
        $this->assertNull(SolFubAssistant::api());
        $this->app['env'] = 'testing';
    }
}
