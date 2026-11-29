<?php

namespace Tests\Feature;

use App\Jobs\BaseJob;
use App\Models\FlovatarTemplate;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * syncFlovatarTemplateFromFlowId (FlovatarComponentTemplate.Created) used to create the template row without its
 * rarity, so a new Flobit showed an empty RARITY and was missing from the rarity filters. The rarity read from the
 * chain is now stored on create, and only fills a NULL rarity on a pre-seeded row (never overwrites one).
 * The chain read is replaced by a JSON-Cadence Optional(ComponentTemplateData) and goes through the real parser.
 */
class TemplateSyncRarityTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'cache.default' => 'array',
            'session.driver' => 'array',
            'headless.enabled' => false,
            'services.flow.address' => '0x921ea449dffec68a',
        ]);
        DB::purge();
        Queue::fake();
        Schema::create('flovatar_templates', function (Blueprint $t) {
            $t->id();
            $t->string('name')->nullable();
            $t->string('category')->nullable();
            $t->string('color')->nullable();
            $t->string('series')->nullable();
            $t->string('rarity')->nullable();
            $t->longText('svg')->nullable();
            $t->text('description')->nullable();
            $t->integer('max_mintable')->nullable();
            $t->integer('burned')->default(0);
            $t->integer('flow_id')->nullable()->unique();
            $t->string('flow_address')->nullable();
            $t->json('flow_metadata')->nullable();
            $t->timestamps();
        });
    }

    /** JSON-Cadence of get_component_template.cdc for one template ($rarity null = field absent). */
    private static function chainResponse(int $id, ?string $rarity, string $name = 'Test Mask', string $category = 'eyeglasses', string $color = 'black'): string
    {
        $f = fn ($n, $type, $v) => ['name' => $n, 'value' => ['type' => $type, 'value' => $v]];
        $fields = [
            $f('id', 'UInt64', (string) $id),
            $f('name', 'String', $name),
            $f('category', 'String', $category),
            $f('color', 'String', $color),
            $f('description', 'String', 'desc'),
            ['name' => 'svg', 'value' => ['type' => 'Optional', 'value' => ['type' => 'String', 'value' => '<g id="m"></g>']]],
            $f('series', 'UInt32', '1'),
            $f('maxMintableComponents', 'UInt64', '294'),
        ];
        if ($rarity !== null) {
            $fields[] = $f('rarity', 'String', $rarity);
        }

        return json_encode(['type' => 'Optional', 'value' => ['type' => 'Struct', 'value' => [
            'id' => 'A.921ea449dffec68a.FlovatarComponentTemplate.ComponentTemplateData', 'fields' => $fields,
        ]]]);
    }

    private function job(?string $response): object
    {
        return new class($response) extends BaseJob
        {
            public int $chainReads = 0;

            public function __construct(private ?string $response)
            {
                parent::__construct();
            }

            protected function getFlovatarTemplateFromChain($id)
            {
                $this->chainReads++;

                return $this->response;
            }

            public function sync($id)
            {
                return $this->syncFlovatarTemplateFromFlowId($id);
            }
        };
    }

    public function test_new_template_gets_the_chain_rarity(): void
    {
        foreach (['common', 'rare', 'epic', 'legendary'] as $i => $rarity) {
            $t = $this->job(self::chainResponse(900 + $i, $rarity, 'Item '.$i))->sync(900 + $i);
            $this->assertSame($rarity, $t->fresh()->rarity);
            $this->assertSame(900 + $i, (int) $t->flow_id);
            $this->assertSame(294, (int) $t->max_mintable);
        }
    }

    public function test_missing_chain_rarity_stays_null(): void
    {
        $t = $this->job(self::chainResponse(908, null))->sync(908);
        $this->assertNotNull($t);
        $this->assertNull($t->fresh()->rarity);
    }

    public function test_preseeded_row_null_rarity_is_filled(): void
    {
        $seed = FlovatarTemplate::create(['name' => 'Test Mask', 'category' => 'eyeglasses', 'color' => 'black']);
        $t = $this->job(self::chainResponse(908, 'common'))->sync(908);
        $this->assertSame($seed->id, $t->id);
        $this->assertSame(['common', 908], [$t->fresh()->rarity, (int) $t->fresh()->flow_id]);
    }

    public function test_preseeded_row_rarity_is_never_overwritten(): void
    {
        $seed = FlovatarTemplate::create(['name' => 'Test Mask', 'category' => 'eyeglasses', 'color' => 'black', 'rarity' => 'epic']);
        $t = $this->job(self::chainResponse(908, 'common'))->sync(908);
        $this->assertSame($seed->id, $t->id);
        $this->assertSame('epic', $t->fresh()->rarity);
    }

    public function test_already_indexed_template_is_left_untouched(): void
    {
        $row = FlovatarTemplate::create(['name' => 'Asteroid', 'category' => 'land', 'color' => 'x', 'flow_id' => 69, 'rarity' => null]);
        $before = $row->fresh()->getAttributes();
        $job = $this->job(self::chainResponse(69, 'common', 'Asteroid', 'land', 'x'));
        $this->assertSame($row->id, $job->sync(69)->id);
        $this->assertSame(0, $job->chainReads);
        $this->assertSame($before, $row->fresh()->getAttributes());
    }
}
