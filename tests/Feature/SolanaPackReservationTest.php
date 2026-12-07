<?php

namespace Tests\Feature;

use App\Http\Middleware\ThrottleRequestsPerRoute;
use App\Models\User;
use App\Services\SolanaIslands\Decoder;
use App\Services\SolanaIslands\Pda;
use App\Support\PackReservation;
use App\Support\SolanaLogin;
use App\Support\SolanaPacks;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Pack reservation backend (W1, docs/SOLANA-SITE.md §Packs; P1 BUILDERS.md buy_pack, review L-5): the server picks the
 * pack and signs "FLVPACK1" ‖ program ‖ sale u32 ‖ pack u64 ‖ buyer ‖ expiry i64 [‖ epoch u32] with the key file.
 * Fake RPC: sale #1 with this test's key as signer, two packs held by the sale PDA.
 */
class SolanaPackReservationTest extends TestCase
{
    private const SOL_URL = 'http://solana.example.test';

    private const BUILDERS = 'BuwUzZezhJSsbQaB1vvcCQiy5GBKW7To7SAnUae1SZkS';

    private const BUYER = 'F2XD8qRCD7eEwqU5du6184hPdCCycuE4BD9dSrbwt3Ht';

    private const BUYER2 = 'CfxpWGoF8egmRM4NMs4TsuCuxe42vmzP1nQVoXUzbdcB';

    private const BUYER3 = 'FaQQtiVpLuytG8DUhYFHYb7mgDVt34WaoEksKdSoXmxT';

    private string $keyFile;

    private string $public;

