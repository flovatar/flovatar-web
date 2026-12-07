<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Solana read model (app/Chain/Solana/Indexer, docs/SOLANA-SITE.md §F2). Additive: new tables only.
 * Base58 addresses are case-sensitive: their columns use a binary collation.
 *
 *  sol_assets    one row per Core asset of our collections (address = PDA ["asset", kind, flow_id]); (kind, flow_id) is the
 *                flow_id <-> mint map that ties the two chains (badges "On Solana" / "On Flow").
 *  sol_equips    Flobits worn by a host (host attribute "eq:<flobit id>" = template id; the Flobit is owned by the host's
 *                equip PDA). One row per worn Flobit, slot derived from the on-chain category map.
 *  sol_listings  Tensor Marketplace (TCMP) listings of our collections (F5 market).
 *  sol_events    what the webhook / backfill saw (equip, unequip, transfer, list, buy, delist, mint, burn…).
 */
return new class extends Migration
{
    public function up(): void
    {
        // MySQL: binary collation (case-sensitive base58). SQLite (tests) compares BINARY by default.
        $bin = Schema::getConnection()->getDriverName() === 'mysql' ? 'utf8mb4_bin' : null;
        if (! Schema::hasTable('sol_assets')) {
            Schema::create('sol_assets', function (Blueprint $t) use ($bin) {
                $t->id();
                $t->string('address', 44)->collation($bin)->unique();
                $t->string('kind', 16);
                $t->unsignedBigInteger('flow_id');
                $t->string('collection', 44)->collation($bin)->nullable();
                $t->string('owner', 44)->collation($bin)->nullable()->index();
                // where the asset sits: wallet | equip (worn by equip_host) | listing (TCMP escrow) | other
                $t->string('holder', 12)->default('wallet');
                $t->string('equip_host', 44)->collation($bin)->nullable()->index();
                $t->string('name', 128)->nullable();
                $t->unsignedBigInteger('template_id')->nullable();
                $t->unsignedInteger('series')->nullable();
                $t->json('attrs')->nullable(); // Core Attributes plugin [key => value]
                $t->string('json_uri', 255)->nullable();
                $t->string('image', 255)->nullable();
                $t->boolean('burnt')->default(false);
                $t->timestamp('chain_seen_at')->nullable();
                $t->timestamps();
                $t->unique(['kind', 'flow_id']);
                $t->index(['kind', 'burnt']);
            });
        }

        if (! Schema::hasTable('sol_equips')) {
            Schema::create('sol_equips', function (Blueprint $t) use ($bin) {
                $t->id();
                $t->string('host_address', 44)->collation($bin);
                $t->string('host_kind', 16);
                $t->unsignedBigInteger('host_flow_id');
                $t->string('slot', 16);
                $t->unsignedBigInteger('flobit_flow_id');
                $t->string('flobit_address', 44)->collation($bin)->nullable();
                $t->unsignedBigInteger('template_id')->nullable();
                $t->timestamps();
                $t->unique(['host_address', 'flobit_flow_id']);
                $t->index(['host_kind', 'host_flow_id']);
                $t->index('flobit_flow_id');
            });
        }

        if (! Schema::hasTable('sol_listings')) {
            Schema::create('sol_listings', function (Blueprint $t) use ($bin) {
                $t->id();
                $t->string('asset_address', 44)->collation($bin)->unique();
                $t->string('list_state', 44)->collation($bin);
                $t->string('kind', 16)->nullable();
                $t->unsignedBigInteger('flow_id')->nullable();
                $t->string('seller', 44)->collation($bin)->index();
                $t->string('currency', 44)->collation($bin)->nullable(); // null = SOL, else the SPL mint
                $t->decimal('amount', 30, 0); // base units (lamports / token base units)
                $t->string('maker_broker', 44)->collation($bin)->nullable();
                $t->timestamp('expiry')->nullable();
                $t->timestamp('chain_seen_at')->nullable();
                $t->timestamps();
                $t->index(['kind', 'flow_id']);
            });
        }

        if (! Schema::hasTable('sol_events')) {
            Schema::create('sol_events', function (Blueprint $t) use ($bin) {
                $t->id();
                $t->string('signature', 100)->collation($bin);
                $t->unsignedBigInteger('slot')->nullable();
                $t->timestamp('block_time')->nullable();
                $t->string('type', 24);
                $t->string('asset_address', 44)->collation($bin)->nullable();
                $t->string('kind', 16)->nullable();
                $t->unsignedBigInteger('flow_id')->nullable();
                $t->string('source', 12)->default('webhook'); // webhook | backfill
                $t->json('data')->nullable();
                $t->timestamps();
                $t->unique(['signature', 'asset_address', 'type'], 'sol_events_sig_asset_type');
                $t->index(['kind', 'flow_id']);
                $t->index('block_time');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('sol_events');
        Schema::dropIfExists('sol_listings');
        Schema::dropIfExists('sol_equips');
        Schema::dropIfExists('sol_assets');
    }
};
