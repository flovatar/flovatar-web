<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SolFubDraftItem extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['svg', 'svg_original'];

    protected function casts(): array
    {
        return ['report' => 'array', 'large' => 'boolean', 'ai_assisted' => 'boolean', 'live' => 'boolean', 'price' => 'integer', 'price_cap' => 'integer', 'chain_item_id' => 'integer'];
    }

    public function draft(): BelongsTo
    {
        return $this->belongsTo(SolFubDraft::class, 'sol_fub_draft_id');
    }

    /** SVG id namespace of this item (baked into the sanitised bytes, so into the sha256). */
    public function ns(): string
    {
        return 's'.$this->id;
    }
}
