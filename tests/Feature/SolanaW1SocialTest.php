<?php

namespace Tests\Feature;

use App\Chain\Solana\Reader;
use App\Http\Middleware\ThrottleRequestsPerRoute;
use App\Services\Render\Rasterizer;
use Atymic\Twitter\Facade\Twitter;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\TestCase;

/**
 * W1 slice 5 (docs/SOLANA-SITE.md §Twitter, §Meme maker): the Twitter/X profile picture from a Flovatar on Solana
 * (ownership = a fresh chain read; Solana face rasterized to PNG) and the meme maker on the Solana host (site wallet
 * instead of FCL; the Flow host page unchanged).
 */
class SolanaW1SocialTest extends TestCase
{
    private const SOL = 'solana.example.test';

    private const SOL_URL = 'http://'.self::SOL;

    private const OWNER = 'F2XD8qRCD7eEwqU5du6184hPdCCycuE4BD9dSrbwt3Ht';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMix();
        config([
            'database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:',
            'session.driver' => 'array', 'cache.default' => 'array', 'headless.enabled' => false, 'app.banner' => '',
            'services.flow.network' => 'testnet', 'render.legacy_fallback' => false,
            'portal.enabled' => false, 'portal.host' => '', 'portal.privy.app_id' => '',
            'solana_site.hosts' => [self::SOL], 'solana_site.url' => '', 'solana_site.flow_url' => '', 'solana_site.force_v2' => true,
            'solana_site.noindex' => true, 'solana_site.home_v2' => true, 'solana_site.flow_pill' => false,
            'solana_nav.welcome' => false, 'solana_islands.enabled' => false, 'solfub.enabled' => false, 'solana_market.enabled' => false,
            'solana_chain.rpc_url' => 'https://rpc.example.test/?api-key=secret', 'solana_chain.helius_key_file' => '',
            'solana_chain.flovatar_program' => '5x55XNDyeCaLyjyU8Snb3Amk5m8go6dEewsi7K5Roi5K',
            'stealth.features' => ['passkey' => null, 'dust_market' => null, 'quests' => null, 'swap' => null, 'terrakit' => null,
                'islands' => null, 'fub' => null, 'rewind' => null, 'site_v2' => null],
            'flovatar.dustSwap.enabled' => false, 'terrakit.check_enabled' => false,
        ]);
        DB::purge();
        Cache::flush();
        $this->withoutMiddleware(ThrottleRequestsPerRoute::class);
        Schema::create('flovatars', function (Blueprint $t) {
            $t->increments('id');
            $t->unsignedBigInteger('flow_id')->nullable();
            $t->string('flow_address')->nullable();
            $t->longText('svg')->nullable();
            $t->timestamps();
        });
        foreach (['meme_templates', 'memes'] as $table) {
            Schema::create($table, function (Blueprint $t) {
                $t->increments('id');
                $t->string('name')->nullable();
                $t->string('image')->nullable();
                $t->integer('position')->default(0);
                $t->timestamps();
            });
        }
        DB::table('flovatars')->insert(['flow_id' => 12, 'flow_address' => '0x0000000000000001', 'svg' => '<g id="face"><circle r="5"/></g>']);
        (require base_path('database/migrations/2026_12_07_200001_create_sol_chain_tables.php'))->up();
    }

    private function loadRoutes(): void
    {
        config(['solana_chain.enabled' => true]);
        Route::setRoutes(new RouteCollection);
        Route::middleware('web')->group(base_path('routes/web.php'));
        Route::getRoutes()->refreshNameLookups();
    }

    private function fakeTwitter(): object
    {
        $fake = new class
        {
            public array $posted = [];

            public function getRequestToken($cb)
            {
                return ['oauth_token' => 't', 'oauth_token_secret' => 's'];
            }

            public function getAuthenticateUrl($token)
            {
                return 'https://api.twitter.example/authenticate?oauth_token='.$token;
            }

            public function postProfileImage(array $p)
            {
                $this->posted[] = $p;
            }
        };
        Twitter::swap($fake);

        return $fake;
    }

    private function reader(?array $item): void
    {
        $m = Mockery::mock(Reader::class);
        $m->shouldReceive('item')->with('flovatar', '12', true)->andReturn($item);
        $this->app->instance(Reader::class, $m);
    }

    public function test_twitter_route_starts_the_twitter_login_without_a_session(): void
    {
        $this->loadRoutes();
        $this->fakeTwitter();
        $this->get(self::SOL_URL.'/flovatars/12/'.self::OWNER.'/twitter')->assertRedirect('https://api.twitter.example/authenticate?oauth_token=t');
        $this->assertSame(self::SOL_URL.'/flovatars/12/'.self::OWNER.'/twitter', session('twitter_redirect'));
    }

    public function test_twitter_profile_picture_needs_the_current_solana_owner(): void
    {
        $this->loadRoutes();
        $png = "\x89PNG fake";
        $r = Mockery::mock(Rasterizer::class);
        $r->shouldReceive('png')->andReturnUsing(function (string $svg, int $w, int $h) use ($png) {
            $this->assertStringContainsString('<circle', $svg, 'the Flovatar face');
            $this->assertSame([400, 400], [$w, $h]);

            return $png;
        });
        $this->app->instance(Rasterizer::class, $r);

        // someone else owns it now (index may be stale; the chain read decides)
        $this->reader(['owner' => 'CfxpWGoF8egmRM4NMs4TsuCuxe42vmzP1nQVoXUzbdcB', 'slots' => []]);
        $tw = $this->fakeTwitter();
        $this->withSession(['oauth_request_token' => 'x'])->get(self::SOL_URL.'/flovatars/12/'.self::OWNER.'/twitter')->assertNotFound();

        // not on Solana
        $this->reader(null);
        $this->withSession(['oauth_request_token' => 'x'])->get(self::SOL_URL.'/flovatars/12/'.self::OWNER.'/twitter')->assertNotFound();

        // the owner: the PNG goes to Twitter, back to the Solana item page
        $this->assertSame([], $tw->posted, 'nothing posted for a non-owner');
        $this->reader(['owner' => self::OWNER, 'slots' => []]);
        $this->withSession(['oauth_request_token' => 'x'])->get(self::SOL_URL.'/flovatars/12/'.self::OWNER.'/twitter')->assertRedirect('/flovatars/12');
        $this->assertSame([['image' => base64_encode($png)]], $tw->posted);
    }

    public function test_flow_twitter_route_is_unchanged(): void
    {
        $this->loadRoutes();
        $flow = Route::getRoutes()->match(\Illuminate\Http\Request::create('http://flow.example.test/flovatars/12/0x0000000000000001/twitter'));
        $this->assertSame('twitter.profile', $flow->getName());
        $sol = Route::getRoutes()->match(\Illuminate\Http\Request::create(self::SOL_URL.'/flovatars/12/'.self::OWNER.'/twitter'));
        $this->assertSame('sol.twitter.profile', $sol->getName());
        $this->get('http://flow.example.test/flovatars/12/'.self::OWNER.'/twitter')->assertNotFound();
    }

    public function test_meme_maker_on_the_solana_host_uses_the_site_wallet(): void
    {
        $this->loadRoutes();
        $sol = $this->get(self::SOL_URL.'/meme-maker')->assertOk()->getContent();
        $this->assertStringContainsString('data-sol-meme="connect"', $sol);
        $this->assertStringContainsString("/sol/api/wallet/", $sol);
        $this->assertStringNotContainsString('fcl.signUp()', $sol);

        $flow = $this->get('http://flow.example.test/meme-maker')->assertOk()->getContent();
        $this->assertStringNotContainsString('data-sol-meme', $flow);
        $this->assertStringNotContainsString('/sol/api/wallet/', $flow);
        $this->assertStringContainsString('fcl.signUp()', $flow);
    }
}
