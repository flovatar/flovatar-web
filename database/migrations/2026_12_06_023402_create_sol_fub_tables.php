<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * FUB on Solana (docs/SOLANA-FUB.md). New tables only: the Flow FUB tables (fub_drafts, ...) are not touched.
 *  - sol_fub_drafts / _layers / _items: the creator's off-chain draft (sanitised SVG + its sha256), written to the FUB
 *    program by the operator CLI after the creator's commit. Owner and chain addresses are base58 (case sensitive).
 *  - sol_fub_operator_logs: every operator op reported by the CLI (signature or error), for the studio sync log.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sol_fub_drafts', function (Blueprint $t) {
            $t->id();
            $t->string('owner', 44)->index();
            $t->string('name', 40);
            $t->string('description', 500)->default('');
            $t->json('settings')->nullable();              // royalty_bps, unique, max_supply, license
            $t->string('status', 16)->default('sketch');     // sketch | committed | published | abandoned
            $t->string('fub_address', 44)->nullable()->unique();
            $t->string('island_address', 44)->nullable();
            $t->unsignedBigInteger('chain_id')->nullable();  // FUB #id on chain
            $t->string('commit_signature', 100)->nullable();
            $t->string('publish_signature', 100)->nullable();
            $t->string('synced_names_hash', 64)->nullable();
            $t->string('sync_state', 16)->default('idle');   // idle | pending | running | error
            $t->string('sync_error', 300)->nullable();
            $t->timestamp('synced_at')->nullable();
            $t->unsignedInteger('revision')->default(0);
            $t->timestamp('published_at')->nullable();
            $t->timestamps();
        });
        Schema::create('sol_fub_draft_layers', function (Blueprint $t) {
            $t->id();
            $t->foreignId('sol_fub_draft_id')->index();
            $t->string('key', 16);
            $t->string('name', 32);
            $t->boolean('required')->default(true);
            $t->unsignedSmallInteger('position')->default(0);
            $t->timestamps();
            $t->unique(['sol_fub_draft_id', 'key']);
        });
        Schema::create('sol_fub_draft_items', function (Blueprint $t) {
            $t->id();
            $t->foreignId('sol_fub_draft_id')->index();
            $t->string('layer_key', 16);
            $t->string('name', 40);
            $t->string('description', 200)->default('');
            $t->string('rarity', 16)->default('common');
            $t->unsignedBigInteger('price');                 // whole ĐUST (>= 1)
            $t->unsignedInteger('max_mint')->default(0);     // 0 = unlimited
            $t->unsignedSmallInteger('curve_bps')->default(0);
            $t->unsignedBigInteger('price_cap')->default(0); // whole ĐUST, curve ceiling
            $t->boolean('large')->default(false);
            $t->boolean('ai_assisted')->default(false);
            $t->longText('svg');
            $t->longText('svg_original')->nullable();
            $t->string('sha256', 64)->index();
            $t->unsignedInteger('size');
            $t->json('report')->nullable();
            $t->unsignedInteger('chain_item_id')->nullable();
            $t->string('synced_meta_hash', 64)->nullable();
            $t->boolean('live')->default(false);             // published (or committed addition): never changes again
            $t->unsignedSmallInteger('position')->default(0);
            $t->timestamps();
        });
        Schema::create('sol_fub_operator_logs', function (Blueprint $t) {
            $t->id();
            $t->foreignId('sol_fub_draft_id')->index();
            $t->string('kind', 16);
            $t->unsignedInteger('item')->nullable();
            $t->string('label', 200);
            $t->boolean('ok');
            $t->string('signature', 100)->nullable();
            $t->string('error', 300)->nullable();
            $t->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sol_fub_operator_logs');
        Schema::dropIfExists('sol_fub_draft_items');
        Schema::dropIfExists('sol_fub_draft_layers');
        Schema::dropIfExists('sol_fub_drafts');
    }
};
