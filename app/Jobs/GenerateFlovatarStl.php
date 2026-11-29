<?php

namespace App\Jobs;

use App\Services\Stl\FlovatarStlBuilder;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;

/**
 * Build/refresh one Flovatar's 3D-printable STL after a mint, an equipped-Flobit change or a 3D unlock.
 * Not unique on purpose (like RenderItemImages): duplicates from an event burst end as 'unchanged' (parts hash).
 */
class GenerateFlovatarStl implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $tries = 3;

    public $timeout = 900;

    public $backoff = [60, 600];

    public function __construct(public int $flowId, public bool $force = false)
    {
        $this->onQueue((string) config('stl.queue', 'stl'));
    }

    public function handle(FlovatarStlBuilder $builder): void
    {
        if (! config('stl.enabled')) {
            return;
        }
        $lock = Cache::lock('stl:flovatar:'.$this->flowId, $this->timeout + 60);
        if (! $lock->get()) {
            $this->release(120); // another worker is building this one; re-check its result afterwards

            return;
        }
        try {
            $res = $builder->generate($this->flowId, $this->force);
        } finally {
            $lock->release();
        }
        if ($res['status'] === 'error') {
            info('GenerateFlovatarStl '.$this->flowId.' failed: '.$res['error']);
            if ($this->attempts() < $this->tries) {
                $this->release($this->backoff[min($this->attempts() - 1, count($this->backoff) - 1)]);
            }

            return;
        }
        if ($res['status'] === 'built') {
            info('GenerateFlovatarStl '.$this->flowId.' built '.$res['hash'].' ('.$res['ms'].' ms, '.$res['gz_bytes'].' B gz'
                .($res['missing'] ? ', no 3D model yet for '.implode(',', $res['missing']) : '').')');
        }
    }

    /** Debounced dispatch (a loadout change emits several events). */
    public static function debounced($flowId, ?int $delaySeconds = null): void
    {
        if (! config('stl.enabled') || ! is_numeric($flowId)) {
            return;
        }
        static::dispatch((int) $flowId)->delay(now()->addSeconds($delaySeconds ?? (int) config('stl.debounce_seconds', 30)));
    }
}
