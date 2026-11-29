<?php

namespace App\Console\Commands;

use App\Jobs\GenerateFlovatarStl;
use App\Models\Flovatar;
use App\Models\FlovatarStl;
use App\Services\Stl\FlovatarStlBuilder;
use Illuminate\Console\Command;

class StlGenerate extends Command
{
    protected $signature = 'stl:generate {ids?* : Flovatar flow ids}
        {--missing : Flovatars without any STL record}
        {--stale : Flovatars whose current loadout differs from their STL (php-built + legacy files that did not match)}
        {--incomplete : Flovatars whose STL lacks a Flobit that had no 3D model (rebuilt only if the model exists now)}
        {--failed : retry failed builds}
        {--force : rebuild even when the parts hash is unchanged}
        {--sync : build here instead of queueing}
        {--limit=0}
        {--dry-run}';

    protected $description = '3D-printable STL per Flovatar (pure PHP combiner, KB notes/stl-service.md)';

    public function handle(FlovatarStlBuilder $builder): int
    {
        $ids = array_map('intval', (array) $this->argument('ids'));
        $records = FlovatarStl::all()->keyBy('flow_id');
        if ($this->option('missing') || $this->option('stale') || $this->option('incomplete') || $this->option('failed')) {
            Flovatar::query()->select(['flow_id', 'flow_metadata'])->orderBy('flow_id')->chunk(500, function ($rows) use (&$ids, $records, $builder) {
                foreach ($rows as $f) {
                    $r = $records->get($f->flow_id);
                    if (! $r) {
                        if ($this->option('missing')) {
                            $ids[] = (int) $f->flow_id;
                        }

                        continue;
                    }
                    if ($this->option('failed') && $r->status === 'failed') {
                        $ids[] = (int) $f->flow_id;

                        continue;
                    }
                    $meta = $f->flow_metadata?->toArray();
                    if (! $meta || $r->status !== 'done') {
                        continue;
                    }
                    $plan = $builder->plan($meta);
                    if ($plan['absent']) {
                        continue;
                    }
                    if ($this->option('stale') && $r->parts_hash !== $plan['hash']) {
                        $ids[] = (int) $f->flow_id;
                    } elseif ($this->option('incomplete') && $r->missing && count($plan['missing']) < count($r->missing)) {
                        $ids[] = (int) $f->flow_id;
                    }
                }
            });
        }
        $ids = array_values(array_unique($ids));
        if ($limit = (int) $this->option('limit')) {
            $ids = array_slice($ids, 0, $limit);
        }
        $this->info(count($ids).' Flovatar(s)'.($this->option('dry-run') ? ' (dry run)' : ''));
        if ($this->option('dry-run')) {
            $this->line(implode(' ', array_slice($ids, 0, 200)).(count($ids) > 200 ? ' …' : ''));

            return self::SUCCESS;
        }
        foreach ($ids as $id) {
            if ($this->option('sync')) {
                $res = $builder->generate($id, (bool) $this->option('force'));
                $this->line($id.' '.json_encode($res));
            } else {
                GenerateFlovatarStl::dispatch($id, (bool) $this->option('force'));
            }
        }
        if (! $this->option('sync') && $ids) {
            $this->info('queued on '.config('stl.queue'));
        }

        return self::SUCCESS;
    }
}
