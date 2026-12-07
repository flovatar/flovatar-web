<?php

namespace Tests\Feature;

use App\Chain\Solana\SolanaRpc;
use App\Chain\Solana\WalletFaucet;
use App\Chain\Solana\WalletKit;
use App\Chain\Solana\WalletSendGuard;
use App\Http\Middleware\ThrottleRequestsPerRoute;
use App\Models\User;
use App\Services\SolanaIslands\Decoder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * Account menu, "Add SOL" and /wallet of the Solana host (App\Chain\Solana\WalletKit / WalletSendGuard / WalletFaucet,
 * WalletController, partials/v2/sol-wallet, docs/SOLANA-SITE.md §Wallet page): the Flow v2 account-menu markup on the
 * Solana host, funding mode per cluster, the signed-in /wallet page, the narrow wallet send relay (SOL / ĐUST transfers
 * only) and the devnet test-SOL faucet. The Flow host stays byte-identical.
 */
class SolanaAccountMenuTest extends TestCase
{
    private const SOL = 'solana.example.test';

    private const SOL_URL = 'http://'.self::SOL;

    private const MINT = 'AzTdtcbooaRB7XEQ2HvBQozMo8WRQz6og9H8Ugrtrn9Q';

    private const MARKET_MINT = 'GoviB1iy2QY5kq9wxw7raKGoAdFc9FHHFsnZaWUpY5C5';

    private const SYSTEM = '11111111111111111111111111111111';

    private const T22 = 'TokenzQdBNbLqP5VEhdkAS6EPFLC1PHnBqCXEpPxuEb';

    private const ATA = 'ATokenGPvbdGVxr1b2hvZbsiqW5xWH25efTNsLJA8knL';

    private const CB = 'ComputeBudget111111111111111111111111111111';

    private const LIGHTHOUSE = 'L2TExMFKdjpN9kozasaurPirfHy9P8sbXoAN1qA3S95';

