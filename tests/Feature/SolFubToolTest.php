<?php

namespace Tests\Feature;

use App\Models\SolFubDraft;
use App\Models\SolFubToolGrant;
use App\Support\SolFub;
use App\Support\SolFubTools;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Desiglicious grant integration for the Solana FUB studio (docs/SOLFUB-GRANTS.md): the draft owner mints / refreshes /
 * revokes a hashed expiring grant; every tool call needs FUB_TOOL_TOKEN + that grant, reaches one draft of the exact
 * wallet, follows SolDraftEditor's rules and never anything on chain. Requests mirror Desiglicious WebDraftClient.
 */
class SolFubToolTest extends TestCase
{
    private const HOST = 'solana.example.test';

    private const PROGRAM = '83hJbmm6erKXeBHMLk6XNDLnzFTfUzJW3KUUPkKAEXHz';

    private const OPERATOR = 'operator-token-0123456789abcdef0123456789';

    private const TOOL = 'tool-token-abcdef0123456789abcdef0123456789';

    private const SVG = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 3000 3000"><g id="hat"><path d="M100 100L2900 2900" stroke="#000" stroke-width="13"/></g></svg>';

    private string $sk;

    private string $wallet;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMix();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'cache.default' => 'array', 'session.driver' => 'array',
            'services.flow.network' => 'testnet', 'app.banner' => '', 'portal.privy.app_id' => '', 'fub.contract' => '']);
        // hermetic: the app throttle is Redis-backed; same limits, counted in the array cache
        $this->app['router']->aliasMiddleware('throttle', ThrottleRequests::class);
        DB::purge();
        (require base_path('database/migrations/2026_12_06_023402_create_sol_fub_tables.php'))->up();
        (require base_path('database/migrations/2026_12_06_120000_create_sol_fub_tool_grants_table.php'))->up();
        $this->newWallet();
    }

    private function newWallet(): void
    {
        $kp = sodium_crypto_sign_keypair();
        $this->sk = sodium_crypto_sign_secretkey($kp);
        $this->wallet = SolFub::b58encode(sodium_crypto_sign_publickey($kp));
    }

    private function on(array $extra = []): void
    {
        config($extra + ['solfub.enabled' => true, 'solfub.host' => self::HOST, 'solfub.cluster' => 'devnet', 'solfub.program_id' => self::PROGRAM,
            'solfub.rpc' => 'https://rpc.devnet.example.test', 'solfub.server_rpc' => '', 'solfub.operator_token' => self::OPERATOR, 'fub.tool_token' => self::TOOL]);
        Route::setRoutes(new RouteCollection);
        Route::middleware('web')->group(base_path('routes/web.php'));
        Route::getRoutes()->refreshNameLookups();
    }

    private function url(string $path, string $host = self::HOST): string
    {
        return 'http://'.$host.'/'.ltrim($path, '/');
    }

    private function signIn(): void
    {
        $this->app['session']->flush();
        $c = $this->postJson($this->url('api/solfub/auth/challenge'), ['address' => $this->wallet])->assertOk()->json();
        $sig = SolFub::b58encode(sodium_crypto_sign_detached($c['message'], $this->sk));
        $this->postJson($this->url('api/solfub/auth/verify'), ['address' => $this->wallet, 'signature' => $sig])->assertOk();
        $this->withCredentials(); // JSON test requests send cookies only with credentials
        $this->withCookie(config('session.cookie'), $this->app['session']->getId());
    }

    private function draft(string $name = 'Orbit Pets'): int
    {
        return $this->postJson($this->url('api/solfub/drafts'), ['name' => $name])->assertCreated()->json('id');
    }

    private function mint(int $draftId): string
    {
        $r = $this->postJson($this->url('api/solfub/tool-grant/'.$draftId))->assertCreated();
        $r->assertHeader('Cache-Control', 'no-store, private')->assertHeader('Referrer-Policy', 'no-referrer');

        return $r->json('grant');
    }

    /** One WebDraftClient call: bearer FUB_TOOL_TOKEN + X-Fub-Grant, JSON. */
    private function tool(string $method, string $path, ?string $grant, array $data = [], ?string $token = self::TOOL): TestResponse
    {
        $headers = array_filter(['Authorization' => $token !== null ? 'Bearer '.$token : null, 'X-Fub-Grant' => $grant, 'User-Agent' => 'Desiglicious/1.0']);

        return $this->json($method, $this->url('api/solfub-tools/'.ltrim($path, '/')), $data, $headers);
    }

    // ------------------------------------------------------------------------------------------------- switch

    public function test_routes_exist_only_on_devnet_on_the_host_with_a_distinct_tool_token(): void
    {
        $this->on(['solfub.enabled' => false]);
        $this->getJson($this->url('api/solfub-tools/grant'))->assertNotFound();

        $this->on(['fub.tool_token' => '']);
        $this->getJson($this->url('api/solfub-tools/grant'))->assertNotFound();
        $this->postJson($this->url('api/solfub/tool-grant/1'))->assertNotFound();

        $this->on(['fub.tool_token' => 'short']);
        $this->getJson($this->url('api/solfub-tools/grant'))->assertNotFound();

        $this->on(['fub.tool_token' => self::OPERATOR]); // the operator token can never double as the tool token
        $this->assertFalse(SolFubTools::enabled());
        $this->getJson($this->url('api/solfub-tools/grant'), ['Authorization' => 'Bearer '.self::OPERATOR])->assertNotFound();

        $this->on(['solfub.cluster' => 'localnet']);
        $this->getJson($this->url('api/solfub-tools/grant'))->assertNotFound();

        $this->on();
        $this->assertTrue(SolFubTools::enabled());
        $this->getJson($this->url('api/solfub-tools/grant', 'testnet.example.test'))->assertNotFound(); // other hosts: nothing
        $this->getJson($this->url('api/solfub-tools/grant'))->assertUnauthorized();
    }

    // ------------------------------------------------------------------------------------------------- owner session

    public function test_only_the_signed_in_owner_mints_and_only_a_hash_is_stored(): void
    {
        $this->on();
        $this->postJson($this->url('api/solfub/tool-grant/1'))->assertUnauthorized();
        $this->signIn();
        $id = $this->draft();
        $r = $this->postJson($this->url('api/solfub/tool-grant/'.$id))->assertCreated()
            ->assertJson(['draftId' => $id, 'address' => $this->wallet, 'toolUrl' => 'https://'.self::HOST.'/api/solfub-tools', 'ttl' => 43200]);
        $grant = $r->json('grant');
        $this->assertMatchesRegularExpression(SolFubTools::GRANT_PATTERN, $grant);
        $this->assertEqualsWithDelta(time() + 43200, $r->json('expires'), 5);
        $row = SolFubToolGrant::sole();
        $this->assertSame(hash('sha256', $grant), $row->token_hash);
        $this->assertSame($this->wallet, $row->owner);
        $this->assertStringNotContainsString($grant, json_encode(DB::table('sol_fub_tool_grants')->get()));

        $status = $this->getJson($this->url('api/solfub/tool-grant/'.$id))->assertOk()->assertJson(['draftId' => $id, 'active' => true]);
        $this->assertStringNotContainsString($grant, $status->getContent());
        $this->assertStringNotContainsString($row->token_hash, $status->getContent());

        // another wallet: the draft does not exist for it
        $this->newWallet();
        $this->signIn();
        $this->postJson($this->url('api/solfub/tool-grant/'.$id))->assertNotFound();
        $this->getJson($this->url('api/solfub/tool-grant/'.$id))->assertNotFound();
        $this->deleteJson($this->url('api/solfub/tool-grant/'.$id))->assertNotFound();
        $this->postJson($this->url('api/solfub/tool-grant/'.$id.'/refresh'))->assertNotFound();
        $this->tool('GET', 'grant', $grant)->assertOk(); // the owner's grant is untouched
    }

    // ------------------------------------------------------------------------------------------------- dual credential

    public function test_every_tool_route_needs_the_token_and_the_grant(): void
    {
        $this->on();
        $this->signIn();
        $id = $this->draft();
        $grant = $this->mint($id);
        $routes = [['GET', 'grant'], ['GET', 'draft'], ['PATCH', 'draft'], ['POST', 'validate-svg'], ['POST', 'layers'], ['POST', 'layers/reorder'],
            ['PATCH', 'layers/bg'], ['DELETE', 'layers/bg'], ['POST', 'items'], ['GET', 'items/1/svg'], ['PUT', 'items/1/svg'], ['PATCH', 'items/1'], ['DELETE', 'items/1']];
        $registered = collect(Route::getRoutes()->getRoutes())->filter(fn ($r) => str_starts_with($r->uri(), 'api/solfub-tools'))->count();
        $this->assertSame(count($routes), $registered);
        foreach ($routes as [$m, $p]) {
            $this->tool($m, $p, $grant, [], null)->assertUnauthorized();                // grant alone (the signed-in session too)
            $this->tool($m, $p, $grant, [], 'wrong-'.self::TOOL)->assertUnauthorized();  // bad token
            $this->tool($m, $p, $grant, [], self::OPERATOR)->assertUnauthorized();       // the operator token is not a tool token
            $this->tool($m, $p, null)->assertForbidden();                                // token alone
            $this->tool($m, $p, strtoupper($grant))->assertForbidden();                  // grants are exact
            $this->tool($m, $p, 'sfg1_'.str_repeat('A', 43))->assertForbidden();         // guessed
        }
        $this->assertSame('solana', $this->tool('GET', 'grant', $grant)->assertOk()->json('chain'));
    }

    // ------------------------------------------------------------------------------------------------- WebDraftClient API

    public function test_the_desiglicious_client_edits_its_one_draft_with_the_studio_rules(): void
    {
        $this->on();
        $this->signIn();
        $id = $this->draft();
        $grant = $this->mint($id);
        $this->flushSession();
        $this->withCookie(config('session.cookie'), 'none'); // server-to-server: no wallet session at all

        $g = $this->tool('GET', 'grant', $grant)->assertOk()->json();
        $this->assertSame($this->wallet, $g['address']); // Desiglicious compares Solana addresses exactly
        $this->assertSame($id, $g['draftId']);
        $this->assertIsInt($g['expires']);
        $this->assertSame('sketch', $g['status']);

        $d = $this->tool('GET', 'draft', $grant)->assertOk()->assertHeader('Cache-Control', 'no-store, private')->json('draft');
        $this->assertSame($id, $d['id']);
        $this->assertArrayNotHasKey('operatorDoc', $d);
        $this->assertArrayNotHasKey('log', $d);

        $this->tool('POST', 'validate-svg', $grant, ['svg' => self::SVG, 'large' => false])->assertOk()->assertJson(['ok' => true]);
        $this->tool('POST', 'validate-svg', $grant, ['svg' => '<svg xmlns="http://www.w3.org/2000/svg"><script>x</script></svg>'])->assertOk()->assertJson(['ok' => false]);

        $this->tool('PATCH', 'draft', $grant, ['name' => 'Moon Pets', 'royalty_bps' => 500, 'license' => 'cc0'])->assertOk()
            ->assertJsonPath('draft.name', 'Moon Pets')->assertJsonPath('draft.settings.royalty_bps', 500);
        $this->tool('PATCH', 'draft', $grant, ['royalty_bps' => 1001])->assertStatus(422);

        $this->tool('POST', 'layers', $grant, ['name' => 'Background', 'required' => true])->assertOk()->assertJson(['layer' => 'background']);
        $this->tool('POST', 'layers', $grant, ['name' => 'Critter', 'required' => true])->assertOk()->assertJson(['layer' => 'critter']);
        $this->tool('POST', 'layers', $grant, ['name' => 'Hat', 'required' => false])->assertOk();
        $this->tool('PATCH', 'layers/hat', $grant, ['name' => 'Hats'])->assertOk()->assertJsonPath('draft.layers.2.name', 'Hats');

        // moveLayer(key, position) and reorderLayers(keys)
        $r = $this->tool('POST', 'layers/reorder', $grant, ['key' => 'hat', 'position' => 0])->assertOk();
        $this->assertSame(['hat', 'background', 'critter'], array_column($r->json('draft.layers'), 'key'));
        $r = $this->tool('POST', 'layers/reorder', $grant, ['keys' => ['background', 'critter', 'hat']])->assertOk();
        $this->assertSame(['background', 'critter', 'hat'], array_column($r->json('draft.layers'), 'key'));
        $this->tool('POST', 'layers/reorder', $grant, ['keys' => ['background']])->assertStatus(422);
        $this->tool('POST', 'layers/reorder', $grant, ['key' => 'nope', 'position' => 0])->assertStatus(422);

        // addItem as AddItem.php sends it: price is a float ĐUST amount
        $r = $this->tool('POST', 'items', $grant, ['layer' => 'critter', 'name' => 'Cat', 'description' => 'A cat.', 'rarity' => 'rare', 'price' => 5.0, 'max_mint' => 0, 'svg' => self::SVG])->assertOk();
        $item = $r->json('item');
        $this->assertIsInt($item);
        $this->assertTrue($r->json('report.ok'));
        $this->assertSame(5, $r->json('draft.items.0.price'));
        $this->tool('POST', 'items', $grant, ['layer' => 'critter', 'name' => 'Free', 'price' => 0, 'svg' => self::SVG])->assertStatus(422);
        $this->tool('POST', 'items', $grant, ['layer' => 'critter', 'name' => 'Half', 'price' => 1.5, 'svg' => self::SVG])->assertStatus(422);
        $this->tool('POST', 'items', $grant, ['layer' => 'nope', 'name' => 'X', 'price' => 1, 'svg' => self::SVG])->assertStatus(422);
        $this->tool('POST', 'items', $grant, ['layer' => 'critter', 'name' => 'A<b', 'price' => 1, 'svg' => self::SVG])->assertStatus(422);
        $this->tool('POST', 'items', $grant, ['layer' => 'critter', 'name' => 'Evil', 'price' => 1, 'svg' => '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'])->assertStatus(422);

        $svg = $this->tool('GET', 'items/'.$item.'/svg', $grant)->assertOk()->json();
        $this->assertSame($item, $svg['id']);
        $this->assertStringStartsWith('<g id="s'.$item.'-root"', $svg['svg']);

        $this->tool('PATCH', 'items/'.$item, $grant, ['name' => 'Big Cat', 'price' => 7, 'layer' => 'background'])->assertOk()
            ->assertJsonPath('draft.items.0.name', 'Big Cat')->assertJsonPath('draft.items.0.layer', 'background');
        $this->tool('PUT', 'items/'.$item.'/svg', $grant, ['svg' => str_replace('#000', '#123456', self::SVG)])->assertOk()->assertJsonPath('report.ok', true);

        // destructive calls only with confirm=1 (sent after the user's Confirm click)
        $this->tool('DELETE', 'items/'.$item, $grant)->assertStatus(422);
        $this->tool('DELETE', 'items/'.$item.'?confirm=1', $grant)->assertOk()->assertJsonCount(0, 'draft.items');
        $this->tool('POST', 'items', $grant, ['layer' => 'hat', 'name' => 'Cap', 'price' => 2, 'svg' => self::SVG])->assertOk();
        $this->tool('DELETE', 'layers/hat', $grant)->assertStatus(422);
        $this->tool('DELETE', 'layers/hat?confirm=1', $grant)->assertOk()->assertJsonCount(2, 'draft.layers');
        $this->tool('DELETE', 'layers/nope?confirm=1', $grant)->assertNotFound();
        $this->tool('GET', 'items/999999/svg', $grant)->assertNotFound();
        $this->assertNotNull(SolFubToolGrant::sole()->last_used_at);
    }

    // ------------------------------------------------------------------------------------------------- scope

    public function test_a_grant_reaches_one_draft_of_the_exact_wallet_and_nothing_on_chain(): void
    {
        $this->on();
        $this->signIn();
        $a = $this->draft('Draft A');
        $b = $this->draft('Draft B');
        $this->postJson($this->url('api/solfub/drafts/'.$b.'/layers'), ['name' => 'Bg'])->assertCreated();
        $bItem = $this->postJson($this->url('api/solfub/drafts/'.$b.'/items'), ['layer' => 'bg', 'name' => 'Sky', 'price' => 5, 'svg' => self::SVG])->assertCreated()->json('draft.items.0.id');
        $grant = $this->mint($a);

        // draft B's item is not reachable with A's grant
        $this->tool('GET', 'items/'.$bItem.'/svg', $grant)->assertNotFound();
        $this->tool('PATCH', 'items/'.$bItem, $grant, ['name' => 'Mine'])->assertNotFound();
        $this->tool('DELETE', 'items/'.$bItem.'?confirm=1', $grant)->assertNotFound();
        $this->tool('POST', 'items', $grant, ['layer' => 'bg', 'name' => 'X', 'price' => 1, 'svg' => self::SVG])->assertStatus(422); // B's layer
        $this->assertSame('Sky', SolFubDraft::find($b)->items()->first()->name);

        // no chain step exists on the tool API
        foreach (['commit', 'sync', 'publish', 'published', 'additions', 'mint', 'drafts', 'drafts/'.$b, 'operator/pending'] as $p) {
            $this->assertContains($this->tool('POST', $p, $grant)->status(), [404, 405], $p);
        }

        // on chain: read only
        SolFubDraft::whereKey($a)->update(['status' => 'committed', 'fub_address' => self::PROGRAM, 'sync_state' => 'idle']);
        $this->tool('GET', 'draft', $grant)->assertOk()->assertJsonPath('draft.status', 'committed');
        $this->tool('POST', 'layers', $grant, ['name' => 'Late'])->assertStatus(409);
        $this->tool('PATCH', 'draft', $grant, ['name' => 'Renamed'])->assertStatus(409);
        $this->assertSame('idle', SolFubDraft::find($a)->sync_state); // the operator was never asked for anything
        $this->assertSame('Draft A', SolFubDraft::find($a)->name);

        // exact-case wallet: a grant minted by a different-case address is dead
        SolFubDraft::whereKey($a)->update(['status' => 'sketch']);
        $this->tool('GET', 'grant', $grant)->assertOk();
        $swapped = strtr($this->wallet, 'abcdefghijkmnopqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ', 'ABCDEFGHJKMNPQRSTUVWXYZabcdefghjkmnpqrstuvwxyz');
        SolFubToolGrant::query()->update(['owner' => $swapped]);
        $this->tool('GET', 'grant', $grant)->assertForbidden();
        SolFubToolGrant::query()->update(['owner' => $this->wallet]);
        $this->tool('GET', 'grant', $grant)->assertOk();

        // an abandoned draft kills its grant
        SolFubDraft::whereKey($a)->update(['status' => 'abandoned']);
        $this->tool('GET', 'draft', $grant)->assertForbidden();
    }

    // ------------------------------------------------------------------------------------------------- lifecycle

    public function test_revoke_refresh_and_expiry(): void
    {
        $this->on();
        $this->signIn();
        $id = $this->draft();
        $this->postJson($this->url('api/solfub/tool-grant/'.$id.'/refresh'))->assertNotFound(); // nothing to refresh yet
        $first = $this->mint($id);
        $second = $this->mint($id); // a new grant replaces the old one
        $this->tool('GET', 'grant', $first)->assertForbidden();
        $this->tool('GET', 'grant', $second)->assertOk();

        $r = $this->postJson($this->url('api/solfub/tool-grant/'.$id.'/refresh'))->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $third = $r->json('grant');
        $this->assertNotSame($second, $third);
        $this->tool('GET', 'grant', $second)->assertForbidden();
        $this->tool('GET', 'grant', $third)->assertOk();

        $this->deleteJson($this->url('api/solfub/tool-grant/'.$id))->assertOk()->assertJson(['revoked' => 1, 'active' => false]);
        $this->tool('GET', 'grant', $third)->assertForbidden();
        $this->postJson($this->url('api/solfub/tool-grant/'.$id.'/refresh'))->assertNotFound(); // revoked: create a new one

        $fourth = $this->mint($id);
        $this->travel(12 * 3600 + 1)->seconds();
        $this->signIn(); // the wallet session may have lapsed too
        $this->tool('GET', 'grant', $fourth)->assertForbidden();
        $this->getJson($this->url('api/solfub/tool-grant/'.$id))->assertJson(['active' => false]);
        $fifth = $this->postJson($this->url('api/solfub/tool-grant/'.$id.'/refresh'))->assertOk()->json('grant'); // expired, not revoked: refreshable
        $this->tool('GET', 'grant', $fifth)->assertOk();
    }

    // ------------------------------------------------------------------------------------------------- browser handoff

    public function test_handoff_partial_uses_a_fragment_and_never_holds_a_secret(): void
    {
        $html = view('solfub.partials.tool-grant', ['draftExpr' => 'd && d.id', 'desigliciousUrl' => 'https://desiglicious.example/solana'])->render();
        $this->assertStringContainsString("'#' + frag", $html);
        $this->assertStringContainsString("'noopener,noreferrer'", $html);
        $this->assertStringContainsString("referrerPolicy: 'no-referrer'", $html);
        $this->assertStringContainsString('https:\/\/desiglicious.example\/solana', $html);
        $this->assertStringNotContainsString('console.', $html);
        $this->assertStringNotContainsString('?fub_grant', $html);
        $this->assertDoesNotMatchRegularExpression('/sfg1_[A-Za-z0-9_-]{43}/', $html);

        foreach (['http://desiglicious.example', 'javascript:alert(1)', 'https://x.example/?a=1', 'https://x.example/#a'] as $bad) {
            $html = view('solfub.partials.tool-grant', ['draftExpr' => 'null', 'desigliciousUrl' => $bad])->render();
            $this->assertStringContainsString('solfubToolGrant(() => (null), \'\')', $html, $bad);
        }
    }
}
