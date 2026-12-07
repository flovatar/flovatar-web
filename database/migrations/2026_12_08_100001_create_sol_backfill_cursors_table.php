<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Resumable cursors of `sol:backfill --events` (App\Chain\Solana\EventBackfill, docs/SOLANA-SITE.md §Past history):
 * one row per walked address (the flovatar program, each collection). `before` = the oldest signature already read
 * (the walk back continues from there), `newest` = the newest one (a later run first reads what came after it),
 * `done` = the walk reached the address's first transaction.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('sol_backfill_cursors')) {
            return;
        }
        $bin = Schema::getConnection()->getDriverName() === 'mysql' ? 'utf8mb4_bin' : null; // base58 is case-sensitive
        Schema::create('sol_backfill_cursors', function (Blueprint $t) use ($bin) {
            $t->id();
            $t->string('address', 44)->collation($bin)->unique();
            $t->string('before', 100)->collation($bin)->nullable();
            $t->string('newest', 100)->collation($bin)->nullable();
            $t->boolean('done')->default(false);
            $t->unsignedInteger('signatures')->default(0);
            $t->unsignedInteger('events')->default(0);
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sol_backfill_cursors');
    }
};
