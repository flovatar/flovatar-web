<?php

namespace Tests\Feature;

use App\Http\Middleware\ThrottleRequestsPerRoute;
use App\Models\Flovatar;
use App\Support\PortalLocks;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Items that crossed through the Portal (App\Support\PortalLocks, behind SOLANA_POINTERS): item pages of lock-owned items
 * show the "crossed to the other side" panel + Solana link and no Flow ĐUST drip, the lock's collection gets the
 * "Crossed through the Portal" header, showroom cards get the "On Solana" badge, crossed items never list for sale.
 * Switch off = none of it. In-memory SQLite.
 */
class PortalLocksTest extends TestCase
{
    private const LOCK = '0x3faaefee0a8ab9b0';
    private const LOCK2 = '0xdbcd56331b70b96f';
    private const USER = '0x2538515561c0c431';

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
            'solana_site.hosts' => [],
            'solana_site.url' => '',
            'solana_site.flow_pill' => false,
            'solana_site.flow_crosslinks' => false,
            'solana_pointers.enabled' => false,
            'solana_pointers.url' => 'https://solana.flovatar.com',
            'solana_pointers.portal_url' => 'https://solana.flovatar.com/portal',
            'solana_pointers.lock_addresses' => null,
            'stealth.features.site_v2' => null,
        ]);
        DB::purge();
        $this->withoutMiddleware(ThrottleRequestsPerRoute::class);
        $this->schema();
        $this->seedRows();
        // MySQL functions the item pages' sales charts use
        DB::connection()->getPdo()->sqliteCreateFunction('DATE_FORMAT', fn ($d, $f) => substr((string) $d, 0, 10), 2);
    }

    private function on(): void
    {
        config(['solana_pointers.enabled' => true]);
    }

    private function schema(): void
    {
        $nft = function (Blueprint $t) {
            $t->increments('id');
            $t->string('name')->nullable();
            $t->string('series')->nullable();
            $t->longText('svg')->nullable();
            $t->unsignedBigInteger('flow_id')->nullable();
            $t->string('flow_address')->nullable();
            $t->json('flow_metadata')->nullable();
            $t->integer('rare_count')->default(0);
            $t->integer('epic_count')->default(0);
            $t->integer('legendary_count')->default(0);
            $t->string('rarity')->nullable();
            $t->integer('mint')->default(0);
            $t->integer('dust_series_id')->default(1);
            $t->float('rarity_score')->nullable();
            $t->timestamps();
        };
        foreach (['flovatars', 'flobots', 'dust_collectibles'] as $table) {
            Schema::create($table, $nft);
        }
        foreach (['flovatar_templates', 'flobot_templates', 'dust_collectible_templates', 'dust_templates'] as $table) {
            Schema::create($table, function (Blueprint $t) {
                $t->increments('id');
                foreach (['name', 'category', 'color', 'series', 'rarity', 'description', 'flow_address'] as $c) {
                    $t->string($c)->nullable();
                }
                $t->longText('svg')->nullable();
                $t->integer('max_mintable')->default(0);
                $t->integer('burned')->default(0);
                $t->integer('dust_series_id')->default(1);
                $t->unsignedBigInteger('flow_id')->nullable();
                $t->json('flow_metadata')->nullable();
                $t->timestamps();
            });
        }
        Schema::create('flovatar_components', function (Blueprint $t) {
            $t->increments('id');
            $t->integer('flovatar_template_id')->nullable();
            $t->unsignedBigInteger('flow_id')->nullable();
            $t->string('flow_address')->nullable();
            $t->json('flow_metadata')->nullable();
            $t->integer('mint')->default(0);
            $t->boolean('destroyed')->default(false);
            $t->boolean('packed')->default(false);
            $t->timestamps();
        });
        Schema::create('sale_offers', function (Blueprint $t) {
            $t->increments('id');
            $t->integer('item_id');
            $t->string('item_type');
            $t->unsignedBigInteger('flow_id')->nullable();
            $t->string('flow_address')->nullable();
            $t->json('flow_metadata')->nullable();
            $t->decimal('price', 12, 2)->default(0);
            $t->boolean('is_completed')->default(false);
            $t->boolean('is_dapper')->default(false);
            $t->string('listing_id')->nullable();
            $t->string('currency', 16)->nullable();
            $t->timestamp('expires_at')->nullable();
            $t->timestamps();
        });
        Schema::create('sales', function (Blueprint $t) {
            $t->increments('id');
            $t->integer('item_id');
            $t->string('item_type');
            $t->decimal('price', 12, 2)->default(0);
            $t->string('transaction_id')->nullable();
            $t->timestamp('completed_at')->nullable();
            $t->string('flow_buyer_address')->nullable();
            $t->string('flow_seller_address')->nullable();
            $t->boolean('is_dapper')->default(false);
            $t->string('currency', 16)->nullable();
            $t->timestamps();
        });
        Schema::create('flagged_items', function (Blueprint $t) {
            $t->increments('id');
            $t->string('item_type');
            $t->unsignedBigInteger('flow_id');
            $t->string('reason')->nullable();
            $t->timestamps();
        });
        Schema::create('packs', function (Blueprint $t) {
            $t->increments('id');
            $t->unsignedBigInteger('flow_id')->nullable();
            $t->integer('series')->nullable();
            $t->string('name')->nullable();
            $t->string('flow_address')->nullable();
            $t->json('flow_metadata')->nullable();
            $t->boolean('opened')->default(false);
            $t->timestamps();
        });
    }

    private function seedRows(): void
    {
        $at = '2026-12-01 00:00:00';
        $row = fn (int $id, string $owner) => ['flow_id' => $id, 'flow_address' => $owner, 'name' => null, 'created_at' => $at, 'updated_at' => $at];
        DB::table('flovatars')->insert([$row(2, self::LOCK), $row(1, self::LOCK2), $row(5, self::USER)]);
        DB::table('flobots')->insert([$row(1, self::LOCK2), $row(7, self::USER)]);
        DB::table('dust_collectibles')->insert([$row(1, self::LOCK2), $row(9, self::USER)]);
        DB::table('flovatar_templates')->insert([
            ['id' => 1, 'name' => 'Zorro Mask', 'category' => 'eyeglasses', 'flow_id' => 11, 'created_at' => $at, 'updated_at' => $at],
            ['id' => 2, 'name' => 'Asteroid', 'category' => 'land', 'flow_id' => 12, 'created_at' => $at, 'updated_at' => $at],
        ]);
        DB::table('flovatar_components')->insert([
            ['flovatar_template_id' => 1, 'flow_id' => 26, 'flow_address' => self::LOCK, 'created_at' => $at, 'updated_at' => $at],
            ['flovatar_template_id' => 2, 'flow_id' => 182, 'flow_address' => self::LOCK2, 'created_at' => $at, 'updated_at' => $at],
            ['flovatar_template_id' => 1, 'flow_id' => 300, 'flow_address' => self::USER, 'created_at' => $at, 'updated_at' => $at],
        ]);
        // a stale offer on a crossed Flobit + a real one on a normal Flobit
        DB::table('sale_offers')->insert([
            ['item_id' => 1, 'item_type' => \App\Models\FlovatarComponent::class, 'flow_id' => 26, 'flow_address' => self::USER, 'price' => 5, 'created_at' => $at, 'updated_at' => $at],
            ['item_id' => 3, 'item_type' => \App\Models\FlovatarComponent::class, 'flow_id' => 300, 'flow_address' => self::USER, 'price' => 7, 'created_at' => $at, 'updated_at' => $at],
        ]);
    }

    /** Item pages + the lock collection + showrooms. */
    private function pages(): array
    {
        return [
            'flovatar-crossed' => '/flovatars/2/'.self::LOCK,
            'flovatar-crossed-lock2' => '/flovatars/1/'.self::LOCK2,
            'flovatar-normal' => '/flovatars/5/'.self::USER,
            'flobit-crossed' => '/components/26/'.self::LOCK,
            'terrakit-crossed' => '/components/182/'.self::LOCK2,
            'flobit-normal' => '/components/300/'.self::USER,
            'flobot-crossed' => '/flobots/1/'.self::LOCK2,
            'flobot-normal' => '/flobots/7/'.self::USER,
            'collectible-crossed' => '/collectibles/1/'.self::LOCK2,
            'collectible-normal' => '/collectibles/9/'.self::USER,
            'collection-lock' => '/collection/'.self::LOCK,
            'collection-normal' => '/collection/'.self::USER,
            'showroom' => '/showroom',
            'showroom-flobot' => '/showroom/flobot',
            'showroom-collectible' => '/showroom/dust-collectible',
        ];
    }

    public function test_lock_addresses_per_network_and_env(): void
    {
        $this->assertSame([self::LOCK, self::LOCK2], PortalLocks::addresses());
        config(['services.flow.network' => 'mainnet']);
        $this->assertSame(['0x0e9a3299e5ab890d'], PortalLocks::addresses());
        config(['solana_pointers.lock_addresses' => ' 0xAAAAAAAAAAAAAAAA, junk,0x0e9a3299e5ab890d ']);
        $this->assertSame(['0xaaaaaaaaaaaaaaaa', '0x0e9a3299e5ab890d'], PortalLocks::addresses());
        $this->assertStringContainsString("'lock_addresses' => env('PORTAL_LOCK_ADDRESSES')", file_get_contents(base_path('config/solana_pointers.php')));
    }

    public function test_switch_off_shows_nothing(): void
    {
        $this->assertFalse(PortalLocks::enabled());
        $this->assertNull(PortalLocks::crossed('flovatar', 2));
        foreach ($this->pages() as $name => $path) {
            $html = $this->get($path)->assertOk()->getContent();
            foreach (['xc-', 'crossed to the other side', 'The Portal (locked)', 'portalLocks', 'On Solana'] as $needle) {
                $this->assertStringNotContainsString($needle, $html, $name.': '.$needle);
            }
        }
        // the stale offer of the crossed Flobit is still listed (unchanged behaviour)
        $this->assertCount(2, $this->getJson('/search?nosvg=1')->assertOk()->json('data'));
    }

    public function test_crossed_flovatar_page(): void
    {
        $this->on();
        $html = $this->get('/flovatars/2/'.self::LOCK)->assertOk()->getContent();
        $this->assertStringContainsString('This Flovatar crossed to the other side', $html);
        $this->assertStringContainsString('href="https://solana.flovatar.com/flovatars/2" data-crossed-link', $html);
        $this->assertStringContainsString('View it on Solana', $html);
        $this->assertStringContainsString('Earns ĐUST on the other side', $html);
        $this->assertStringNotContainsString('Daily ÐUST', $html);
        $this->assertStringNotContainsString('claimDust()', $html);
        $this->assertStringNotContainsString('claimAirdrop()', $html);
        $this->assertStringContainsString('>The Portal (locked)</a>', $html);
        $this->assertStringContainsString('title="'.self::LOCK.'"', $html);
        $this->assertStringContainsString('x-data="Object.assign(flovatarData(', $html);
        $this->assertStringContainsString('{isOwned() { return false; } })"', $html);
        $this->assertStringNotContainsString('x-text="ownerAddressName()"', $html);

        // LOCK2 holds crossed items too
        $html = $this->get('/flovatars/1/'.self::LOCK2)->assertOk()->getContent();
        $this->assertStringContainsString('href="https://solana.flovatar.com/flovatars/1" data-crossed-link', $html);
    }

    public function test_normal_items_unchanged_with_switch_on(): void
    {
        $this->on();
        foreach (['flovatar-normal', 'flobit-normal', 'flobot-normal', 'collectible-normal', 'collection-normal'] as $name) {
            $html = $this->get($this->pages()[$name])->assertOk()->getContent();
            $this->assertStringNotContainsString('crossed to the other side', $html, $name);
            $this->assertStringNotContainsString('The Portal (locked)', $html, $name);
            $this->assertStringNotContainsString('xc-lock', $html, $name);
            $this->assertStringNotContainsString('Object.assign(', $html, $name);
        }
        $html = $this->get('/flovatars/5/'.self::USER)->getContent();
        $this->assertStringContainsString('Daily ÐUST', $html);
        $this->assertStringContainsString('x-text="ownerAddressName()"', $html);
        $this->assertStringContainsString('x-data="flovatarData(', $html);
    }

    public function test_other_crossed_item_pages(): void
    {
        $this->on();
        $cases = [
            '/components/26/'.self::LOCK => ['This Flobit crossed', 'https://solana.flovatar.com/components/26', 'Object.assign(componentData('],
            '/components/182/'.self::LOCK2 => ['This TerraKit crossed', 'https://solana.flovatar.com/components/182', 'Object.assign(componentData('],
            '/flobots/1/'.self::LOCK2 => ['This Flobot crossed', 'https://solana.flovatar.com/flobots/1', 'Object.assign(flobotData('],
            '/collectibles/1/'.self::LOCK2 => ['This Psyche Likee crossed', 'https://solana.flovatar.com/collectibles/1', 'Object.assign(collectibleData('],
        ];
        foreach ($cases as $path => [$title, $url, $xdata]) {
            $html = $this->get($path)->assertOk()->getContent();
            $this->assertStringContainsString($title.' to the other side', $html, $path);
            $this->assertStringContainsString('href="'.$url.'" data-crossed-link', $html, $path);
            $this->assertStringContainsString($xdata, $html, $path);
            $this->assertStringContainsString('The Portal (locked)', $html, $path);
        }
    }

    public function test_lock_collection_page(): void
    {
        $this->on();
        $html = $this->get('/collection/'.self::LOCK)->assertOk()->getContent();
        $this->assertStringContainsString('Crossed through the Portal', $html);
        $this->assertStringContainsString('class="my-collection xc-lock-collection"', $html);
        $this->assertStringContainsString('<strong>1</strong> Flovatar', $html);
        $this->assertStringContainsString('<strong>1</strong> Flobit or kit', $html);
        $this->assertStringContainsString('keys were revoked', $html);
        $this->assertStringNotContainsString('Daily ÐUST', $html);
        $this->assertStringNotContainsString('claimAllDustWithIds()', $html);

        // LOCK2: counts per kind
        $html = $this->get('/collection/'.self::LOCK2)->assertOk()->getContent();
        $this->assertStringContainsString('<strong>1</strong> Flobot', $html);
        $this->assertStringContainsString('<strong>1</strong> Psyche Likee', $html);
    }

    public function test_showroom_badges_and_no_sale(): void
    {
        $this->on();
        foreach (['/showroom' => 'flovatar', '/showroom/flobot' => 'flobot', '/showroom/dust-collectible' => 'collectible'] as $path => $var) {
            $html = $this->get($path)->assertOk()->getContent();
            $this->assertStringContainsString('window.portalLocks = ["'.self::LOCK.'","'.self::LOCK2.'"]', $html, $path);
            $this->assertStringContainsString('x-show="window.isPortalLocked('.$var.'.flow_address)">On Solana</span>', $html, $path);
        }
        // the stale offer of the crossed Flobit is gone from the for-sale list
        $data = $this->getJson('/search?nosvg=1')->assertOk()->json('data');
        $this->assertSame([300], array_map(fn ($r) => (int) $r['flow_id'], $data));
    }
}
