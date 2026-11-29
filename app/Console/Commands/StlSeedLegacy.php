<?php

namespace App\Console\Commands;

use App\Models\Flovatar;
use App\Models\FlovatarStl;
use App\Services\Stl\FlovatarStlBuilder;
use Illuminate\Console\Command;

/**
 * One-off: record the legacy (2022-23) STL files already on R2 so they are not rebuilt (Luca 2026-11-29: "no need to
 * regenerate old ones"). A legacy file whose triangle count equals the current loadout's is recorded with the current
 * parts hash (= up to date); otherwise with a null hash (the next Flobit change rebuilds it; stl:generate --stale too).
 */
class StlSeedLegacy extends Command
{
    protected $signature = 'stl:seed-legacy {--limit=0} {--dry-run}';

    protected $description = 'Record legacy STL files on R2 (probe their triangle count against the current loadout)';

    public function handle(FlovatarStlBuilder $builder): int
    {
        $known = FlovatarStl::pluck('flow_id')->flip();
        $stats = ['probed' => 0, 'absent' => 0, 'match' => 0, 'differs' => 0, 'unreadable' => 0];
        $n = 0;
        $limit = (int) $this->option('limit');
        foreach (Flovatar::query()->select(['flow_id', 'flow_metadata'])->orderBy('flow_id')->lazy(200) as $f) {
            if ($known->has($f->flow_id) || ($limit && $n >= $limit)) {
                continue;
            }
            $n++;
            $meta = $f->flow_metadata?->toArray() ?? [];
            try {
                $p = $builder->probeLegacy((int) $f->flow_id, $meta);
            } catch (\Throwable $e) {
                $stats['unreadable']++;
                $this->warn($f->flow_id.': '.$e->getMessage());

                continue;
            }
            $stats['probed']++;
            if (! $p['exists']) {
                $stats['absent']++;

                continue;
            }
            $state = $p['triangles'] === null ? 'unreadable' : ($p['matches'] ? 'match' : 'differs');
            $stats[$state]++;
            if ($this->option('dry-run')) {
                continue;
            }
            FlovatarStl::create([
                'flow_id' => $f->flow_id, 'source' => 'legacy', 'status' => 'done',
                'parts_hash' => $p['matches'] ? $p['plan']['hash'] : null,
                'template_ids' => $p['plan']['template_ids'], 'parts' => $p['matches'] ? $p['plan']['parts'] : null,
                'triangles' => $p['triangles'], 'gz_bytes' => $p['size'],
                'error' => $p['matches'] ? null : "legacy file: {$p['triangles']} triangles, current loadout {$p['expected']}",
            ]);
            if ($n % 250 === 0) {
                $this->line(json_encode($stats));
            }
        }
        $this->info(json_encode($stats));

        return self::SUCCESS;
    }
}
