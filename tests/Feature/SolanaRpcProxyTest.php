<?php

namespace Tests\Feature;

use App\Chain\Solana\RpcProxy;
use App\Chain\Solana\SendRelay;
use App\Http\Middleware\ThrottleRequestsPerRoute;
use App\Services\SolanaIslands\Decoder;
use App\Support\SolFub;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * POST /sol/rpc (App\Http\Controllers\Solana\RpcProxyController + App\Chain\Solana\RpcProxy, config/solana_rpc_proxy.php):
 * the browser JSON-RPC proxy of the Solana host. Only allowlisted methods with rebuilt params reach the server's keyed
 * RPC, transactions only for the site's programs, getProgramAccounts only filtered and only ours (mpl-core by key);
 * limits on body/batch/sends; the keyed URL never shows. The FUB page gets the proxy path; the Flow host has no route.
 */
class SolanaRpcProxyTest extends TestCase
{
    private const SOL = 'solana.example.test';

    private const SOL_URL = 'http://'.self::SOL;

    private const FLOW_URL = 'http://flow.example.test';

    private const FUB = '83hJbmm6erKXeBHMLk6XNDLnzFTfUzJW3KUUPkKAEXHz';

    private const ISLANDS = 'FH1QbyfWsJkmamkuTx9iYRyAKaWn6qnYhRDEvZwcvJv6';

    private const MPL_CORE = 'CoREENxT6tW1HoK8ypY1SxRMZTcVPm7R94rH4PZNhX7d';

    private const UPSTREAM = 'https://devnet.upstream.example.test/?api-key=SECRETKEY0123456789';

    private const OWNER = 'F2XDqAXUNXF1bsCYgL3YxnX6cPmuRkVnFfnswkvYt3Ht';

    /** @var list<array> JSON bodies the fake upstream received */
    private array $sent = [];

