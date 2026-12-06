<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** FUB on Solana: the creator's draft (docs/SOLANA-FUB.md). Owner = base58 wallet, compared exactly (case sensitive). */
class SolFubDraft extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['settings' => 'array', 'synced_at' => 'datetime', 'published_at' => 'datetime', 'chain_id' => 'integer'];
    }

    public function layers(): HasMany
    {
        return $this->hasMany(SolFubDraftLayer::class)->orderBy('position')->orderBy('id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(SolFubDraftItem::class)->orderBy('position')->orderBy('id');
    }

    public function logs(): HasMany
    {
        return $this->hasMany(SolFubOperatorLog::class)->orderByDesc('id');
    }

    public function setting(string $key, mixed $default = null): mixed
    {
        return ($this->settings ?? [])[$key] ?? $default;
    }

    public function isOwnedBy(?string $wallet): bool
    {
        return $wallet !== null && $wallet !== '' && hash_equals($this->owner, $wallet);
    }

    public function committed(): bool
    {
        return $this->fub_address !== null;
    }
}
