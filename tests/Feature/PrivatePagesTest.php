<?php

namespace Tests\Feature;

use App\Http\Middleware\ThrottleRequestsPerRoute;
use App\Models\User;
use App\Services\Headless\StaticSiteBuilder;
use App\Support\PrivatePages;
use App\Support\Stealth;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Private pages (App\Support\PrivatePages, docs/PRIVATE-PAGES.md): static folders from storage, only for stealth
 * requests; anonymous = plain 404 without cookies; private/noindex answers; safe paths; media Range support.
 */
class PrivatePagesTest extends TestCase
{
    private const SECRET = 'test-stealth-secret-0123456789abcdef-XYZ';

    private const ADMIN = '0x989eaeed9ce94cd2';

    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir().'/private-pages-test-'.uniqid();
        @mkdir($this->root.'/set-1/assets/sub', 0775, true);
        @mkdir($this->root.'/other', 0775, true);
        file_put_contents($this->root.'/set-1/index.html', '<!doctype html><title>INDEX-PAGE</title>');
        file_put_contents($this->root.'/set-1/assets/a.png', "\x89PNG\r\n\x1a\nPNGDATA");
        file_put_contents($this->root.'/set-1/assets/sub/index.html', 'SUB-INDEX');
        file_put_contents($this->root.'/set-1/assets/clip.mp4', str_repeat('0123456789', 30000)); // 300 000 bytes
        file_put_contents($this->root.'/set-1/assets/doc.pdf', '%PDF-1.4 x');
        file_put_contents($this->root.'/set-1/assets/v.svg', '<svg xmlns="http://www.w3.org/2000/svg"/>');
        file_put_contents($this->root.'/set-1/assets/space name.jpg', 'JPEG');
        file_put_contents($this->root.'/set-1/.hidden.html', 'HIDDEN');
        file_put_contents($this->root.'/set-1/run.php', '<?php echo 1;');
        file_put_contents($this->root.'/other/secret.html', 'OTHER-SET');
        file_put_contents($this->root.'/outside.html', 'OUTSIDE');
        @symlink($this->root.'/outside.html', $this->root.'/set-1/link.html');

