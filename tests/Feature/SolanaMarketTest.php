<?php

namespace Tests\Feature;

use App\Services\SolanaIslands\Rpc;
use App\Services\SolanaMarket\Market;
use App\Services\SolanaMarket\MarketDecoder;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Flovatar market on Solana (config/solana_market.php, docs/SOLANA-MARKET.md): off by default; host-only pages; the
 * decoders read real devnet bytes (tests/Fixtures/sol-market-devnet.json: a TCMP ListState priced in ĐUST and two
 * page-made transactions — a ĐUST buy and a SOL listing); /market/api/send only broadcasts signed TCMP transactions.
 */
class SolanaMarketTest extends TestCase
{
    private const HOST = 'solana.example.test';

    private array $fx;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMix();
        $this->fx = json_decode((string) file_get_contents(base_path('tests/Fixtures/sol-market-devnet.json')), true);
        config(['session.driver' => 'array', 'cache.default' => 'array', 'app.banner' => '', 'portal.privy.app_id' => '',
            'solana_market.rpc_url' => 'https://rpc.example.test/?api-key=secret']);
        Cache::flush();
    }

    private function loadRoutes(array $config): void
    {
        config($config);
        Route::setRoutes(new RouteCollection());
        Route::middleware('web')->group(base_path('routes/web.php'));
        Route::getRoutes()->refreshNameLookups();
    }

    public function test_off_by_default_and_host_only(): void
    {
        $this->loadRoutes(['solana_market.enabled' => false, 'solana_market.host' => self::HOST]);
        $this->assertFalse(Route::has('sol-market.index'));

        $this->loadRoutes(['solana_market.enabled' => true, 'solana_market.host' => self::HOST]);
        $this->assertTrue(Route::has('sol-market.index'));
        $page = $this->get('http://'.self::HOST.'/market');
        $page->assertOk()->assertSee('window.SOL_MARKET', false)->assertSee('TCMPhJdwDryooaGtiocG1u3xcYbRpiJzb283XfCZsDp', false);
        $this->assertStringNotContainsString('api-key=secret', $page->getContent());
        $this->get('http://'.self::HOST.'/get-dust')->assertOk()->assertSee('Not on devnet');
        $this->get('http://'.self::HOST.'/market/item/6S6T95JwEgykgFahhrUJoTw2Km9MexmRCMa2h7aVsuyB')->assertOk();
        $this->get('http://'.self::HOST.'/market/item/not-an-address')->assertNotFound();
    }

    public function test_pages_use_the_site_v2_layout_and_the_site_wallet(): void
    {
        $this->loadRoutes(['solana_market.enabled' => true, 'solana_market.host' => self::HOST, 'solana_site.hosts' => [self::HOST]]);
        $html = (string) $this->get('http://'.self::HOST.'/market')->assertOk()->getContent();
        $this->assertStringContainsString('site-v2', $html);
        $this->assertStringContainsString('chain-solana', $html);
        $this->assertStringContainsString('window.SOL_WALLET', $html);          // the site wallet (W1) on this page
        $this->assertStringContainsString('window.SOL_MARKET', $html);
        $this->assertStringContainsString('class="sol-tabs sm-tabs"', $html);
        $this->assertStringNotContainsString('si-sheet', $html);                // no wallet sheet of the market's own
        $this->assertStringNotContainsString('PORTAL_PRIVY', $html);
        $this->assertStringNotContainsString('api-key=secret', $html);
        $this->assertLessThan(strpos($html, '<body'), strpos($html, 'window.SOL_MARKET')); // in <head>, before app.js starts Alpine
        foreach (['/market/me', '/market/activity', '/get-dust', '/market/item/6S6T95JwEgykgFahhrUJoTw2Km9MexmRCMa2h7aVsuyB'] as $path) {
            $this->assertStringContainsString('site-v2', (string) $this->get('http://'.self::HOST.$path)->assertOk()->getContent(), $path);
        }
    }

    public function test_market_routes_win_over_the_flow_only_list(): void
    {
        // host-bound + sol-market.* names: even with /market on the Flow-only list the Solana market answers; the Flow
        // storefront /marketplace keeps the "lives on Flow" note
        $only = ['solana_site.hosts' => [self::HOST], 'solana_site.flow_only' => ['market', 'market/*', 'get-dust', 'marketplace', 'marketplace/*']];
        $this->loadRoutes(['solana_market.enabled' => true, 'solana_market.host' => self::HOST] + $only);
        foreach (['/market', '/market/me', '/market/activity', '/get-dust'] as $path) {
            $this->assertStringNotContainsString('This feature lives on Flow', (string) $this->get('http://'.self::HOST.$path)->assertOk()->getContent(), $path);
        }
        $this->assertStringContainsString('This feature lives on Flow', (string) $this->get('http://'.self::HOST.'/marketplace')->getContent());
    }

    public function test_list_state_decoder_on_real_devnet_bytes(): void
    {
        $l = MarketDecoder::listState($this->fx['listState']['address'], base64_decode($this->fx['listState']['data']));
        $this->assertSame('6S6T95JwEgykgFahhrUJoTw2Km9MexmRCMa2h7aVsuyB', $l['asset']);
        $this->assertSame('F2XD8qRCD7eEwqU5du6184hPdCCycuE4BD9dSrbwt3Ht', $l['owner']);
        $this->assertSame('300000000', $l['amount']); // 3 ĐUST
        $this->assertSame('GoviB1iy2QY5kq9wxw7raKGoAdFc9FHHFsnZaWUpY5C5', $l['currency']);
        $this->assertSame('GR9uhyR8ohS7Xz7B3AZhrdUCtqxCGAAZiQsRULX6bkdh', $l['makerBroker']);
        $this->assertSame('F2XD8qRCD7eEwqU5du6184hPdCCycuE4BD9dSrbwt3Ht', $l['rentPayer']);
        $this->assertNull($l['privateTaker']);
        $this->assertNull($l['cosigner']);
        $this->assertNull(MarketDecoder::listState('x', str_repeat("\0", 200)));
        // the currency gPA filter offsets: Option tag at 82, mint at 83
        $raw = base64_decode($this->fx['listState']['data']);
        $this->assertSame(1, ord($raw[82]));
        $this->assertSame('GoviB1iy2QY5kq9wxw7raKGoAdFc9FHHFsnZaWUpY5C5', \App\Services\SolanaIslands\Decoder::b58encode(substr($raw, 83, 32)));
    }

    public function test_activity_events_from_real_transactions(): void
    {
        $m = new Market(new Rpc('https://rpc.example.test/'));
        config(['solana_market.collections' => ['BX2RrKkyCwoceobyTzyK2UXGtYbyqKysY3sMgzdcS3PL' => 'flobot']]);
        [$buy, $list] = array_values($this->fx['tx']);
        $e = $m->eventsOf($buy);
        $this->assertCount(1, $e);
        $this->assertSame(['type' => 'buy', 'asset' => '7VDfYD1EBd6NXEki9R3q3JcjZdVpB6smp7fCcj6gUHeS', 'who' => 'F2XD8qRCD7eEwqU5du6184hPdCCycuE4BD9dSrbwt3Ht',
            'amount' => '100000000', 'currency' => 'GoviB1iy2QY5kq9wxw7raKGoAdFc9FHHFsnZaWUpY5C5'], $e[0]);
        $e = $m->eventsOf($list);
        $this->assertSame('list', $e[0]['type']);
        $this->assertSame('10000000', $e[0]['amount']);
        $this->assertNull($e[0]['currency']);
    }

    public function test_send_refuses_anything_but_signed_tcmp_transactions(): void
    {
        $this->loadRoutes(['solana_market.enabled' => true, 'solana_market.host' => self::HOST]);
        $url = 'http://'.self::HOST.'/market/api/send';
        $this->postJson($url, ['transaction' => 'not base64 !!'])->assertStatus(400);
        // a real signed transaction of another program (from the islands fixtures) is refused before any RPC call
        $islands = json_decode((string) file_get_contents(base_path('tests/Fixtures/sol-islands-devnet.json')), true);
        $wire = $islands['signedTx'] ?? null;
        if ($wire) {
            $this->postJson($url, ['transaction' => $wire])->assertStatus(400)->assertJsonFragment(['error' => 'refused: instruction outside the market program']);
        }
        // an unsigned market transaction (zero signature) is refused: signatures are verified
        $tx = base64_encode(chr(1).str_repeat("\0", 64).chr(1).chr(0).chr(1).chr(2).str_repeat("\1", 32).base64_decode('3T9Hc1nUyNNwMiNwOlZwmGd4XHu7EUUYK3s1BPVbZyY=').str_repeat("\2", 32).chr(1).chr(1).chr(0).chr(0));
        $this->postJson($url, ['transaction' => $tx])->assertStatus(400);
        $this->postJson('http://'.self::HOST.'/market/api/rpc', ['method' => 'sendTransaction', 'params' => []])->assertStatus(403);
    }
}
