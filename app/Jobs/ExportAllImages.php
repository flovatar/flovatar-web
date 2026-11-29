<?php

namespace App\Jobs;

use Illuminate\Foundation\Bus\Dispatchable;
use Symfony\Component\Process\Process;
use Symfony\Component\Process\Exception\ProcessFailedException;

class ExportAllImages extends BaseJob
{

    protected $flovatarId;
    protected $model;


    /**
     * Create a new job instance.
     *
     * @return void
     */
    public function __construct($flovatarId, $model = 'flovatar')
    {
        $this->flovatarId = $flovatarId;
        $this->model = $model;
        $this->onQueue('images');
    }

    /**
     * Execute the job.
     *
     * @return void
     */
    public function handle()
    {
        // New static renderer (resvg -> R2): PNG/JPG/og for flovatar, flobot and collectible.
        RenderItemImages::debounced($this->model, $this->flovatarId);
        if ($this->model === 'flovatar') {
            // 3D-printable STL (mint + equipped-Flobit changes; a background-only change ends as 'unchanged')
            GenerateFlovatarStl::debounced($this->flovatarId);
        }

        if(!config('flovatar.imageExportEnabled')){
            info('Image export disabled (FLOVATAR_IMAGE_EXPORT_ENABLED=false), skipping '.static::class);
            return true;
        }

        ExportImage::dispatch($this->flovatarId, true, 'svg', $this->model);
        ExportImage::dispatch($this->flovatarId,true, 'gif', $this->model);
        ExportImage::dispatch($this->flovatarId, true, 'png', $this->model);
        ExportImage::dispatch($this->flovatarId, false, 'svg', $this->model);
        ExportImage::dispatch($this->flovatarId, false, 'gif', $this->model);
        ExportImage::dispatch($this->flovatarId, false, 'png', $this->model);

        return true;
    }
}
