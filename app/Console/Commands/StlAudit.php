<?php

namespace App\Console\Commands;

use App\Models\Flovatar;
use App\Models\FlovatarStl;
use App\Services\Stl\FlovatarStlBuilder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class StlAudit extends Command
{
    protected $signature = 'stl:audit {--json : machine-readable}';

    protected $description = 'Flovatar templates without a 3D model (with how many Flovatars wear them) + STL coverage';

    public function handle(FlovatarStlBuilder $builder): int
    {
        $map = (array) config('stl-parts');
        $noNeed = (array) config('stl.no_model_needed', []);
        $cats = ['body', 'clothing', 'hair', 'eyes', 'nose', 'mouth', 'facialHair', 'eyeglasses', 'hat', 'accessory'];
        $templates = DB::table('flovatar_templates')->whereIn('category', $cats)->where('series', '1')
            ->get(['flow_id', 'category', 'name', 'rarity'])->keyBy('flow_id');

        $wearers = [];
        $incomplete = 0;
        $total = 0;
        Flovatar::query()->select(['flow_id', 'flow_metadata'])->chunk(500, function ($rows) use (&$wearers, &$incomplete, &$total) {
            foreach ($rows as $f) {
                $total++;
                $ids = FlovatarStlBuilder::templateIds($f->flow_metadata?->toArray() ?? []);
                $miss = false;
                foreach ($ids as $id) {
                    $wearers[$id] = ($wearers[$id] ?? 0) + 1;
                    if (! isset(config('stl-parts')[$id]) && ! in_array($id, (array) config('stl.no_model_needed', []), true)) {
                        $miss = true;
                    }
                }
                $incomplete += $miss ? 1 : 0;
            }
        });

        $missing = [];
        foreach ($templates as $id => $t) {
            if (! isset($map[$id]) && ! in_array((int) $id, $noNeed, true)) {
                $missing[] = ['id' => (int) $id, 'category' => $t->category, 'name' => $t->name, 'rarity' => $t->rarity, 'worn_by' => $wearers[$id] ?? 0];
            }
        }
        usort($missing, fn ($a, $b) => [$b['worn_by'], $a['id']] <=> [$a['worn_by'], $b['id']]);
        $absent = [];
        foreach ($map as $id => $parts) {
            foreach ((array) $parts as $p) {
                if (! $builder->library()->has($p)) {
                    $absent[] = $p;
                }
            }
        }
        $stl = FlovatarStl::query()->selectRaw('source, status, count(*) c, sum(case when missing is not null then 1 else 0 end) inc')
            ->groupBy('source', 'status')->get();

        $out = ['flovatars' => $total, 'flovatars_wearing_unmodelled' => $incomplete, 'templates_without_model' => count($missing),
            'library_absent_parts' => array_values(array_unique($absent)), 'stl_records' => $stl, 'missing' => $missing];
        if ($this->option('json')) {
            $this->line(json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }
        $this->info("{$total} Flovatars; {$incomplete} wear a Flobit without a 3D model; ".count($missing).' templates without a model');
        $this->table(['id', 'category', 'name', 'rarity', 'worn by'], array_map('array_values', $missing));
        if ($absent) {
            $this->warn('library is missing mapped parts: '.implode(', ', array_unique($absent)));
        }
        $this->table(['source', 'status', 'count', 'incomplete'], $stl->map(fn ($r) => [$r->source, $r->status, $r->c, $r->inc])->all());

        return self::SUCCESS;
    }
}