    /** fake upstream mode: ok | 429 | down */
    private string $upstream = 'ok';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMix();
        config([
            'session.driver' => 'array', 'cache.default' => 'array', 'headless.enabled' => false, 'app.banner' => '',
            'portal.enabled' => false, 'portal.host' => '',
            'solana_site.hosts' => [self::SOL], 'solana_chain.enabled' => false, 'solana_market.enabled' => false, 'solana_builders.enabled' => false,
            'solana_chain.rpc_url' => self::UPSTREAM, 'solana_chain.helius_key_file' => '',
            'solana_islands.enabled' => true, 'solana_islands.host' => self::SOL, 'solana_islands.program' => self::ISLANDS,
            'solfub.enabled' => true, 'solfub.host' => self::SOL, 'solfub.cluster' => 'devnet', 'solfub.program_id' => self::FUB,
            'solfub.rpc' => 'https://api.devnet.solana.com', 'solfub.rpc_proxy' => true,
            'solana_rpc_proxy.enabled' => true, 'solana_rpc_proxy.sends_per_minute' => 30,
        ]);
        $this->withoutMiddleware(ThrottleRequestsPerRoute::class);
        $this->loadRoutes();
        $this->sent = [];
        Http::fake(['devnet.upstream.example.test/*' => function (HttpRequest $req) {
            if ($this->upstream === '429') {
                return Http::response('rate limited', 429);
            }
            if ($this->upstream === 'down') {
                throw new \Illuminate\Http\Client\ConnectionException('cURL error to '.self::UPSTREAM);
            }
            $j = json_decode($req->body(), true);
            $this->sent[] = $j;

            return Http::response('{"jsonrpc":"2.0","result":{"context":{"slot":1},"value":{}},"id":'.json_encode($j['id']).'}', 200);
        }]);
    }

    private function loadRoutes(): void
    {
        Route::setRoutes(new RouteCollection);
        Route::middleware('web')->group(base_path('routes/web.php'));
        Route::getRoutes()->refreshNameLookups();
    }

    private function rpc(array|string $body, string $host = self::SOL_URL)
    {
        return $this->call('POST', $host.'/sol/rpc', [], [], [], ['CONTENT_TYPE' => 'application/json', 'REMOTE_ADDR' => '203.0.113.7'],
            is_string($body) ? $body : json_encode($body));
    }

    private static function req(string $method, array $params = [], int|string $id = 'a1'): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'method' => $method, 'params' => $params];
    }

    private function assertRefused($res, int $code, string $needle = ''): void
    {
        $res->assertOk();
        $j = $res->json();
        $this->assertSame($code, $j['error']['code'] ?? null, $res->getContent());
        if ($needle !== '') {
            $this->assertStringContainsString($needle, $j['error']['message']);
        }
    }

    /** legacy tx: payer + the program, one instruction; zero signature unless $sign */
    private static function tx(string $program, bool $sign = false, bool $corrupt = false): string
    {
        $kp = sodium_crypto_sign_keypair();
        $sk = sodium_crypto_sign_secretkey($kp);
        $pk = sodium_crypto_sign_publickey($kp);
        $msg = chr(1).chr(0).chr(1).chr(2).$pk.Decoder::b58decode($program).str_repeat("\x07", 32)
            .chr(1).chr(1).chr(0).chr(3)."\x01\x02\x03";
        $sig = $sign ? sodium_crypto_sign_detached($msg, $sk) : str_repeat("\0", 64);
        if ($corrupt) {
            $sig[0] = chr(ord($sig[0]) ^ 1);
        }

        return base64_encode(chr(1).$sig.$msg);
    }

    private static function signedTx(string $program, bool $corrupt = false): string
    {
        return self::tx($program, true, $corrupt);
    }

    // ---------------------------------------------------------------------------------------------------- routes

    public function test_route_only_on_the_solana_host_with_throttle_and_no_session(): void
    {
        $route = Route::getRoutes()->getByName('sol.rpc');
        $this->assertNotNull($route);
        $this->assertSame(self::SOL, $route->getDomain());
        $mw = $route->gatherMiddleware();
        $this->assertContains('throttle:600,1', $mw);
        foreach ([\App\Http\Middleware\StartSession::class, \App\Http\Middleware\VerifyCsrfToken::class] as $m) {
            $this->assertContains($m, $route->excludedMiddleware());
        }
        $this->assertSame(404, $this->rpc(self::req('getGenesisHash'), self::FLOW_URL)->status());
        $res = $this->rpc(self::req('getGenesisHash'));
        $res->assertOk();
        $this->assertNull($res->headers->get('Set-Cookie'), 'stateless: no session cookie');

        config(['solana_rpc_proxy.enabled' => false]);
        $this->loadRoutes();
        $this->assertNull(Route::getRoutes()->getByName('sol.rpc'));
    }

    public function test_route_follows_the_configured_read_limit(): void
    {
        config(['solana_rpc_proxy.reads_per_minute' => 300]);
        $this->loadRoutes();
        $this->assertContains('throttle:300,1', Route::getRoutes()->getByName('sol.rpc')->gatherMiddleware());
    }

    // ---------------------------------------------------------------------------------------------------- reads

    public function test_allowed_read_is_forwarded_with_rebuilt_params_and_raw_answer(): void
    {
        $res = $this->rpc(self::req('getAccountInfo', [self::OWNER, ['encoding' => 'base64', 'commitment' => 'confirmed', 'evil' => 'x']], 'uuid-1'));
        $res->assertOk();
        $this->assertSame('{"jsonrpc":"2.0","result":{"context":{"slot":1},"value":{}},"id":"uuid-1"}', $res->getContent(), 'upstream bytes pass unchanged ({} stays an object)');
        $this->assertStringNotContainsString('SECRETKEY', $res->getContent());
        $this->assertEquals([['jsonrpc' => '2.0', 'id' => 'uuid-1', 'method' => 'getAccountInfo', 'params' => [self::OWNER, ['encoding' => 'base64', 'commitment' => 'confirmed']]]], $this->sent);
        $this->assertStringContainsString('no-store', (string) $res->headers->get('Cache-Control'));
    }

    public function test_every_page_read_method_passes(): void
    {
        $sig = str_repeat('5', 88);
        $calls = [
            ['getGenesisHash', []],
            ['getLatestBlockhash', [['commitment' => 'confirmed']]],
            ['getBalance', [self::OWNER, ['commitment' => 'confirmed']]],
            ['getMultipleAccounts', [[self::OWNER, self::FUB], ['encoding' => 'base64', 'commitment' => 'confirmed']]],
            ['getSignatureStatuses', [[$sig], ['searchTransactionHistory' => true]]],
            ['getSignaturesForAddress', [self::OWNER, ['limit' => 1000, 'before' => $sig]]],
            ['getTransaction', [$sig, ['commitment' => 'confirmed', 'maxSupportedTransactionVersion' => 0]]],
            ['getMinimumBalanceForRentExemption', [165, ['commitment' => 'confirmed']]],
            ['getTokenAccountsByOwner', [self::OWNER, ['programId' => 'TokenzQdBNbLqP5VEhdkAS6EPFLC1PHnBqCXEpPxuEb'], ['encoding' => 'base64']]],
            ['getProgramAccounts', [self::FUB, ['encoding' => 'base64', 'commitment' => 'confirmed', 'filters' => [['memcmp' => ['offset' => 0, 'bytes' => 'BxW3mN1YN4G']]]]]],
            ['getProgramAccounts', [self::MPL_CORE, ['encoding' => 'base64', 'filters' => [['memcmp' => ['offset' => 0, 'bytes' => '2']], ['memcmp' => ['offset' => 1, 'bytes' => self::OWNER]]]]]],
            ['getProgramAccounts', [self::ISLANDS, ['dataSlice' => ['offset' => 0, 'length' => 0], 'filters' => [['dataSize' => 200], ['memcmp' => ['offset' => 8, 'bytes' => self::OWNER]]]]]],
        ];
        foreach ($calls as $i => [$m, $p]) {
            $res = $this->rpc(self::req($m, $p, $i));
            $res->assertOk();
            $this->assertArrayHasKey('result', $res->json(), $m.': '.$res->getContent());
        }
        $this->assertCount(count($calls), $this->sent);
        $this->assertSame([], $this->sent[0]['params']);
    }

    public function test_methods_outside_the_allowlist_are_refused_without_upstream_call(): void
    {
        foreach (['requestAirdrop', 'getProgramAccountsV2', 'getBlock', 'getAsset', 'getLargestAccounts', 'accountSubscribe', 'sendRawTransaction'] as $m) {
            $this->assertRefused($this->rpc(self::req($m, [self::OWNER])), -32601, 'method not allowed');
        }
        $this->assertSame([], $this->sent);
    }

    public function test_get_program_accounts_needs_filters_and_our_programs(): void
    {
        $cases = [
            [self::FUB, ['encoding' => 'base64'], 'filters'],                                                       // no filter
            [self::FUB, ['filters' => [['dataSize' => 100]]], 'memcmp'],                                            // dataSize only
            ['TokenzQdBNbLqP5VEhdkAS6EPFLC1PHnBqCXEpPxuEb', ['filters' => [['memcmp' => ['offset' => 32, 'bytes' => self::OWNER]]]], 'site'],
            ['11111111111111111111111111111111', ['filters' => [['memcmp' => ['offset' => 0, 'bytes' => '2']]]], 'site'],
            [self::MPL_CORE, ['filters' => [['memcmp' => ['offset' => 0, 'bytes' => '2']]]], '32-byte'],             // all Core assets
            [self::FUB, ['filters' => array_fill(0, 5, ['memcmp' => ['offset' => 0, 'bytes' => '2']])], 'filters'],
            [self::FUB, ['filters' => [['memcmp' => ['offset' => -1, 'bytes' => '2']]]], 'offset'],
        ];
        foreach ($cases as [$program, $cfg, $needle]) {
            $this->assertRefused($this->rpc(self::req('getProgramAccounts', [$program, $cfg])), -32602, $needle);
        }
        $this->assertSame([], $this->sent);
    }

    public function test_param_shapes_are_checked(): void
    {
        $this->assertRefused($this->rpc(self::req('getAccountInfo', ['not-a-key'])), -32602, 'address');
        $this->assertRefused($this->rpc(self::req('getAccountInfo', [self::OWNER, ['commitment' => 'recent!']])), -32602, 'commitment');
        $this->assertRefused($this->rpc(self::req('getAccountInfo', [self::OWNER, [], 'extra'])), -32602, 'too many');
        $this->assertRefused($this->rpc(self::req('getMultipleAccounts', [array_fill(0, 101, self::OWNER)])), -32602, '100');
        $this->assertRefused($this->rpc(self::req('getSignaturesForAddress', [self::OWNER, ['limit' => 5000]])), -32602, 'limit');
        $this->assertRefused($this->rpc(self::req('getTokenAccountsByOwner', [self::OWNER, ['programId' => self::FUB]])), -32602, 'token program');
        $this->assertSame([], $this->sent);
    }

    // ---------------------------------------------------------------------------------------------------- transactions

    public function test_simulate_takes_unsigned_txs_of_our_programs_only(): void
    {
        $cfg = ['encoding' => 'base64', 'sigVerify' => false, 'replaceRecentBlockhash' => true, 'commitment' => 'confirmed', 'accounts' => ['addresses' => [self::OWNER]]];
        $this->rpc(self::req('simulateTransaction', [self::tx(self::FUB), $cfg]))->assertOk()->assertJsonStructure(['result']);
        $this->assertSame(['encoding' => 'base64', 'commitment' => 'confirmed', 'sigVerify' => false, 'replaceRecentBlockhash' => true], $this->sent[0]['params'][1], 'unknown keys dropped');
        $this->rpc(self::req('simulateTransaction', [self::tx(self::ISLANDS), $cfg]))->assertOk()->assertJsonStructure(['result']);
        $this->assertRefused($this->rpc(self::req('simulateTransaction', [self::tx('TokenkegQfeZyiNwAJbNbGKPFXCWuBvf9Ss623VQ5DA'), $cfg])), -32602, 'allowed programs');
        $this->assertRefused($this->rpc(self::req('simulateTransaction', [self::tx(RpcProxy::SYSTEM), $cfg])), -32602, 'no allowed instruction');
        $this->assertRefused($this->rpc(self::req('simulateTransaction', [self::tx(self::FUB), ['sigVerify' => false]])), -32602, 'base64');
        $this->assertCount(2, $this->sent);
    }

    public function test_send_needs_valid_signatures_and_our_programs(): void
    {
        $cfg = ['encoding' => 'base64', 'skipPreflight' => false, 'preflightCommitment' => 'confirmed'];
        $this->rpc(self::req('sendTransaction', [self::signedTx(self::FUB), $cfg]))->assertOk()->assertJsonStructure(['result']);
        $this->assertSame('sendTransaction', $this->sent[0]['method']);
        $this->assertSame($cfg + ['maxRetries' => 5], $this->sent[0]['params'][1]);
        $this->assertRefused($this->rpc(self::req('sendTransaction', [self::tx(self::FUB), $cfg])), -32602, 'does not verify');           // unsigned
        $this->assertRefused($this->rpc(self::req('sendTransaction', [self::signedTx(self::FUB, true), $cfg])), -32602, 'does not verify');
        $this->assertRefused($this->rpc(self::req('sendTransaction', [self::signedTx(RpcProxy::SYSTEM), $cfg])), -32602, 'no allowed instruction');
        $this->assertRefused($this->rpc(self::req('sendTransaction', [self::signedTx('Vote111111111111111111111111111111111111111'), $cfg])), -32602, 'allowed programs');
        $this->assertRefused($this->rpc(self::req('sendTransaction', [base64_encode(str_repeat('x', 1300)), $cfg])), -32602, 'transaction');
        $this->assertCount(1, $this->sent);
    }

    public function test_fub_program_is_only_allowed_while_the_fub_is_active(): void
    {
        [$main, $helpers] = RpcProxy::programs();
        $this->assertContains(self::FUB, $main);
        $this->assertContains(self::ISLANDS, $main);
        $this->assertContains(self::MPL_CORE, $main);
        $this->assertContains(RpcProxy::SYSTEM, $helpers);
        $this->assertContains('ATokenGPvbdGVxr1b2hvZbsiqW5xWH25efTNsLJA8knL', $helpers);
        $this->assertNotContains('Ed25519SigVerify111111111111111111111111111', $helpers, 'ed25519 only where the builders allow it');
        config(['solfub.enabled' => false, 'solana_islands.enabled' => false]);
        [$main] = RpcProxy::programs();
        $this->assertNotContains(self::FUB, $main);
        $this->assertNotContains(self::ISLANDS, $main);
    }

    public function test_sends_have_their_own_per_ip_budget(): void
    {
        config(['solana_rpc_proxy.sends_per_minute' => 2]);
        RateLimiter::clear('sol-rpc-send:'.sha1('203.0.113.7'));
        $cfg = ['encoding' => 'base64'];
        $this->rpc(self::req('sendTransaction', [self::signedTx(self::FUB), $cfg]))->assertOk();
        $this->rpc(self::req('sendTransaction', [self::signedTx(self::FUB), $cfg]))->assertOk();
        $res = $this->rpc(self::req('sendTransaction', [self::signedTx(self::FUB), $cfg]));
        $res->assertStatus(429);
        $this->assertSame(-32429, $res->json('error.code'));
        $this->rpc(self::req('getGenesisHash'))->assertOk()->assertJsonStructure(['result']); // reads unaffected
        $this->assertCount(3, $this->sent);
    }

    public function test_slow_wallet_flow_reads_default_skip_preflight_and_rebroadcasts_outside_the_budget(): void
    {
        // expiry reads of resources/js/sol-wallet/send.mjs
        $this->rpc(self::req('getBlockHeight', [['commitment' => 'confirmed']]))->assertOk()->assertJsonStructure(['result']);
        $this->assertSame([['commitment' => 'confirmed']], $this->sent[0]['params']);
        $this->rpc(self::req('isBlockhashValid', [self::OWNER, ['commitment' => 'confirmed', 'x' => 1]]))->assertOk()->assertJsonStructure(['result']);
        $this->assertSame([self::OWNER, ['commitment' => 'confirmed']], $this->sent[1]['params']);
        $this->assertRefused($this->rpc(self::req('isBlockhashValid', ['nope'])), -32602, 'address');

        // a send without skipPreflight gets skipPreflight + maxRetries (the page simulated before the wallet)
        config(['solana_rpc_proxy.sends_per_minute' => 1]);
        RateLimiter::clear('sol-rpc-send:'.sha1('203.0.113.7'));
        $tx = self::signedTx(self::FUB);
        $this->rpc(self::req('sendTransaction', [$tx, ['encoding' => 'base64']]))->assertOk();
        $this->assertSame(['encoding' => 'base64', 'skipPreflight' => true, 'maxRetries' => 5], end($this->sent)['params'][1]);
        // the SAME signed bytes again and again (re-broadcast every ~2 s): not counted as new transactions
        for ($i = 0; $i < 4; $i++) {
            $this->rpc(self::req('sendTransaction', [$tx, ['encoding' => 'base64', 'skipPreflight' => true]]))->assertOk();
        }
        // a NEW transaction is still limited
        $this->rpc(self::req('sendTransaction', [self::signedTx(self::FUB), ['encoding' => 'base64']]))->assertStatus(429);
        // Phantom's guard instructions next to ours pass; alone they are refused
        RateLimiter::clear('sol-rpc-send:'.sha1('203.0.113.7'));
        config(['solana_rpc_proxy.sends_per_minute' => 30]);
        $this->rpc(self::req('simulateTransaction', [self::txWith([self::FUB, SendRelay::LIGHTHOUSE]), ['encoding' => 'base64', 'sigVerify' => false]]))->assertOk()->assertJsonStructure(['result']);
        $this->assertRefused($this->rpc(self::req('simulateTransaction', [self::txWith([SendRelay::LIGHTHOUSE]), ['encoding' => 'base64', 'sigVerify' => false]])), -32602, 'no allowed instruction');
    }

    /** unsigned legacy tx calling each of $programs once */
    private static function txWith(array $programs): string
    {
        $pk = sodium_crypto_sign_publickey(sodium_crypto_sign_keypair());
        $keys = array_values(array_unique($programs));
        $msg = chr(1).chr(0).chr(count($keys)).chr(1 + count($keys)).$pk.implode('', array_map(fn ($p) => Decoder::b58decode($p), $keys)).str_repeat("\x07", 32).chr(count($programs));
        foreach ($programs as $p) {
            $msg .= chr(1 + array_search($p, $keys, true)).chr(1).chr(0).chr(1)."\x01";
        }

        return base64_encode(chr(1).str_repeat("\0", 64).$msg);
    }

    // ---------------------------------------------------------------------------------------------------- envelope / limits

    public function test_body_batch_and_envelope_limits(): void
    {
        $this->rpc(str_repeat(' ', 40000))->assertStatus(413);
        $this->rpc('not json')->assertStatus(400)->assertJsonPath('error.code', -32700);
        $this->rpc(array_fill(0, 11, self::req('getGenesisHash')))->assertStatus(400)->assertJsonPath('error.code', -32600);
        $this->assertRefused($this->rpc(['jsonrpc' => '1.0', 'id' => 1, 'method' => 'getGenesisHash']), -32600);
        $this->assertRefused($this->rpc(['jsonrpc' => '2.0', 'method' => 'getGenesisHash']), -32600); // notification (no id)
        $this->assertSame([], $this->sent);

        $res = $this->rpc([self::req('getGenesisHash', [], 1), self::req('requestAirdrop', [self::OWNER, 1], 2)]);
        $res->assertOk();
        $j = $res->json();
        $this->assertCount(2, $j);
        $this->assertSame(1, $j[0]['id']);
        $this->assertArrayHasKey('result', $j[0]);
        $this->assertSame(-32601, $j[1]['error']['code']);
        $this->assertCount(1, $this->sent);
    }

    public function test_upstream_failures_never_show_the_keyed_url(): void
    {
        $this->upstream = '429';
        $res = $this->rpc(self::req('getGenesisHash'));
        $res->assertStatus(429);
        $this->assertStringNotContainsString('SECRETKEY', $res->getContent());

        $this->upstream = 'down';
        $res = $this->rpc(self::req('getGenesisHash'));
        $res->assertStatus(503)->assertJsonPath('error.code', -32005);
        $this->assertStringNotContainsString('SECRETKEY', $res->getContent());
        $this->assertStringNotContainsString('upstream', $res->getContent());
    }

    // ---------------------------------------------------------------------------------------------------- FUB page

    public function test_fub_page_gets_the_proxy_path_not_a_public_rpc(): void
    {
        $this->assertSame('/sol/rpc', SolFub::bootstrap()['rpc'], 'SOLANA_FUB_RPC=https://api.devnet.solana.com is ignored on devnet');
        config(['solfub.rpc_proxy' => false]);
        $this->assertSame('https://api.devnet.solana.com', SolFub::bootstrap()['rpc']);
        config(['solfub.rpc_proxy' => true, 'solfub.cluster' => 'localnet', 'solfub.rpc' => 'http://127.0.0.1:8899']);
        $this->assertSame('http://127.0.0.1:8899', SolFub::bootstrap()['rpc']);
    }

    public function test_server_side_fub_reads_never_use_the_browser_path(): void
    {
        config(['solfub.rpc' => '/sol/rpc', 'solfub.server_rpc' => '']);
        $chain = new class extends \App\Services\SolFub\SolChain
        {
            public function u(): string
            {
                return $this->url();
            }
        };
        $this->assertSame(self::UPSTREAM, $chain->u());
        config(['solfub.server_rpc' => 'https://server.example.test']);
        $this->assertSame('https://server.example.test', $chain->u());
    }
}
