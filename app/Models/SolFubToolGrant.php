<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** FUB on Solana draft-tool grant (App\Support\SolFubTools). Holds the sha256 of the secret, never the secret. */
class SolFubToolGrant extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['token_hash'];

    protected function casts(): array
    {
        return ['expires_at' => 'datetime', 'revoked_at' => 'datetime', 'last_used_at' => 'datetime'];
    }

    public function draft(): BelongsTo
    {
        return $this->belongsTo(SolFubDraft::class, 'sol_fub_draft_id');
    }

    /** Not revoked and not expired. */
    public function scopeLive(Builder $q): Builder
    {
        return $q->whereNull('revoked_at')->where('expires_at', '>', now());
    }
}
