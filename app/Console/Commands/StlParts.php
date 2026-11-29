<?php

namespace App\Console\Commands;

use App\Services\Stl\StlPartLibrary;
use Illuminate\Console\Command;

class StlParts extends Command
{
    protected $signature = 'stl:parts {--from= : directory with <category>/<name>.obj (3D/HighPoly) to convert}
        {--force : reconvert every OBJ}';

    protected $description = 'Convert 3D part sculpts (OBJ) into the STL part library and rebuild its manifest';

    public function handle(): int
    {
        $lib = new StlPartLibrary;
        $this->info('library: '.$lib->path());
        if ($from = $this->option('from')) {
            if (! is_dir($from)) {
                $this->error("no such directory {$from}");

                return self::FAILURE;
            }
            $res = $lib->import($from, (bool) $this->option('force'), function ($part, $status) {
                if ($status !== 'unchanged') {
                    $this->line("  {$part}: {$status}");
                }
            });
            $counts = array_count_values(array_map(fn ($s) => str_starts_with($s, 'error') ? 'error' : $s, $res));
            $this->info(json_encode($counts));
        } else {
            $lib->rebuildManifest();
        }
        $m = $lib->manifest();
        $this->info(count($m).' parts, '.number_format(array_sum(array_column($m, 'tris'))).' triangles, '
            .round(array_sum(array_column($m, 'bytes')) / 1e9, 2).' GB');

        $map = \App\Services\Stl\FlovatarStlBuilder::partMap();
        $unknown = [];
        foreach ($map as $id => $parts) {
            foreach ((array) $parts as $p) {
                if (! isset($m[$p])) {
                    $unknown[] = "{$id}:{$p}";
                }
            }
        }
        if ($unknown) {
            $this->warn('mapped in config/stl-parts.php but not in the library: '.implode(', ', $unknown));
        }

        return $unknown ? self::FAILURE : self::SUCCESS;
    }
}
