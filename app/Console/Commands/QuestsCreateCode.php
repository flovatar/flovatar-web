<?php

namespace App\Console\Commands;

use App\Models\QuestChallenge;
use App\Services\Quests\QuestEngine;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * CLI twin of /quests/admin → "New code quest" (QuestsAdminController::createChallenge): creates a quest with verify
 * type "code". The code is read from the server config (PUZZLE_CODE, --code-from-config) or from STDIN, never from the
 * command line (shell history) and never printed; only its sha256 is stored. Same rules as the admin page.
 */
class QuestsCreateCode extends Command
{
    protected $signature = 'quests:create-code {key : lowercase key, e.g. code_reward} {--title=} {--description=} {--amount=500}
        {--max-claims= : optional cap on total claims} {--visible : list it to players before they claim (default hidden)}
        {--code-from-config : use config(takeover.puzzle_code) instead of reading STDIN} {--per-user-cap= : also set the per-account cap setting}
        {--dry-run}';

    protected $description = 'Create a ĐUST code quest (hash only; code from PUZZLE_CODE or STDIN)';

    public function handle(): int
    {
        $key = (string) $this->argument('key');
        if (! preg_match('/^[a-z0-9_]{3,48}$/', $key)) {
            $this->error('key must match [a-z0-9_]{3,48}');

            return 1;
        }
        if (QuestChallenge::where('key', $key)->exists()) {
            $this->error("quest {$key} already exists (edit it in /quests/admin)");

            return 1;
        }
        $code = $this->option('code-from-config') ? (string) config('takeover.puzzle_code') : trim((string) stream_get_contents(STDIN));
        if (strlen($code) < 8 || strlen($code) > 128) {
            $this->error('code missing or not 8-128 characters');

            return 1;
        }
        $amount = (float) $this->option('amount');
        if ($amount < 0 || $amount > 100000) {
            $this->error('amount out of range');

            return 1;
        }
        $row = [
            'key' => $key, 'title' => (string) ($this->option('title') ?: $key), 'description' => $this->option('description') ?: null,
            'amount' => $amount, 'verify_type' => 'code', 'secret_hash' => QuestChallenge::codeHash($code),
            'hidden' => ! $this->option('visible'), 'active' => true, 'sort' => 100,
            'max_claims_total' => $this->option('max-claims') !== null ? max(0, (int) $this->option('max-claims')) : null,
        ];
        unset($code);
        $this->line(json_encode(array_diff_key($row, ['secret_hash' => 1]) + ['secret_hash' => substr($row['secret_hash'], 0, 8).'…']));
        if ($this->option('dry-run')) {
            $this->info('dry run: nothing written');

            return 0;
        }
        QuestChallenge::create($row);
        if ($this->option('per-user-cap') !== null) {
            QuestEngine::setSetting('per_user_cap', (float) $this->option('per-user-cap'));
            $this->info('per_user_cap = '.(float) $this->option('per-user-cap'));
        }
        Cache::forget('quests:catalogue-synced');
        Log::info("quests-admin: cli created challenge {$key} (verify code, Đ{$amount}, hidden ".($row['hidden'] ? 'yes' : 'no').')');
        $this->info("created {$key}");

        return 0;
    }
}