        config([
            'database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:',
            'session.driver' => 'array', 'cache.default' => 'array', 'headless.enabled' => false,
            'services.flow.network' => 'testnet',
            'stealth.secret' => self::SECRET, 'stealth.admin_addresses' => [self::ADMIN],
            'stealth.features' => ['passkey' => null, 'dust_market' => null, 'quests' => null, 'swap' => null, 'terrakit' => null, 'pages' => null],
            'flovatar.dustSwap.enabled' => false, 'terrakit.check_enabled' => false,
            'private_pages.root' => $this->root, 'private_pages.path' => 'hq', 'private_pages.range_chunk_bytes' => 100000,
        ]);
        DB::purge();
        $this->withoutMiddleware(ThrottleRequestsPerRoute::class);
    }

    protected function tearDown(): void
    {
        $files = ['set-1/index.html', 'set-1/assets/a.png', 'set-1/assets/sub/index.html', 'set-1/assets/clip.mp4', 'set-1/assets/doc.pdf',
            'set-1/assets/v.svg', 'set-1/assets/space name.jpg', 'set-1/.hidden.html', 'set-1/run.php', 'set-1/link.html', 'other/secret.html', 'outside.html'];
        foreach ($files as $f) {
            @unlink($this->root.'/'.$f);
        }
        foreach (['set-1/assets/sub', 'set-1/assets', 'set-1', 'other', ''] as $d) {
            @rmdir($this->root.'/'.$d);
        }
        parent::tearDown();
    }

    private function routes(): void
    {
        Route::middleware('web')->group(base_path('routes/private-pages.php'));
        app('router')->getRoutes()->refreshNameLookups();
    }

    /** Through the HTTP kernel with the URI exactly as given (the test client trims trailing slashes). */
    private function send(string $uri, array $headers = [], array $cookies = []): TestResponse
    {
        $server = ['HTTP_HOST' => 'localhost', 'HTTPS' => 'on'];
        foreach ($headers as $k => $v) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', $k))] = $v;
        }
        $request = Request::create('https://localhost'.$uri, 'GET', [], $cookies, [], $server);
        $kernel = $this->app->make(HttpKernel::class);
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);

        return TestResponse::fromBaseResponse($response);
    }

    private function stealthGet(string $uri, array $headers = []): TestResponse
    {
        return $this->send($uri, $headers, ['fl_s' => Stealth::makeCookie('s', null, 60)->getValue()]);
    }

    private function assertPrivate($response): void
    {
        $cc = (string) $response->headers->get('Cache-Control');
        $this->assertStringContainsString('private', $cc);
        $this->assertStringContainsString('no-store', $cc);
        $this->assertStringNotContainsString('public', $cc);
        $this->assertStringContainsString('noindex', (string) $response->headers->get('X-Robots-Tag'));
    }

    public function test_off_by_default_no_route_and_nothing_in_static_builds(): void
    {
        $this->assertSame('off', Stealth::mode('pages'));
        $this->assertFalse(Stealth::active('pages'));
        $this->stealthGet('/hq/set-1/')->assertNotFound();
        $paths = array_keys(StaticSiteBuilder::shells());
        $this->assertSame([], array_values(array_filter($paths, fn ($p) => str_starts_with($p, '/hq'))));
        $this->assertStringNotContainsString(PrivatePages::root(), (string) public_path());
    }

    public function test_stealth_anonymous_gets_plain_404_without_cookies(): void
    {
        config(['stealth.features.pages' => 'stealth']);
        $this->routes();
        foreach (['/hq', '/hq/set-1', '/hq/set-1/', '/hq/set-1/index.html', '/hq/set-1/assets/clip.mp4', '/hq/nope/x.png'] as $uri) {
            $r = $this->send($uri);
            $r->assertNotFound();
            $this->assertCount(0, $r->headers->getCookies(), "no cookie for anonymous $uri");
            $this->assertStringNotContainsString('INDEX-PAGE', (string) $r->getContent());
        }
        // a forged / foreign cookie is not enough either
        $this->send('/hq/set-1/', [], ['fl_s' => 'abc.def'])->assertNotFound();
    }

    public function test_stealth_cookie_sees_pages_private_and_noindex(): void
    {
        config(['stealth.features.pages' => 'stealth']);
        $this->routes();
        $r = $this->stealthGet('/hq/set-1/')->assertOk();
        $this->assertStringContainsString('INDEX-PAGE', $r->streamedContent());
        $this->assertStringStartsWith('text/html', (string) $r->headers->get('Content-Type'));
        $this->assertPrivate($r);

        $r = $this->stealthGet('/hq/set-1')->assertStatus(301);
        $this->assertSame('/hq/set-1/', $r->headers->get('Location'), 'relative redirect to the slash form');
        $r = $this->stealthGet('/hq/set-1/assets/sub')->assertStatus(301);
        $this->assertSame('/hq/set-1/assets/sub/', $r->headers->get('Location'));
        $this->assertSame('SUB-INDEX', $this->stealthGet('/hq/set-1/assets/sub/')->assertOk()->streamedContent());

        foreach (['assets/a.png' => 'image/png', 'assets/doc.pdf' => 'application/pdf', 'assets/v.svg' => 'image/svg+xml',
            'assets/clip.mp4' => 'video/mp4', 'assets/space%20name.jpg' => 'image/jpeg'] as $f => $type) {
            $r = $this->stealthGet('/hq/set-1/'.$f)->assertOk();
            $this->assertSame($type, $r->headers->get('Content-Type'), $f);
            $this->assertSame('nosniff', $r->headers->get('X-Content-Type-Options'));
            $this->assertPrivate($r);
        }

        $list = $this->stealthGet('/hq')->assertOk();
        $this->assertStringContainsString('/hq/set-1/', $list->getContent());
        $this->assertPrivate($list);
    }

    public function test_path_safety(): void
    {
        config(['stealth.features.pages' => 'stealth']);
        $this->routes();
        foreach ([
            '/hq/set-1/../outside.html', '/hq/set-1/%2e%2e/outside.html', '/hq/set-1/assets/%2e%2e/%2e%2e/outside.html',
            '/hq/set-1/..%2Fother%2Fsecret.html', '/hq/set-1/.hidden.html', '/hq/set-1/run.php', '/hq/set-1/link.html',
            '/hq/set-1/assets%5Ca.png', '/hq/set-1/assets/a.png%00.html', '/hq/set-1/missing.png', '/hq/set-1/index.html/',
            '/hq/SET-1/', '/hq/.git/', '/hq/set-1/assets/a.png/',
        ] as $uri) {
            $r = $this->stealthGet($uri);
            $this->assertContains($r->getStatusCode(), [404, 400], "$uri must not be served");
            $body = $r->baseResponse instanceof \Symfony\Component\HttpFoundation\BinaryFileResponse ? $r->streamedContent() : (string) $r->getContent();
            foreach (['OUTSIDE', 'OTHER-SET', 'HIDDEN', '<?php'] as $needle) {
                $this->assertStringNotContainsString($needle, $body, $uri);
            }
        }
        $this->assertNull(PrivatePages::resolve('set-1', '../outside.html'));
        $this->assertNull(PrivatePages::resolve('../set-1', 'index.html'));
        $this->assertNull(PrivatePages::resolve('set-1', 'assets\\a.png'), 'backslash');
        $this->assertNull(PrivatePages::resolve('set-1', "assets/a.png\0"), 'NUL');
        $this->assertNull(PrivatePages::resolve('set-1', 'link.html'), 'symlink out of the set');
        $this->assertNotNull(PrivatePages::resolve('set-1', 'assets/a.png'));
    }

    public function test_media_range_requests_and_open_ranges_are_sliced(): void
    {
        config(['stealth.features.pages' => 'stealth']);
        $this->routes();
        $r = $this->stealthGet('/hq/set-1/assets/clip.mp4', ['Range' => 'bytes=10-19']);
        $r->assertStatus(206);
        $this->assertSame('bytes 10-19/300000', $r->headers->get('Content-Range'));
        $this->assertSame('0123456789', $r->streamedContent());
        $this->assertSame('bytes', $r->headers->get('Accept-Ranges'));
        $this->assertPrivate($r);

        $r = $this->stealthGet('/hq/set-1/assets/clip.mp4', ['Range' => 'bytes=0-']);
        $r->assertStatus(206);
        $this->assertSame('bytes 0-99999/300000', $r->headers->get('Content-Range'), 'open range answered in a slice');
        $this->assertSame(100000, strlen($r->streamedContent()));

        $r = $this->stealthGet('/hq/set-1/assets/clip.mp4', ['Range' => 'bytes=250000-']);
        $r->assertStatus(206);
        $this->assertSame('bytes 250000-299999/300000', $r->headers->get('Content-Range'), 'the tail fits: untouched');

        $r = $this->stealthGet('/hq/set-1/assets/clip.mp4', ['Range' => 'bytes=400000-']);
        $this->assertContains($r->getStatusCode(), [200, 416], 'unsatisfiable range: whole file or 416, never a bogus slice');

        $r = $this->stealthGet('/hq/set-1/assets/clip.mp4')->assertOk();
        $this->assertSame(300000, strlen($r->streamedContent()), 'no Range = whole file');
    }

    public function test_admin_wallet_session_sees_pages_other_sessions_do_not(): void
    {
        config(['stealth.features.pages' => 'stealth']);
        $this->routes();
        Schema::create('users', function ($t) {
            $t->increments('id');
            $t->string('name')->nullable();
            $t->string('email')->nullable();
            $t->string('password')->nullable();
            $t->rememberToken();
            $t->timestamps();
        });
        $admin = User::forceCreate(['name' => self::ADMIN, 'email' => self::ADMIN, 'password' => 'x']);
        $this->actingAs($admin);
        $r = $this->send('/hq/set-1/', [], [config('session.cookie') => 'x'])->assertOk();
        $this->assertPrivate($r);

        $other = User::forceCreate(['name' => '0x1111111111111111', 'email' => '0x1111111111111111', 'password' => 'x']);
        $this->actingAs($other);
        $this->send('/hq/set-1/', [], [config('session.cookie') => 'x'])->assertNotFound();
    }

    public function test_configurable_path(): void
    {
        config(['stealth.features.pages' => 'stealth', 'private_pages.path' => 'notes-x']);
        $this->routes();
        $this->assertSame(['notes-x', 'notes-x/*'], Stealth::paths()['pages']);
        $this->stealthGet('/notes-x/set-1/')->assertOk();
        $this->send('/notes-x/set-1/')->assertNotFound();
        config(['private_pages.path' => '../bad']);
        $this->assertSame('hq', PrivatePages::path(), 'invalid prefix falls back to the default');
    }
}
