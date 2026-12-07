<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Additive: Solana users of the Solana host (App\Support\SolanaLogin, docs/SOLANA-SITE.md §Wallet).
 *   chain        NULL = Flow (every existing row; Flow logins never write it), 'solana' = signed in with a Solana wallet.
 *   sol_address  the base58 Solana address, unique. Base58 is case-sensitive: on MySQL the column uses a binary
 *                collation (utf8mb4_bin) so two addresses that differ only in case are two different users.
 * Nothing existing is changed or removed.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('users')) {
            return;
        }
        $mysql = in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true);
        Schema::table('users', function (Blueprint $table) use ($mysql) {
            if (! Schema::hasColumn('users', 'chain')) {
                $table->string('chain', 16)->nullable()->index();
            }
            if (! Schema::hasColumn('users', 'sol_address')) {
                $col = $table->string('sol_address', 64)->nullable()->unique();
                if ($mysql) {
                    $col->charset('utf8mb4')->collation('utf8mb4_bin');
                }
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('users')) {
            return;
        }
        Schema::table('users', function (Blueprint $table) {
            if (Schema::hasColumn('users', 'sol_address')) {
                $table->dropUnique(['sol_address']);
                $table->dropColumn('sol_address');
            }
            if (Schema::hasColumn('users', 'chain')) {
                $table->dropIndex(['chain']);
                $table->dropColumn('chain');
            }
        });
    }
};
