<?php

namespace Tests\Feature;

use App\Http\Controllers\PrivatePageAnswerController;
use App\Http\Middleware\ThrottleRequestsPerRoute;
use App\Models\User;
use App\Support\Stealth;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Answers on private pages (PrivatePageAnswerController, docs/PRIVATE-PAGES.md § Answers): same gate as the pages
 * (anonymous = plain 404 without cookies), same-origin JSON + custom header, validation/limits, no secrets, append-only
 * JSON lines, answers.json returns the latest answer per question.
 */
class PrivatePageAnswersTest extends TestCase
{
    private const SECRET = 'test-stealth-secret-0123456789abcdef-XYZ';

    private const ADMIN = '0x989eaeed9ce94cd2';

    private string $dir;

    private string $file;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/private-answers-test-'.uniqid();
        $this->file = $this->dir.'/hq/answers.jsonl';
        @mkdir($this->dir.'/pages/set-1', 0775, true);
        file_put_contents($this->dir.'/pages/set-1/index.html', 'INDEX');
        config([
            'database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:',
            'session.driver' => 'array', 'cache.default' => 'array', 'headless.enabled' => false,
            'services.flow.network' => 'testnet',
            'stealth.secret' => self::SECRET, 'stealth.admin_addresses' => [self::ADMIN],
            'stealth.features' => ['passkey' => null, 'dust_market' => null, 'quests' => null, 'swap' => null, 'terrakit' => null, 'pages' => 'stealth'],
            'flovatar.dustSwap.enabled' => false, 'terrakit.check_enabled' => false,
            'private_pages.root' => $this->dir.'/pages', 'private_pages.path' => 'hq', 'private_pages.answers_file' => $this->file,
        ]);
        DB::purge();
        $this->withoutMiddleware(ThrottleRequestsPerRoute::class);
        Route::middleware('web')->group(base_path('routes/private-pages.php'));
        app('router')->getRoutes()->refreshNameLookups();
    }

    protected function tearDown(): void
    {
        @unlink($this->file);
        @rmdir($this->dir.'/hq');
        @unlink($this->dir.'/pages/set-1/index.html');
        @rmdir($this->dir.'/pages/set-1');
        @rmdir($this->dir.'/pages');
        @rmdir($this->dir);
        parent::tearDown();
    }

    private function send(string $method, string $uri, $body = null, array $headers = [], array $cookies = []): TestResponse
    {
        $server = ['HTTP_HOST' => 'localhost', 'HTTPS' => 'on'];
        foreach ($headers as $k => $v) {
            $key = strtoupper(str_replace('-', '_', $k));
            $server[$key === 'CONTENT_TYPE' ? $key : 'HTTP_'.$key] = $v;
        }
        $content = $body === null ? null : (is_string($body) ? $body : json_encode($body));
        $request = Request::create('https://localhost'.$uri, $method, [], $cookies, [], $server, $content);
        $kernel = $this->app->make(HttpKernel::class);
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);

        return TestResponse::fromBaseResponse($response);
    }

    private function stealth(): array
    {
        return ['fl_s' => Stealth::makeCookie('s', null, 60)->getValue()];
    }

    private function postAnswer($body, array $headers = [], ?array $cookies = null): TestResponse
    {
        $headers += ['Content-Type' => 'application/json', 'X-Private-Answer' => '1', 'Origin' => 'https://localhost', 'Sec-Fetch-Site' => 'same-origin'];

        return $this->send('POST', '/hq/answers', $body, $headers, $cookies ?? $this->stealth());
    }

    private function lines(): array
    {
        return is_file($this->file) ? array_map(fn ($l) => json_decode($l, true), file($this->file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES)) : [];
    }

    public function test_anonymous_gets_plain_404_without_cookies_and_nothing_is_written(): void
    {
        foreach ([['GET', '/hq/answers.json', null], ['POST', '/hq/answers', ['question_id' => 'q1', 'choice' => 'a']]] as [$m, $uri, $body]) {
            $r = $this->send($m, $uri, $body, ['Content-Type' => 'application/json', 'X-Private-Answer' => '1']);
            $r->assertNotFound();
            $this->assertCount(0, $r->headers->getCookies(), "no cookie for anonymous $m $uri");
        }
        $this->send('POST', '/hq/answers', ['question_id' => 'q1', 'choice' => 'a'], ['Content-Type' => 'application/json', 'X-Private-Answer' => '1'], ['fl_s' => 'abc.def'])->assertNotFound();
        $this->assertSame([], $this->lines());
    }

    public function test_other_sessions_get_404_admin_wallet_session_is_allowed(): void
    {
        Schema::create('users', function ($t) {
            $t->increments('id');
            $t->string('name')->nullable();
            $t->string('email')->nullable();
            $t->string('password')->nullable();
            $t->rememberToken();
            $t->timestamps();
        });
        $this->actingAs(User::forceCreate(['name' => '0x1111111111111111', 'email' => '0x1111111111111111', 'password' => 'x']));
        $this->send('GET', '/hq/answers.json', null, [], [config('session.cookie') => 'x'])->assertNotFound();
        $this->postAnswer(['question_id' => 'q1', 'choice' => 'a'], [], [config('session.cookie') => 'x'])->assertNotFound();
        $this->assertSame([], $this->lines());

        $this->actingAs(User::forceCreate(['name' => self::ADMIN, 'email' => self::ADMIN, 'password' => 'x']));
        $this->postAnswer(['question_id' => 'q1', 'choice' => 'a'], [], [config('session.cookie') => 'x'])->assertOk();
        $this->assertSame('admin-session', $this->lines()[0]['via']);
    }

    public function test_mode_on_still_requires_the_gate_and_mode_off_has_no_route(): void
    {
        config(['stealth.features.pages' => 'on']);
        $this->send('GET', '/hq/answers.json')->assertNotFound();
        $this->postAnswer(['question_id' => 'q1', 'choice' => 'a'], [], [])->assertNotFound();
        $this->send('GET', '/hq/answers.json', null, [], $this->stealth())->assertOk();
        config(['stealth.features.pages' => 'off']);
        $this->send('GET', '/hq/answers.json', null, [], $this->stealth())->assertNotFound();
        $this->assertSame([], $this->lines());
    }

    public function test_gated_get_returns_csrf_and_private_headers(): void
    {
        $r = $this->send('GET', '/hq/answers.json', null, [], $this->stealth())->assertOk();
        $r->assertJsonStructure(['csrf', 'page', 'answers', 'count']);
        $this->assertSame(0, $r->json('count'));
        $this->assertStringContainsString('no-store', (string) $r->headers->get('Cache-Control'));
        $this->assertStringContainsString('private', (string) $r->headers->get('Cache-Control'));
        $this->assertStringContainsString('noindex', (string) $r->headers->get('X-Robots-Tag'));
        // the page itself still works next to the new routes
        $this->send('GET', '/hq/set-1/', null, [], $this->stealth())->assertOk();
    }

    public function test_persists_append_only_and_latest_answer_wins(): void
    {
        $this->postAnswer(['page' => 'set-1', 'question_id' => 'founder-letter', 'choice' => 'approve', 'note' => "line 1\r\nline 2"])
            ->assertOk()->assertJson(['ok' => true]);
        $this->postAnswer(['page' => 'set-1', 'answers' => [
            ['question_id' => 'founder-letter', 'choice' => 'edit', 'note' => 'Ünïcode ok – Đ'],
            ['question_id' => 'yt-t01', 'choice' => '', 'note' => 'https://youtu.be/abc'],
        ]], ['User-Agent' => 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) Firefox/140.0'])->assertOk();

        $rows = $this->lines();
        $this->assertCount(3, $rows);
        $this->assertSame(['question_id', 'choice', 'note', 'ts', 'page', 'ip_hash', 'ua', 'via'], array_keys($rows[0]));
        $this->assertSame("line 1\nline 2", $rows[0]['note']);
        $this->assertSame('set-1', $rows[0]['page']);
        $this->assertSame('stealth-cookie', $rows[0]['via']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $rows[0]['ip_hash']);
        $this->assertSame('Firefox/140.0 Mac OS X', $rows[1]['ua']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $rows[2]['ts']);

        $r = $this->send('GET', '/hq/answers.json?page=set-1', null, [], $this->stealth())->assertOk();
        $this->assertSame(3, $r->json('count'));
        $this->assertSame('edit', $r->json('answers.founder-letter.choice'));
        $this->assertSame('Ünïcode ok – Đ', $r->json('answers.founder-letter.note'));
        $this->assertSame('https://youtu.be/abc', $r->json('answers.yt-t01.note'));
        $this->assertSame(0, $this->send('GET', '/hq/answers.json?page=other', null, [], $this->stealth())->json('count'));
    }

    public function test_csrf_style_checks(): void
    {
        $ok = ['question_id' => 'q1', 'choice' => 'a'];
        $this->postAnswer($ok, ['X-Private-Answer' => '0'])->assertStatus(403);
        $this->postAnswer($ok, ['Origin' => 'https://evil.example'])->assertStatus(403);
        $this->postAnswer($ok, ['Sec-Fetch-Site' => 'cross-site'])->assertStatus(403);
        $this->postAnswer(http_build_query($ok), ['Content-Type' => 'application/x-www-form-urlencoded'])->assertStatus(403);
        $this->assertSame([], $this->lines());
        $this->postAnswer($ok, ['Origin' => ''])->assertOk(); // no Origin: the custom header + JSON already force a same-origin fetch
    }

    public function test_validation_and_limits(): void
    {
        foreach ([
            ['question_id' => 'Bad ID', 'choice' => 'a'],
            ['question_id' => '', 'choice' => 'a'],
            ['question_id' => str_repeat('a', 65), 'choice' => 'a'],
            ['question_id' => 'q1'],
            ['question_id' => 'q1', 'choice' => '  ', 'note' => ''],
            ['question_id' => 'q1', 'choice' => ['x']],
            ['question_id' => 'q1', 'choice' => str_repeat('c', 301)],
            ['question_id' => 'q1', 'note' => str_repeat('n', 8001)],
            ['answers' => []],
            ['answers' => array_fill(0, 81, ['question_id' => 'q1', 'choice' => 'a'])],
            ['answers' => ['x' => ['question_id' => 'q1', 'choice' => 'a']]],
        ] as $i => $body) {
            $this->postAnswer($body)->assertStatus(422);
        }
        $this->postAnswer('{not json', [])->assertStatus(422);
        $this->postAnswer(['question_id' => 'q1', 'note' => str_repeat('n', 70000)])->assertStatus(413);
        // one bad item rejects the whole batch (nothing half-written)
        $this->postAnswer(['answers' => [['question_id' => 'q1', 'choice' => 'a'], ['question_id' => 'BAD']]])->assertStatus(422)
            ->assertJsonPath('errors.0.index', 1);
        $this->assertSame([], $this->lines());
        $this->postAnswer(['question_id' => 'q1', 'note' => str_repeat('n', 8000)])->assertOk();
    }

    public function test_refuses_text_that_looks_like_key_material_but_accepts_public_addresses(): void
    {
        foreach ([
            str_repeat('ab', 32),
            '0x'.str_repeat('1f', 32),
            "-----BEGIN PRIVATE KEY-----\nMC4CAQ\n-----END PRIVATE KEY-----",
            str_repeat('5Kd3NBUAdUnhyzenEwVLy9pBKxSwXvE9FMPyR4UKZvpe', 2),
            '['.implode(',', range(1, 64)).']',
        ] as $secret) {
            $this->postAnswer(['question_id' => 'gate-allowlist', 'note' => 'mine: '.$secret])->assertStatus(422);
        }
        $this->assertSame([], $this->lines());
        $this->assertTrue(PrivatePageAnswerController::looksSecret(str_repeat('a1', 32)));
        $public = 'Flow 0x989eaeed9ce94cd2, Solana 7xKXtg2CW87d97TXJSDpbD5jBkheTqA83TZRuJosgAsU';
        $this->assertFalse(PrivatePageAnswerController::looksSecret($public));
        $this->postAnswer(['question_id' => 'gate-allowlist', 'note' => $public])->assertOk();
    }
}
