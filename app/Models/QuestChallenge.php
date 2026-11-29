<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * ĐUST Quests catalogue row (seeded from config/quests.php once per key; amounts edited in /quests/admin).
 * Admin-created "code" quests store only the sha256 of their normalised code (secret_hash, never serialised);
 * hidden quests are not listed to players until they have a claim.
 */
class QuestChallenge extends Model
{
    protected $guarded = [];

    protected $hidden = ['secret_hash'];

    protected $casts = ['active' => 'boolean', 'hidden' => 'boolean', 'amount' => 'float', 'starts_at' => 'datetime', 'ends_at' => 'datetime', 'max_claims_total' => 'integer', 'sort' => 'integer'];

    /** sha256 of a code as players may type it (case-insensitive, separators ignored). */
    public static function codeHash(string $code): string
    {
        return hash('sha256', \App\Support\Takeover::normalizeCode($code));
    }
}
