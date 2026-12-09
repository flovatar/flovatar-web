<?php

namespace Tests\Feature;

use App\Http\Middleware\ThrottleRequestsPerRoute;
use App\Models\User;
use App\Support\SolanaLogin;
use App\Support\SolFub;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Wallet + sign-in of the Solana host, phase F3 (App\Support\SolanaLogin, Api\V2\SolanaAuthController,
 * partials/v2/sol-wallet, resources/js/sol-wallet, docs/SOLANA-SITE.md §Wallet): SIWS with spec fields only, nonce
 * single-use and bound to address + host, users additive migration (chain, case-sensitive sol_address), Solana wallet in
 * the v2 navigation and the footer per chain. The Flow host keeps the FCL login and its pages unchanged.
 */
class SolanaWalletTest extends TestCase
{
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
            'solana_site.hosts' => [self::SOL],
            'solana_site.url' => '',
            'solana_site.flow_url' => '',
            'solana_site.force_v2' => true,
            'solana_site.noindex' => true,
            'solana_site.home_v2' => false,
            'solana_site.flow_pill' => false,
            'solana_wallet.cluster' => 'devnet',
            'solana_wallet.rpc' => 'https://api.devnet.solana.com',
            'solana_wallet.login_ttl_seconds' => 600,
            'solana_wallet.email' => true,
        ]);
        DB::purge();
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
        $this->migrateUsers();
    }

    /** users as in production: the original migrations, then this phase's additive one */
    private function migrateUsers(bool $withSolana = true): void
    {
        require_once base_path('database/migrations/2014_10_12_000000_create_users_table.php');
        (new \CreateUsersTable)->up();
        (require base_path('database/migrations/2026_11_25_200001_add_auth_type_to_users.php'))->up();
        if ($withSolana) {
            (require base_path('database/migrations/2026_12_07_400001_add_chain_to_users.php'))->up();
        }
    }

    /** @return array{0: string, 1: string} [address, secret key] */
    private function keypair(): array
    {
        $kp = sodium_crypto_sign_keypair();

        return [SolFub::b58encode(sodium_crypto_sign_publickey($kp)), sodium_crypto_sign_secretkey($kp)];
    }

    private function sign(string $message, string $secret, bool $base64 = false): string
    {
        $sig = sodium_crypto_sign_detached($message, $secret);

        return $base64 ? base64_encode($sig) : SolFub::b58encode($sig);
    }

    /** nonce -> sign -> login on the Solana host; returns the login response */
    private function signIn(string $address, string $secret, bool $base64 = false)
    {
        $c = $this->getJson(self::SOL_URL.'/api/v2/auth/nonce?address='.$address)->assertOk()->json();

        return $this->postJson(self::SOL_URL.'/api/v2/auth/login', ['address' => $address, 'signature' => $this->sign($c['message'], $secret, $base64)]);
    }

    // ------------------------------------------------------------------ SIWS

    public function test_nonce_returns_a_siws_message_with_spec_fields_only(): void
    {
        [$address] = $this->keypair();
        $this->getJson(self::SOL_URL.'/api/v2/auth/nonce')->assertOk()
            ->assertExactJson(['chain' => 'solana', 'authenticated' => false, 'address' => null]);

        $r = $this->getJson(self::SOL_URL.'/api/v2/auth/nonce?address='.$address)->assertOk();
        $this->assertStringContainsString('no-store', (string) $r->headers->get('Cache-Control'));
        $this->assertStringContainsString('private', (string) $r->headers->get('Cache-Control'));
        $c = $r->json();
        $this->assertSame('solana', $c['chain']);
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9]{24}$/', $c['nonce']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $c['issuedAt']);
        $this->assertSame(
            self::SOL." wants you to sign in with your Solana account:\n".$address."\n\n"
            ."Sign in to Flovatar. This is free and sends no transaction.\n\n"
            .'URI: '.self::SOL_URL."\nVersion: 1\nChain ID: devnet\nNonce: ".$c['nonce']."\nIssued At: ".$c['issuedAt'],
            $c['message']
        );
        // every field line is a SIWS spec field (Phantom refuses others, e.g. "Cluster:")
        preg_match_all('/^([A-Za-z ]+): /m', $c['message'], $m);
        $this->assertSame(['URI', 'Version', 'Chain ID', 'Nonce', 'Issued At'], $m[1]);

        config(['solana_wallet.cluster' => 'mainnet-beta']);
        $this->assertStringContainsString("\nChain ID: mainnet\n", $this->getJson(self::SOL_URL.'/api/v2/auth/nonce?address='.$address)->json('message'));

        $this->getJson(self::SOL_URL.'/api/v2/auth/nonce?address=0x27407eda8e2bb47c')->assertStatus(422);
        $this->getJson(self::SOL_URL.'/api/v2/auth/nonce?address='.substr($address, 0, -1).'0')->assertStatus(422); // '0' is not base58
    }

    public function test_siws_login_creates_a_solana_user_and_a_session(): void
    {
        [$address, $secret] = $this->keypair();
        $r = $this->signIn($address, $secret)->assertOk();
        $r->assertExactJson(['result' => true, 'chain' => 'solana', 'address' => $address]);
        $this->assertStringContainsString('no-store', (string) $r->headers->get('Cache-Control'));

        $this->getJson(self::SOL_URL.'/api/v2/auth/me')->assertOk()
            ->assertExactJson(['chain' => 'solana', 'authenticated' => true, 'address' => $address]);
        $this->assertSame($address, session('solfub.wallet'), 'one sign-in also covers the FUB studio');

        $user = User::query()->sole();
        $this->assertSame('solana', $user->chain);
        $this->assertSame($address, $user->sol_address);
        $this->assertSame($address, $user->name);
        $this->assertSame('sol:'.hash('sha256', $address), $user->email);
        $this->assertNull($user->auth_type);

        // signing in again reuses the row; base64 signatures work too
        $this->signIn($address, $secret, true)->assertOk()->assertJson(['result' => true]);
        $this->assertSame(1, User::query()->count());

        $this->postJson(self::SOL_URL.'/api/v2/auth/logout')->assertOk()->assertExactJson(['result' => true]);
        $this->getJson(self::SOL_URL.'/api/v2/auth/me')->assertExactJson(['chain' => 'solana', 'authenticated' => false, 'address' => null]);
        $this->assertNull(session('solfub.wallet'));
    }

    public function test_bad_signatures_replays_and_expired_challenges_are_refused(): void
    {
        [$address, $secret] = $this->keypair();
        [$other, $otherSecret] = $this->keypair();

        // signature of another key
        $c = $this->getJson(self::SOL_URL.'/api/v2/auth/nonce?address='.$address)->json();
        $this->postJson(self::SOL_URL.'/api/v2/auth/login', ['address' => $address, 'signature' => $this->sign($c['message'], $otherSecret)])
            ->assertStatus(422)->assertJson(['result' => false]);

        // the challenge is consumed by a failed attempt: the right signature of the old message no longer works
        $this->postJson(self::SOL_URL.'/api/v2/auth/login', ['address' => $address, 'signature' => $this->sign($c['message'], $secret)])->assertStatus(422);

        // challenge of address A, login as B
        $c = $this->getJson(self::SOL_URL.'/api/v2/auth/nonce?address='.$address)->json();
        $this->postJson(self::SOL_URL.'/api/v2/auth/login', ['address' => $other, 'signature' => $this->sign(str_replace($address, $other, $c['message']), $otherSecret)])->assertStatus(422);

        // replay of a signature that already logged in
        $c = $this->getJson(self::SOL_URL.'/api/v2/auth/nonce?address='.$address)->json();
        $sig = $this->sign($c['message'], $secret);
        $this->postJson(self::SOL_URL.'/api/v2/auth/login', ['address' => $address, 'signature' => $sig])->assertOk();
        $this->postJson(self::SOL_URL.'/api/v2/auth/login', ['address' => $address, 'signature' => $sig])->assertStatus(422);

        // expired
        $c = $this->getJson(self::SOL_URL.'/api/v2/auth/nonce?address='.$address)->json();
        $this->travel(601)->seconds();
        $this->postJson(self::SOL_URL.'/api/v2/auth/login', ['address' => $address, 'signature' => $this->sign($c['message'], $secret)])->assertStatus(422);
        $this->travelBack();

        // malformed input
        $this->postJson(self::SOL_URL.'/api/v2/auth/login', ['address' => 'nope', 'signature' => 'x'])->assertStatus(422);
        $this->postJson(self::SOL_URL.'/api/v2/auth/login', ['address' => $address])->assertStatus(422);
        $this->getJson(self::SOL_URL.'/api/v2/auth/nonce?address='.$address);
        $this->postJson(self::SOL_URL.'/api/v2/auth/login', ['address' => $address, 'signature' => base64_encode('short')])->assertStatus(422);
    }

    public function test_challenge_is_bound_to_the_host(): void
    {
        config(['solana_site.hosts' => [self::SOL, 'solana2.example.test']]);
        [$address, $secret] = $this->keypair();
        $c = $this->getJson(self::SOL_URL.'/api/v2/auth/nonce?address='.$address)->json();
        // same session, other Solana host: the message names the first host, so it is refused
        $this->postJson('http://solana2.example.test/api/v2/auth/login', ['address' => $address, 'signature' => $this->sign($c['message'], $secret)])->assertStatus(422);
        $this->assertSame(0, User::query()->count());
    }

    public function test_sol_address_is_case_sensitive_and_unique(): void
    {
        [$address] = $this->keypair();
        $user = SolanaLogin::userFor($address);
        $this->assertSame($user->id, SolanaLogin::userFor($address)->id);
        $swapped = strtr($address, 'abcdefghijkmnopqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ', 'ABCDEFGHIJKMNOPQRSTUVWXYZabcdefghjklmnpqrstuvwxyz');
        $this->assertNotSame($address, $swapped);
        $twin = SolanaLogin::userFor($swapped);
        $this->assertNotSame($user->id, $twin->id, 'addresses that differ only in case are different users');
        $this->assertNotSame($user->email, $twin->email);
        $this->expectException(\Illuminate\Database\QueryException::class);
        DB::table('users')->insert(['name' => 'x', 'email' => 'x', 'password' => 'x', 'chain' => 'solana', 'sol_address' => $address]);
    }

    public function test_flow_and_solana_logins_never_cross(): void
    {
        // a Flow login (shared session domain) is not a Solana login on the Solana host
        $flow = User::query()->forceCreate(['name' => '0x27407eda8e2bb47c', 'email' => '0x27407eda8e2bb47c', 'password' => 'x']);
        Auth::login($flow);
        $this->getJson(self::SOL_URL.'/api/v2/auth/me')->assertExactJson(['chain' => 'solana', 'authenticated' => false, 'address' => null]);
        $this->getJson('http://localhost/api/v2/auth/me')->assertExactJson(['authenticated' => true, 'address' => '0x27407eda8e2bb47c']);
        Auth::logout();

        // a Solana user is anonymous for the Flow host's login API
        [$address, $secret] = $this->keypair();
        $this->signIn($address, $secret)->assertOk();
        $this->getJson('http://localhost/api/v2/auth/me')->assertExactJson(['authenticated' => false, 'address' => null]);
    }

    public function test_flow_host_auth_api_is_unchanged(): void
    {
        $before = $this->withSolanaHosts([], fn () => $this->getJson('http://localhost/api/v2/auth/me'));
        $after = $this->getJson('http://localhost/api/v2/auth/me');
        $this->assertSame($before->getContent(), $after->getContent());
        $this->assertSame($before->headers->get('Cache-Control'), $after->headers->get('Cache-Control'));

        $nonce = $this->getJson('http://localhost/api/v2/auth/nonce?address=x')->assertOk()->json();
        $this->assertSame(['nonce', 'message', 'authenticated', 'address'], array_keys($nonce), 'Flow nonce shape (FCL account-proof)');
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $nonce['nonce']);

        // a Solana signature posted to the Flow host goes to the Flow verifier (FCL), never to SIWS
        [$address, $secret] = $this->keypair();
        $this->postJson('http://localhost/api/v2/auth/login', ['address' => $address, 'signature' => $this->sign('x', $secret)])
            ->assertOk()->assertExactJson(['result' => false, 'address' => null]);
    }

    private function withSolanaHosts(array $hosts, \Closure $fn)
    {
        $old = config('solana_site.hosts');
        config(['solana_site.hosts' => $hosts]);
        try {
            return $fn();
        } finally {
            config(['solana_site.hosts' => $old]);
        }
    }

    public function test_login_answers_503_while_the_users_table_is_not_migrated(): void
    {
        Schema::drop('users');
        $this->migrateUsers(false);
        [$address, $secret] = $this->keypair();
        $this->signIn($address, $secret)->assertStatus(503)->assertJson(['result' => false]);
    }

    public function test_migration_is_additive_and_reversible(): void
    {
        $this->assertTrue(Schema::hasColumns('users', ['chain', 'sol_address', 'auth_type', 'email']));
        $migration = require base_path('database/migrations/2026_12_07_400001_add_chain_to_users.php');
        $migration->up(); // idempotent
        $migration->down();
        $this->assertFalse(Schema::hasColumn('users', 'chain'));
        $this->assertFalse(Schema::hasColumn('users', 'sol_address'));
        $this->assertTrue(Schema::hasColumns('users', ['auth_type', 'email', 'name']));
        $migration->up();
        $this->assertTrue(Schema::hasColumns('users', ['chain', 'sol_address']));
    }

    // ------------------------------------------------------------------ pages

    public function test_solana_host_nav_has_the_solana_wallet_and_no_fcl(): void
    {
        $this->reloadWebRoutes(); // /get-started is a host-bound route of the Solana host
        foreach (['/privacy', '/get-started', '/dust'] as $path) {
            $html = $this->get(self::SOL_URL.$path)->assertOk()->getContent();
            preg_match('#<nav id="main-nav".*?</nav>#s', $html, $nav);
            $nav = $nav[0] ?? '';
            $this->assertStringContainsString('<div class="v2-solw" x-data="solWallet()"', $nav, "$path: Solana wallet in the bar");
            $this->assertStringContainsString('Connect Solana wallet', $nav);
            $this->assertStringContainsString('data-sol-wallet="picker"', $nav);
            $this->assertStringContainsString('Verify wallet (free signature)', $nav);
            $this->assertStringNotContainsString('fcl.authenticate', $nav, "$path: no Flow wallet button");
            $this->assertStringNotContainsString('class="user-menu"', $nav);
            $this->assertStringNotContainsString('FLOW\'', $nav);

            // boot data + bundle before app.js (the Alpine component must exist when Alpine starts)
            preg_match('#<script>window\.SOL_WALLET = (\{.*?\});</script>#', $html, $boot);
            $this->assertNotEmpty($boot, "$path: SOL_WALLET boot");
            $b = json_decode($boot[1], true);
            $this->assertSame(['cluster', 'chainId', 'rpc', 'relay', 'explorer', 'api', 'privy', 'flowUrl', 'portalUrl', 'kit'], array_keys($b));
            $this->assertNull($b['relay'], 'no Solana data routes here: the bundle sends nothing (never a public RPC)');
            $this->assertSame('devnet', $b['cluster']);
            $this->assertSame('https://api.devnet.solana.com', $b['rpc']);
            $this->assertSame('/api/v2/auth', $b['api']);
            $this->assertNull($b['privy'], 'no Privy App ID in the test env: extension wallets only');
            $this->assertLessThan(strpos($html, '/js/app.js'), strpos($html, '/js/sol-wallet.js'));

            // footer per chain
            preg_match('#<footer id="footer".*?</footer>#s', $html, $foot);
            $foot = $foot[0] ?? '';
            // both chains, Solana first (Luca, 7 Dec 2026)
            $this->assertStringContainsString('Powered by <a href="https://solana.com" target="_blank" rel="noopener">Solana</a> · <a href="https://flow.com"', $foot);
            $this->assertMatchesRegularExpression('#>Solana</a>.*>Phantom</a>.*>Privy</a>.*>MetaMask</a>.*>Flow Wallet</a>.*>Dapper</a>.*>Emerald City</a>.*>\.find</a>#s', $foot);
            $this->assertStringNotContainsString('Powered by <a href="https://flow.com"', $foot);
        }
    }

    public function test_flow_host_pages_have_no_solana_wallet(): void
    {
        // test-deploy banner per chain
        config(['app.banner' => 'TESTNET - Flow testnet, nothing here is real']);
        $this->assertStringContainsString('>TESTNET - Solana devnet, nothing here is real</div>', $this->get(self::SOL_URL.'/privacy')->getContent());
        $this->assertStringContainsString('>TESTNET - Flow testnet, nothing here is real</div>', $this->get('http://localhost/privacy')->getContent());
        config(['solana_wallet.banner' => 'STAGING - Solana devnet']);
        $this->assertStringContainsString('>STAGING - Solana devnet</div>', $this->get(self::SOL_URL.'/privacy')->getContent());
        config(['app.banner' => '']);
        $this->assertStringNotContainsString('env-banner', $this->get(self::SOL_URL.'/privacy')->getContent());
        foreach ([null, 'on'] as $v2) {
            config(['stealth.features.site_v2' => $v2]);
            $html = $this->get('http://localhost/privacy')->assertOk()->getContent();
            $this->assertStringNotContainsString('SOL_WALLET', $html);
            $this->assertStringNotContainsString('sol-wallet.js', $html);
            $this->assertStringNotContainsString('v2-solw', $html);
            if ($v2) {
                $this->assertStringContainsString('fcl.authenticate()', $html);
                $this->assertStringContainsString('Powered by <a href="https://flow.com"', $html);
                $this->assertStringContainsString('>Dapper</a>', $html);
            }
        }
    }

    public function test_bootstrap_offers_email_only_with_a_built_privy_package(): void
    {
        config(['portal.privy.app_id' => 'cltestappid0001']);
        $dir = public_path('js/portal-privy-test-'.uniqid());
        config(['portal.privy.dir' => trim(str_replace(public_path(), '', $dir), '/')]);
        $this->assertNull(SolanaLogin::bootstrap()['privy'], 'App ID without the built script: no email entry');
        mkdir($dir, 0755, true);
        try {
            file_put_contents($dir.'/manifest.json', json_encode(['entry' => 'index-abc.js', 'id' => 'abc']));
            $privy = SolanaLogin::bootstrap()['privy'];
            $this->assertSame('cltestappid0001', $privy['appId']);
            $this->assertStringEndsWith('/index-abc.js?id=abc', $privy['chunk']);
            config(['solana_wallet.email' => false]);
            $this->assertNull(SolanaLogin::bootstrap()['privy'], 'SOLANA_WALLET_EMAIL=false');
        } finally {
            @unlink($dir.'/manifest.json');
            @rmdir($dir);
        }
    }
}