    private const TO = 'GR9uhyR8ohS7Xz7B3AZhrdUCtqxCGAAZiQsRULX6bkdh';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'session.driver' => 'array',
            'cache.default' => 'array',
            'headless.enabled' => false,
            'render.legacy_fallback' => false,
            'services.flow.network' => 'testnet',
            'app.banner' => '',
            'flovatar.dustSwap.enabled' => false,
            'terrakit.check_enabled' => false,
            'stealth.features' => ['passkey' => null, 'dust_market' => null, 'quests' => null, 'swap' => null, 'terrakit' => null,
                'islands' => null, 'fub' => null, 'rewind' => null, 'site_v2' => null],
            'portal.enabled' => false,
            'portal.host' => '',
            'portal.privy.app_id' => '', 'portal.privy.client_id' => '', 'portal.privy.funding' => false,
            'solana_site.url' => '',
            'solana_site.flow_url' => '',
            'solana_site.force_v2' => true,
            'solana_site.noindex' => true,
            'solana_site.home_v2' => false,
            'solana_site.flow_pill' => false,
            'solana_chain.enabled' => false,
            'solana_islands.enabled' => false,
            'solana_market.enabled' => false,
            'solana_builders.enabled' => false,
            'solana_wallet.cluster' => 'devnet',
            'solana_wallet.rpc' => 'https://api.devnet.solana.com',
            'solana_wallet.email' => true,
            'solana_wallet.page' => true,
            'solana_wallet.funding' => 'auto',
            'solana_wallet.faucet.key_file' => '',
            'solana_wallet.extra_dust_mints' => null,
            'solana_dust.mint' => self::MINT,
            'solana_market.dust.mint' => self::MARKET_MINT,
        ]);
        DB::purge();
        Cache::flush();
        $this->withoutMiddleware(ThrottleRequestsPerRoute::class);
        Schema::create('flovatars', function (Blueprint $t) {
            $t->increments('id');
            $t->string('name')->nullable();
            $t->longText('svg')->nullable();
            $t->unsignedBigInteger('flow_id')->nullable();
            $t->string('flow_address')->nullable();
            $t->json('flow_metadata')->nullable();
            $t->timestamps();
        });
        require_once base_path('database/migrations/2014_10_12_000000_create_users_table.php');
        (new \CreateUsersTable)->up();
        (require base_path('database/migrations/2026_11_25_200001_add_auth_type_to_users.php'))->up();
        (require base_path('database/migrations/2026_12_07_400001_add_chain_to_users.php'))->up();
        $this->loadRoutes([self::SOL]);
    }

    /** routes/web.php reads the host / wallet config when loaded: load it again with this test's config */
    private function loadRoutes(array $hosts, array $config = []): void
    {
        config(['solana_site.hosts' => $hosts] + $config);
        Route::setRoutes(new RouteCollection);
        Route::middleware('web')->group(base_path('routes/web.php'));
        Route::getRoutes()->refreshNameLookups();
    }

    private function nav(string $html): string
    {
        preg_match('#<nav id="main-nav".*?</nav>#s', $html, $m);

        return $m[0] ?? '';
    }

    private function boot(string $html): array
    {
        preg_match('#<script>window\.SOL_WALLET = (\{.*?\});</script>#', $html, $m);

        return json_decode($m[1] ?? '{}', true) ?: [];
    }

    private function signIn(string $address): void
    {
        $u = User::forceCreate(['name' => 'sol', 'email' => $address.'@sol.flovatar', 'password' => 'x', 'chain' => 'solana', 'sol_address' => $address]);
        Auth::login($u);
    }

    private function fakeRpc(callable $handler): void
    {
        $fake = new class($handler) extends SolanaRpc
        {
            public array $calls = [];

            public function __construct(private $handler) {}

            public function call(string $method, array $params = [], int $timeout = 20)
            {
                $this->calls[] = [$method, $params];

                return ($this->handler)($method, $params);
            }
        };
        $this->app->instance(SolanaRpc::class, $fake);
    }

    // ------------------------------------------------------------------ navigation

    public function test_solana_nav_is_the_flow_style_account_menu(): void
    {
        $html = $this->get(self::SOL_URL.'/privacy')->assertOk()->getContent();
        $nav = $this->nav($html);
        // the Flow v2 account menu's skeleton: avatar button + menu-drop + user-info + sub-nav (same classes)
        $this->assertStringContainsString('<div class="user-menu v2-solw__acct"', $nav);
        $this->assertStringContainsString('class="menu-opener v2-solw__avatar"', $nav);
        $this->assertStringContainsString('<i class="icon-user" aria-hidden="true"></i>', $nav);
        $this->assertStringContainsString('<div class="menu-drop v2-solw__drop" data-sol-wallet="menu">', $nav);
        $this->assertStringContainsString('<dl class="user-info">', $nav);
        foreach (['<dt>Wallet</dt>', '<dt>Signed in with</dt>', '>Status</dt>', '<dt>Balance</dt>', 'Verify wallet (free signature)',
            '>My collection</a>', 'href="/wallet" data-sol-wallet="wallet-page">Wallet</a>', 'data-sol-wallet="add-sol">Add SOL</a>',
            '>View on Solana explorer</a>', 'class="link-logout" data-sol-wallet="disconnect">Logout <i class="icon-arrow-circle" aria-hidden="true"></i></a>',
            'Connect Solana wallet', 'x-on:click.outside="menu = false"', 'x-on:keydown.escape.window="escape()"'] as $needle) {
            $this->assertStringContainsString($needle, $nav, $needle);
        }
        // My transactions needs the Solana data pages (SOLANA_SITE_DATA): absent here
        $this->assertStringNotContainsString('My transactions', $nav);
        // the Add SOL dialog: devnet = free test SOL, clearly labelled, address + copy + faucet.solana.com
        $this->assertStringContainsString('data-sol-wallet="fund"', $nav);
        $this->assertStringContainsString('<b>Test network: free test SOL.</b> On mainnet this opens card / Apple Pay purchase.', $nav);
        $this->assertStringContainsString('href="https://faucet.solana.com"', $nav);
        $this->assertStringContainsString('/sol/api/qr/', $nav);
        // no FCL, no Flow account menu (x-show="loggedIn()")
        $this->assertStringNotContainsString('fcl.authenticate', $nav);
        $this->assertStringNotContainsString('loggedIn()', $nav);

        $b = $this->boot($html);
        $this->assertSame('faucet', $b['kit']['funding']['mode']);
        $this->assertSame('/sol/api/faucet', $b['kit']['funding']['faucet']);
        $this->assertSame('/wallet', $b['kit']['page']);
        $this->assertSame(['send' => '/sol/api/wallet/send', 'simulate' => '/sol/api/wallet/simulate'], $b['kit']['send']);
        $this->assertSame([[self::MINT, 'ĐUST', true], [self::MARKET_MINT, 'ĐUST (market/FUB test mint)', false]],
            array_map(fn ($t) => [$t['mint'], $t['label'], $t['primary']], $b['kit']['tokens']));
        $this->assertNull($b['kit']['transactions']);
    }

    public function test_avatar_sits_after_the_chain_pill_like_on_testnet(): void
    {
        $nav = $this->nav($this->get(self::SOL_URL.'/privacy')->assertOk()->getContent());
        $this->assertNotFalse(strpos($nav, 'class="v2-chain'));
        $this->assertLessThan(strpos($nav, '<div class="v2-solw"'), strpos($nav, 'class="v2-chain'));
        $this->assertGreaterThan(strpos($nav, '</ul>'), strpos($nav, 'class="v2-chain'), 'outside the burger list, like today');
    }

    public function test_my_transactions_link_with_the_solana_data_pages(): void
    {
        $this->loadRoutes([self::SOL], ['solana_chain.enabled' => true]);
        $nav = $this->nav($this->get(self::SOL_URL.'/privacy')->assertOk()->getContent());
        $this->assertStringContainsString('x-bind:href="\'/transactions/\' + snap.address" data-sol-wallet="transactions">My transactions</a>', $nav);
    }

    public function test_flow_host_is_byte_identical(): void
    {
        foreach ([null, 'on'] as $v2) {
            foreach (['/privacy', '/get-started', '/dust'] as $path) {
                config(['stealth.features.site_v2' => $v2]);
                $this->loadRoutes([]);
                $before = $this->get('http://localhost'.$path)->assertOk()->getContent();
                $this->loadRoutes([self::SOL], ['solana_wallet.page' => true]);
                $after = $this->get('http://localhost'.$path)->assertOk()->getContent();
                $this->assertSame($before, $after, "Flow $path (v2 ".($v2 ?? 'unset').')');
                $this->assertStringNotContainsString('v2-solw', $after);
            }
        }
        $this->get('http://localhost/wallet')->assertNotFound();
        $this->postJson('http://localhost/sol/api/faucet', [])->assertStatus(404);
    }

    // ------------------------------------------------------------------ funding mode

    public function test_funding_mode_per_cluster_and_setting(): void
    {
        $this->assertSame('faucet', WalletKit::fundingMode('auto', false, false));
        $this->assertSame('faucet', WalletKit::fundingMode('auto', false, true), 'Privy card funding never on a test cluster');
        $this->assertSame('faucet', WalletKit::fundingMode('privy', false, true));
        $this->assertSame('faucet', WalletKit::fundingMode('faucet', false, false));
        $this->assertSame('privy', WalletKit::fundingMode('auto', true, true));
        $this->assertSame('privy', WalletKit::fundingMode('privy', true, true));
        $this->assertSame('manual', WalletKit::fundingMode('auto', true, false));
        $this->assertSame('manual', WalletKit::fundingMode('faucet', true, true), 'no faucet on mainnet');
        $this->assertSame('off', WalletKit::fundingMode('off', true, true));
        $this->assertSame('off', WalletKit::fundingMode('off', false, false));
        $this->assertSame('faucet', WalletKit::fundingMode('nonsense', false, false));
    }

    public function test_mainnet_without_privy_funding_shows_the_address_and_no_faucet(): void
    {
        $this->loadRoutes([self::SOL], ['solana_wallet.cluster' => 'mainnet-beta']);
        $this->assertFalse(Route::has('sol.wallet.faucet'));
        $html = $this->get(self::SOL_URL.'/privacy')->assertOk()->getContent();
        $b = $this->boot($html);
        $this->assertSame('manual', $b['kit']['funding']['mode']);
        $this->assertNull($b['kit']['funding']['faucet']);
        $this->assertSame([self::MINT], array_column($b['kit']['tokens'], 'mint'), 'test mints only on test clusters');
        $this->assertStringNotContainsString('Test network: free test SOL', $html);
        $this->assertStringContainsString('data-sol-wallet="add-sol">Add SOL</a>', $html);
        $this->postJson(self::SOL_URL.'/sol/api/faucet', [])->assertStatus(404);
    }

    public function test_mainnet_with_privy_funding_uses_privy_and_off_hides_add_sol(): void
    {
        $dir = public_path('js/portal-privy-test-'.uniqid());
        mkdir($dir, 0755, true);
        try {
            file_put_contents($dir.'/manifest.json', json_encode(['entry' => 'index-abc.js', 'id' => 'abc']));
            $this->loadRoutes([self::SOL], ['solana_wallet.cluster' => 'mainnet-beta', 'portal.privy.app_id' => 'cltestappid0001',
                'portal.privy.dir' => trim(str_replace(public_path(), '', $dir), '/'), 'portal.privy.funding' => true]);
            $this->assertSame('privy', $this->boot($this->get(self::SOL_URL.'/privacy')->getContent())['kit']['funding']['mode']);
            $this->assertStringContainsString('Add SOL with card or Apple Pay', $this->get(self::SOL_URL.'/privacy')->getContent());
            config(['portal.privy.funding' => false]);
            $this->assertSame('manual', WalletKit::fundingMode());
        } finally {
            @unlink($dir.'/manifest.json');
            @rmdir($dir);
        }
        $this->loadRoutes([self::SOL], ['solana_wallet.funding' => 'off']);
        $html = $this->get(self::SOL_URL.'/privacy')->getContent();
        $this->assertStringNotContainsString('data-sol-wallet="add-sol"', $html);
        $this->assertStringNotContainsString('data-sol-wallet="fund"', $html);
    }

    // ------------------------------------------------------------------ /wallet

    public function test_wallet_page_signed_in_only(): void
    {
        $r = $this->get(self::SOL_URL.'/wallet')->assertOk();
        $this->assertStringContainsString('no-store', (string) $r->headers->get('Cache-Control'));
        $html = $r->getContent();
        $this->assertStringContainsString('x-data="solWalletPage"', $html);
        $this->assertStringContainsString('Connect wallet or sign in with email', $html);
        $this->assertStringNotContainsString('data-session=', $html);
        $this->assertStringContainsString('/js/sol-wallet-page.js', $html);
        $this->assertLessThan(strpos($html, '/js/app.js'), strpos($html, '/js/sol-wallet-page.js'));
        $this->assertStringContainsString('<li class="active "><a href="/wallet" data-sol-wallet="wallet-page">Wallet</a></li>', $html);

        $addr = 'F2XD8qRCD7eEwqU5du6184hPdCCycuE4BD9dSrbwt3Ht';
        $this->signIn($addr);
        $html = $this->get(self::SOL_URL.'/wallet')->assertOk()->getContent();
        $this->assertStringContainsString('data-session="'.$addr.'"', $html);
        foreach (['data-swp="add-sol"', 'data-swp="send-sol"', 'Send ĐUST', 'data-swp="tokens"', 'data-swp="items"', 'Confirm and sign', 'Export private key'] as $n) {
            $this->assertStringContainsString($n, $html, $n);
        }
        $this->loadRoutes([self::SOL], ['solana_wallet.page' => false]);
        $this->get(self::SOL_URL.'/wallet')->assertNotFound();
    }

    public function test_qr_code_of_an_address(): void
    {
        $r = $this->get(self::SOL_URL.'/sol/api/qr/'.self::TO.'.svg')->assertOk();
        $this->assertStringContainsString('image/svg+xml', (string) $r->headers->get('Content-Type'));
        $this->assertStringContainsString('<svg', $r->getContent());
        $this->get(self::SOL_URL.'/sol/api/qr/not-an-address.svg')->assertNotFound();
    }

    // ------------------------------------------------------------------ wallet send relay

    /**
     * Signed (or unsigned) legacy tx: signer first, then writable keys, then read-only keys; $ixs = [[program, [keys], data]].
     */
    private static function tx(array $ixs, ?string $seed = null, int $signers = 1, bool $sign = true, bool $v0 = false, bool $lookup = false): array
    {
        $kp = sodium_crypto_sign_seed_keypair($seed ?? random_bytes(32));
        $pk = sodium_crypto_sign_publickey($kp);
        $signer = Decoder::b58encode($pk);
        $extraSigners = [];
        for ($i = 1; $i < $signers; $i++) {
            $extraSigners[] = sodium_crypto_sign_seed_keypair(random_bytes(32));
        }
        $programs = array_values(array_unique(array_map(fn ($ix) => $ix[0], $ixs)));
        $writable = [];
        foreach ($ixs as $ix) {
            foreach ($ix[1] as $k) {
                if ($k !== '@' && ! in_array($k, $programs, true) && ! in_array($k, $writable, true)) {
                    $writable[] = $k;
                }
            }
        }
        $keys = array_merge([$signer], array_map(fn ($s) => Decoder::b58encode(sodium_crypto_sign_publickey($s)), $extraSigners), $writable, $programs);
        $msg = ($v0 ? "\x80" : '').chr($signers).chr(0).chr(count($programs)).chr(count($keys)).implode('', array_map(fn ($k) => Decoder::b58decode($k), $keys))
            .str_repeat("\x07", 32).chr(count($ixs));
        foreach ($ixs as $ix) {
            $idx = array_map(fn ($k) => array_search($k === '@' ? $signer : $k, $keys, true), $ix[1]);
            $msg .= chr(array_search($ix[0], $keys, true)).chr(count($idx)).implode('', array_map('chr', $idx)).chr(strlen($ix[2])).$ix[2];
        }
        if ($v0) {
            $msg .= $lookup ? "\x01".str_repeat("\x09", 32)."\x00\x00" : "\x00";
        }
        $sigs = $sign ? sodium_crypto_sign_detached($msg, sodium_crypto_sign_secretkey($kp)) : str_repeat("\0", 64);
        foreach ($extraSigners as $s) {
            $sigs .= sodium_crypto_sign_detached($msg, sodium_crypto_sign_secretkey($s));
        }

        return ['wire' => chr($signers).$sigs.$msg, 'signer' => $signer];
    }

    private static function solIx(string $from = '@', string $to = self::TO, int $lamports = 1_000_000): array
    {
        return [self::SYSTEM, [$from, $to], pack('V', 2).pack('P', $lamports)];
    }

    private static function tokenIxs(string $mint = self::MINT, bool $create = true, string $authority = '@', int $tag = 12): array
    {
        $src = Decoder::b58encode(str_repeat("\x21", 32));
        $dst = Decoder::b58encode(str_repeat("\x22", 32));
        $out = [];
        if ($create) {
            $out[] = [self::ATA, ['@', $dst, self::TO, $mint, self::SYSTEM, self::T22], "\x01"];
        }
        $out[] = [self::T22, [$src, $mint, $dst, $authority], chr($tag).pack('P', 100_000_000).chr(8)];

        return $out;
    }

    public function test_wallet_send_guard_accepts_only_the_wallet_transfers(): void
    {
        // SOL transfer from the signer (+ ComputeBudget + Phantom's Lighthouse)
        $t = self::tx([[self::CB, [], "\x02".pack('V', 200000)], [self::CB, [], "\x03".pack('P', 1000)], self::solIx(), [self::LIGHTHOUSE, [], "\x05"]]);
        $out = WalletSendGuard::check($t['wire']);
        $this->assertSame($t['signer'], $out['payer']);
        $this->assertSame([['kind' => 'sol', 'to' => self::TO, 'amount' => '1000000']], $out['transfers']);
        // v0 without lookup table
        WalletSendGuard::check(self::tx([self::solIx()], null, 1, true, true)['wire']);
        // ĐUST: ATA create idempotent + TransferChecked of the site mint, and of the market test mint
        $out = WalletSendGuard::check(self::tx(self::tokenIxs())['wire']);
        $this->assertSame('token', $out['transfers'][0]['kind']);
        $this->assertSame('100000000', $out['transfers'][0]['amount']);
        WalletSendGuard::check(self::tx(self::tokenIxs(self::MARKET_MINT))['wire']);
        WalletSendGuard::check(self::tx(self::tokenIxs(self::MINT, false))['wire']);
        // unsigned = simulation only
        WalletSendGuard::check(self::tx([self::solIx()], null, 1, false)['wire'], false);
    }

    public function test_wallet_send_guard_refusals(): void
    {
        $other = Decoder::b58encode(str_repeat("\x23", 32));
        $cases = [
            'no transfer' => [[self::CB, [], "\x02".pack('V', 1)]],
            'another program' => [[self::MINT, ['@'], "\x00"]],
            'System CreateAccount' => [[self::SYSTEM, ['@', self::TO], pack('V', 0).pack('P', 1).pack('P', 0).str_repeat("\0", 32)]],
            'SOL from another account' => [self::solIx($other)],
            'token of another mint' => self::tokenIxs('So11111111111111111111111111111111111111112'),
            'token Transfer (not Checked)' => self::tokenIxs(self::MINT, false, '@', 3),
            'token authority not the signer' => self::tokenIxs(self::MINT, false, $other),
            'ATA create without a transfer' => [self::tokenIxs()[0], self::solIx()],
            'ComputeBudget heap frame' => [[self::CB, [], "\x01".pack('V', 1)], self::solIx()],
        ];
        foreach ($cases as $name => $ixs) {
            try {
                WalletSendGuard::check(self::tx($ixs)['wire']);
                $this->fail("$name: accepted");
            } catch (InvalidArgumentException $e) {
                $this->assertNotSame('', $e->getMessage(), $name);
            }
        }
        $this->expectRefused(self::tx([self::solIx()], null, 2)['wire'], 'two signers');
        $this->expectRefused(self::tx([self::solIx()], null, 1, false)['wire'], 'unsigned send');
        $this->expectRefused(self::tx([self::solIx()], null, 1, true, true, true)['wire'], 'lookup table');
        $bad = self::tx([self::solIx()])['wire'];
        $bad[5] = chr(ord($bad[5]) ^ 1);
        $this->expectRefused($bad, 'bad signature');
        $this->expectRefused(str_repeat("\1", 40), 'garbage');
    }

    private function expectRefused(string $wire, string $name): void
    {
        try {
            WalletSendGuard::check($wire);
            $this->fail("$name: accepted");
        } catch (InvalidArgumentException $e) {
            $this->assertTrue(true);
        }
    }

    public function test_wallet_send_and_simulate_routes(): void
    {
        $this->fakeRpc(fn ($m, $p) => match ($m) {
            'sendTransaction' => 'SIGSEND',
            'simulateTransaction' => ['context' => ['slot' => 1], 'value' => ['err' => null, 'logs' => ['ok'], 'unitsConsumed' => 150]],
        });
        $good = self::tx([self::solIx()]);
        $this->postJson(self::SOL_URL.'/sol/api/wallet/send', ['tx' => base64_encode($good['wire'])])->assertOk()->assertJson(['signature' => 'SIGSEND']);
        $rpc = app(SolanaRpc::class);
        $this->assertSame('sendTransaction', $rpc->calls[0][0]);
        $this->assertTrue($rpc->calls[0][1][1]['skipPreflight']);

        $this->postJson(self::SOL_URL.'/sol/api/wallet/send', ['tx' => base64_encode(self::tx([[self::MINT, ['@'], "\0"]])['wire'])])
            ->assertStatus(422)->assertJson(['error' => 'refused: instruction outside the wallet transfers']);
        $this->postJson(self::SOL_URL.'/sol/api/wallet/send', ['tx' => '%%%'])->assertStatus(422);
        // the general relay keeps refusing a plain SOL transfer (the wallet relay is the only way)
        $this->assertFalse(Route::has('sol.api.send'));

        $unsigned = self::tx([self::solIx()], null, 1, false);
        $this->postJson(self::SOL_URL.'/sol/api/wallet/simulate', ['tx' => base64_encode($unsigned['wire'])])->assertOk()->assertJsonPath('result.value.unitsConsumed', 150);
        $last = end($rpc->calls);
        $this->assertSame('simulateTransaction', $last[0]);
        $this->assertFalse($last[1][1]['sigVerify']);
        $this->postJson(self::SOL_URL.'/sol/api/wallet/simulate', ['tx' => base64_encode(self::tx(self::tokenIxs('So11111111111111111111111111111111111111112'), null, 1, false)['wire'])])
            ->assertStatus(422);
    }

    // ------------------------------------------------------------------ faucet

    public function test_faucet_signed_in_wallet_only_with_limits(): void
    {
        $addr = 'F2XD8qRCD7eEwqU5du6184hPdCCycuE4BD9dSrbwt3Ht';
        $balance = 0;
        $this->fakeRpc(function ($m, $p) use (&$balance) {
            return match ($m) {
                'getGenesisHash' => WalletFaucet::DEVNET_GENESIS,
                'getBalance' => ['value' => $balance],
                'requestAirdrop' => 'SIGAIR'.$p[1],
            };
        });
        $this->postJson(self::SOL_URL.'/sol/api/faucet', ['address' => $addr])->assertStatus(401)->assertJson(['error' => 'not_signed_in']);
        $this->signIn($addr);
        $this->postJson(self::SOL_URL.'/sol/api/faucet', ['address' => self::TO])->assertStatus(403);

        $r = $this->postJson(self::SOL_URL.'/sol/api/faucet', ['address' => $addr])->assertOk();
        $r->assertJson(['ok' => true, 'via' => 'airdrop', 'lamports' => 50_000_000, 'used' => 1, 'limit' => 3]);
        // asks for more than the cap: capped at 0.1 SOL
        $this->postJson(self::SOL_URL.'/sol/api/faucet', ['address' => $addr, 'lamports' => 900_000_000])->assertOk()->assertJson(['lamports' => 100_000_000, 'short' => 800_000_000]);
        // enough already (≥ 1 SOL): nothing sent, no drop counted
        $balance = 1_000_000_000;
        $this->postJson(self::SOL_URL.'/sol/api/faucet', ['address' => $addr])->assertOk()->assertJson(['lamports' => 0, 'via' => 'none']);
        $balance = 60_000_000;
        $this->postJson(self::SOL_URL.'/sol/api/faucet', ['address' => $addr, 'lamports' => 20_000_000])->assertOk()->assertJson(['lamports' => 20_000_000, 'used' => 3]);
        $this->postJson(self::SOL_URL.'/sol/api/faucet', ['address' => $addr])->assertStatus(429)->assertJson(['error' => 'already_served']);

        // not devnet (genesis): refused
        Cache::flush();
        $this->fakeRpc(fn ($m) => $m === 'getGenesisHash' ? 'Mainnet111111111111111111111111111111111111' : null);
        $this->postJson(self::SOL_URL.'/sol/api/faucet', ['address' => $addr])->assertStatus(403)->assertJson(['error' => 'faucet_disabled']);
    }

    public function test_faucet_daily_budget_and_empty_tap(): void
    {
        config(['solana_wallet.faucet.daily_lamports' => 120_000_000, 'solana_wallet.faucet.per_ip' => 50]);
        $airdrop = true;
        $this->fakeRpc(function ($m, $p) use (&$airdrop) {
            return match ($m) {
                'getGenesisHash' => WalletFaucet::DEVNET_GENESIS,
                'getBalance' => ['value' => 0],
                'requestAirdrop' => $airdrop ? 'SIG' : throw new \RuntimeException('airdrop limit'),
            };
        });
        $f = new WalletFaucet;
        $this->assertSame(200, $f->drop(self::TO, 100_000_000, '1.2.3.4')[0]);
        [$st, $body] = $f->drop(self::MINT, 50_000_000, '1.2.3.4');
        $this->assertSame([429, 'daily_limit'], [$st, $body['error']]);
        $airdrop = false;
        [$st, $body] = $f->drop(self::MARKET_MINT, 10_000_000, '1.2.3.5');
        $this->assertSame([503, 'faucet_empty'], [$st, $body['error']]);
        // the failed drop was released: the budget still allows 0.02 SOL
        $airdrop = true;
        $this->assertSame(200, $f->drop(self::MARKET_MINT, 10_000_000, '1.2.3.5')[0]);
    }

    public function test_faucet_key_transfer_is_a_signed_system_transfer(): void
    {
        $seed = random_bytes(32);
        $file = tempnam(sys_get_temp_dir(), 'kp');
        $pair = sodium_crypto_sign_seed_keypair($seed);
        file_put_contents($file, json_encode(array_map('ord', str_split($seed.sodium_crypto_sign_publickey($pair)))));
        try {
            $key = WalletFaucet::keypair($file);
            $this->assertSame(sodium_crypto_sign_publickey($pair), $key['public']);
            $wire = WalletFaucet::transferTx($key, self::TO, 1234, Decoder::b58encode(str_repeat("\x05", 32)));
            // the wallet guard reads it as one SOL transfer from the faucet key, signature valid
            $out = WalletSendGuard::check($wire);
            $this->assertSame(Decoder::b58encode($key['public']), $out['payer']);
            $this->assertSame([['kind' => 'sol', 'to' => self::TO, 'amount' => '1234']], $out['transfers']);
            file_put_contents($file, json_encode(array_fill(0, 64, 1)));
            $this->assertNull(WalletFaucet::keypair($file), 'public half does not match the seed');
        } finally {
            @unlink($file);
        }
    }
}