    /** sale signer (raw 32 B; zero = open sale), epoch (null = v1 layout), paused */
    private array $sale = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMix();
        $pair = sodium_crypto_sign_keypair();
        $this->public = sodium_crypto_sign_publickey($pair);
        $this->keyFile = sys_get_temp_dir().'/w1-resv-'.bin2hex(random_bytes(4)).'.json';
        $this->writeKey(sodium_crypto_sign_secretkey($pair), 0600);
        $this->sale = ['signer' => $this->public, 'epoch' => 7, 'paused' => false];
        config([
            'session.driver' => 'array', 'cache.default' => 'array', 'headless.enabled' => false, 'app.banner' => '',
            'portal.enabled' => false, 'portal.host' => '',
            'solana_site.hosts' => ['solana.example.test'], 'solana_site.url' => '', 'solana_site.flow_url' => '', 'solana_site.force_v2' => true,
            'solana_chain.rpc_url' => 'https://rpc.example.test/', 'solana_chain.helius_key_file' => '', 'solana_chain.das' => true,
            'solana_chain.flovatar_program' => '5x55XNDyeCaLyjyU8Snb3Amk5m8go6dEewsi7K5Roi5K',
            'solana_packs.enabled' => true, 'solana_packs.buy' => true, 'solana_packs.builders_program' => self::BUILDERS, 'solana_packs.sales' => [1],
            'solana_packs.reservation_key_file' => $this->keyFile, 'solana_packs.reservation_ttl' => 300,
        ]);
        PackReservation::forget();
        Cache::flush();
        $this->withoutMiddleware(ThrottleRequestsPerRoute::class);
        Http::fake(['rpc.example.test/*' => fn ($req) => Http::response(['jsonrpc' => '2.0', 'id' => 1, 'result' => $this->rpc($req->data()['method'], $req->data()['params'] ?? [])])]);
    }

    protected function tearDown(): void
    {
        @unlink($this->keyFile);
        PackReservation::forget();
        parent::tearDown();
    }

    private function writeKey(string $secret64, int $mode): void
    {
        file_put_contents($this->keyFile, json_encode(array_values(unpack('C*', $secret64))));
        chmod($this->keyFile, $mode);
        PackReservation::forget();
    }

    private function rpc(string $method, array $p)
    {
        if ($method === 'getMultipleAccounts') {
            return ['context' => ['slot' => 1], 'value' => array_map(function ($k) {
                if ($k === Pda::find(['config'], self::BUILDERS)[0]) {
                    return ['owner' => self::BUILDERS, 'lamports' => 1, 'data' => [base64_encode(str_repeat("\1", 136)), 'base64']];
                }
                if ($k !== SolanaPacks::salePda(1, self::BUILDERS)) {
                    return null;
                }
                $d = pack('C8', ...SolanaPacks::SALE_DISCRIMINATOR).pack('V', 1).chr(254).chr($this->sale['paused'] ? 1 : 0)
                    .pack('P', 10000000).pack('P', 0).$this->sale['signer'].pack('V', 3);
                if ($this->sale['epoch'] !== null) {
                    $d .= pack('V', $this->sale['epoch']);
                }

                return ['owner' => self::BUILDERS, 'lamports' => 1, 'data' => [base64_encode($d), 'base64']];
            }, $p[0])];
        }
        if ($method === 'getProgramAccounts') {
            $sale = SolanaPacks::salePda(1, self::BUILDERS);
            $coll = Pda::find(['collection', chr(5)], self::BUILDERS)[0];
            $core = fn (string $name) => base64_encode(chr(1).Decoder::b58decode($sale).chr(2).Decoder::b58decode($coll).pack('V', strlen($name)).$name.pack('V', 0).chr(0));
            $out = [];
            foreach (['11349904', '11349905'] as $id) {
                $out[] = ['pubkey' => Pda::find(['asset', chr(5), \App\Chain\Solana\Addresses::u64($id)], self::BUILDERS)[0], 'account' => ['data' => [$core('Standard Pack #'.$id), 'base64']]];
            }

            return $out;
        }

        return null;
    }

    private function loadRoutes(): void
    {
        config(['solana_chain.enabled' => true]);
        Route::setRoutes(new RouteCollection);
        Route::middleware('web')->group(base_path('routes/web.php'));
        Route::getRoutes()->refreshNameLookups();
    }

    private function signedIn(string $address): void
    {
        $u = new User;
        $u->forceFill(['id' => crc32($address), 'name' => 'sol', 'email' => SolanaLogin::emailFor($address), 'chain' => SolanaLogin::CHAIN, 'sol_address' => $address]);
        $this->actingAs($u);
    }

    private function reserve(): \Illuminate\Testing\TestResponse
    {
        return $this->withoutMiddleware(\App\Http\Middleware\VerifyCsrfToken::class)->postJson(self::SOL_URL.'/sol/api/pack-reserve', ['sale_id' => 1]);
    }

    public function test_message_layout_matches_the_program_and_the_page(): void
    {
        $m = PackReservation::message(self::BUILDERS, 1, '11349904', self::BUYER, 1765000000, null);
        $this->assertSame(92, strlen($m), 'spec v1 / v1.1');
        $this->assertSame('FLVPACK1', substr($m, 0, 8));
        $this->assertSame(Decoder::b58decode(self::BUILDERS), substr($m, 8, 32));
        $this->assertSame([1], array_values(unpack('V', substr($m, 40, 4))));
        $this->assertSame(Decoder::b58decode(self::BUYER), substr($m, 52, 32));
        $m2 = PackReservation::message(self::BUILDERS, 1, '11349904', self::BUYER, 1765000000, 7);
        $this->assertSame(96, strlen($m2), 'spec v1.2: + sale epoch u32');
        $this->assertSame($m.pack('V', 7), $m2);
        // shared vector with tests/js/sol-packs.test.mjs (the page's packReservationMessage)
        $this->assertSame('51878fcdb4425d29b4546adbc3543644f9c73e9fa536bf99d38920b2e21847fa', hash('sha256', $m));
        $this->assertSame('b921a5af1098546aced34ac2337041646ae334986edb887d75ec205cf6acf1fc', hash('sha256', $m2));
    }

    public function test_key_file_rules(): void
    {
        $this->assertSame(Decoder::b58encode($this->public), PackReservation::publicKey());
        $this->assertTrue(PackReservation::configured());

        chmod($this->keyFile, 0644);
        PackReservation::forget();
        $this->assertNull(PackReservation::publicKey(), 'group/world-readable key file is refused');

        $other = sodium_crypto_sign_keypair();
        $this->writeKey(substr(sodium_crypto_sign_secretkey($other), 0, 32).$this->public, 0600);
        $this->assertNull(PackReservation::publicKey(), 'public half must match the seed');

        config(['solana_packs.reservation_key_file' => '']);
        PackReservation::forget();
        $this->assertFalse(PackReservation::configured());
    }

    public function test_reserve_signs_for_the_signed_in_wallet_and_assigns_distinct_packs(): void
    {
        $this->loadRoutes();
        $this->reserve()->assertStatus(401)->assertJson(['error' => 'auth']);

        $this->signedIn(self::BUYER);
        $now = time();
        $r = $this->reserve()->assertOk()->json();
        $this->assertSame([1, self::BUYER, 7, Decoder::b58encode($this->public), self::BUILDERS], [$r['sale_id'], $r['buyer'], $r['epoch'], $r['signer'], $r['program']]);
        $this->assertContains($r['pack_id'], ['11349904', '11349905']);
        $this->assertEqualsWithDelta($now + 300, $r['expiry'], 3);
        $msg = PackReservation::message(self::BUILDERS, 1, $r['pack_id'], self::BUYER, $r['expiry'], 7);
        $this->assertTrue(sodium_crypto_sign_verify_detached(base64_decode($r['signature']), $msg, $this->public), 'ed25519 over the 96-byte v1.2 message');
        $this->assertSame($r, $this->reserve()->assertOk()->json(), 'asking again returns the same reservation');
        $this->assertStringNotContainsString(file_get_contents($this->keyFile), json_encode($r));

        $this->signedIn(self::BUYER2);
        $r2 = $this->reserve()->assertOk()->json();
        $this->assertNotSame($r['pack_id'], $r2['pack_id'], 'a pack with an open reservation is not handed to another buyer');

        $this->signedIn(self::BUYER3);
        $this->reserve()->assertStatus(409)->assertJson(['error' => 'sold_out']);

        // a new sale epoch (set_pack_sale / withdraw) frees the packs and changes the message
        $this->sale['epoch'] = 8;
        $r3 = $this->reserve()->assertOk()->json();
        $this->assertSame(8, $r3['epoch']);
        $this->assertTrue(sodium_crypto_sign_verify_detached(base64_decode($r3['signature']),
            PackReservation::message(self::BUILDERS, 1, $r3['pack_id'], self::BUYER3, $r3['expiry'], 8), $this->public));
    }

    public function test_v1_sale_layout_signs_the_92_byte_message(): void
    {
        $this->sale['epoch'] = null;
        $this->loadRoutes();
        $this->signedIn(self::BUYER);
        $r = $this->reserve()->assertOk()->json();
        $this->assertNull($r['epoch']);
        $this->assertTrue(sodium_crypto_sign_verify_detached(base64_decode($r['signature']),
            PackReservation::message(self::BUILDERS, 1, $r['pack_id'], self::BUYER, $r['expiry'], null), $this->public));
    }

    public function test_refusals(): void
    {
        $this->loadRoutes();
        $this->signedIn(self::BUYER);

        $this->sale['signer'] = sodium_crypto_sign_publickey(sodium_crypto_sign_keypair());
        $this->reserve()->assertStatus(409)->assertJson(['error' => 'other_key']);
        $this->sale['signer'] = str_repeat("\0", 32);
        $this->reserve()->assertStatus(409)->assertJson(['error' => 'open']);
        $this->sale = ['signer' => $this->public, 'epoch' => 7, 'paused' => true];
        $this->reserve()->assertStatus(409)->assertJson(['error' => 'paused']);
        $this->sale['paused'] = false;
        $this->withoutMiddleware(\App\Http\Middleware\VerifyCsrfToken::class)->postJson(self::SOL_URL.'/sol/api/pack-reserve', ['sale_id' => 2])->assertStatus(404)->assertJson(['error' => 'sale']);
        $this->withoutMiddleware(\App\Http\Middleware\VerifyCsrfToken::class)->postJson(self::SOL_URL.'/sol/api/pack-reserve', ['sale_id' => 'x'])->assertStatus(422);

        config(['solana_packs.reservation_key_file' => '']);
        PackReservation::forget();
        $this->reserve()->assertStatus(404)->assertJson(['error' => 'off']);

        // Flow host: no such route
        $this->withoutMiddleware(\App\Http\Middleware\VerifyCsrfToken::class)->postJson('http://flow.example.test/sol/api/pack-reserve', ['sale_id' => 1])->assertNotFound();
    }

    public function test_csrf_and_throttle_on_the_route(): void
    {
        $this->loadRoutes();
        $route = Route::getRoutes()->getByName('sol.api.pack-reserve');
        $this->assertSame(['POST'], $route->methods());
        $this->assertContains('throttle:10,1', $route->gatherMiddleware());
        $this->assertContains('web', $route->gatherMiddleware(), 'session + CSRF');
    }

    public function test_sales_json_flags_the_reserved_sale_this_site_can_sign(): void
    {
        $this->loadRoutes();
        $s = $this->getJson(self::SOL_URL.'/sol/api/pack-sales')->assertOk()->json('sales.0');
        $this->assertSame([true, true, Decoder::b58encode($this->public), 7], [$s['reservation'], $s['reservable'], $s['signer'], $s['epoch']]);

        Cache::flush();
        $this->sale['signer'] = sodium_crypto_sign_publickey(sodium_crypto_sign_keypair());
        $s = $this->getJson(self::SOL_URL.'/sol/api/pack-sales')->json('sales.0');
        $this->assertSame([true, false], [$s['reservation'], $s['reservable']], 'another key: the button stays off');
    }
}
