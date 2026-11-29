<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ĐUST Quests: quests created in /quests/admin with verify type "code" (the player submits a code; only its sha256 is
 * stored) and hidden quests (not listed until claimed). Additive only.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('quest_challenges')) {
            return;
        }
        Schema::table('quest_challenges', function (Blueprint $table) {
            if (! Schema::hasColumn('quest_challenges', 'secret_hash')) {
                $table->string('secret_hash', 64)->nullable()->after('action');
            }
            if (! Schema::hasColumn('quest_challenges', 'hidden')) {
                $table->boolean('hidden')->default(false)->after('active');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('quest_challenges')) {
            return;
        }
        Schema::table('quest_challenges', function (Blueprint $table) {
            foreach (['secret_hash', 'hidden'] as $col) {
                if (Schema::hasColumn('quest_challenges', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
