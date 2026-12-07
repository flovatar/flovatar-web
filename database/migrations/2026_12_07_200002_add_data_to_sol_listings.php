<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * sol_listings.data: the card fields of a listing (name, collection, attributes) + the TCMP ListState extras (rent
 * payer, private taker, cosigner), so /market can render from the table alone (App\Chain\Solana\Listings::fromIndex).
 * Additive.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('sol_listings') && ! Schema::hasColumn('sol_listings', 'data')) {
            Schema::table('sol_listings', function (Blueprint $t) {
                $t->json('data')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('sol_listings', 'data')) {
            Schema::table('sol_listings', function (Blueprint $t) {
                $t->dropColumn('data');
            });
        }
    }
};
