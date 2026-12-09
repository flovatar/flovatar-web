<?php

namespace App\Chain;

/**
 * Where the Solana host reads the FLOW side of the collection (flovatars, flobots, dust_collectibles,
 * flovatar_components): SOLANA_CHAIN_FLOW_SCHEMA names another MySQL schema on the same server (the mainnet site's DB,
 * read-only grant) so a Solana host sharing the testnet DB still shows the real Flow collection (devnet rehearsal: the
 * Portal copies MAINNET items). '' (default) = this site's own DB, as before. The Flow host never sets it.
 */
class FlowCatalog
{
    public static function schema(): string
    {
        $s = (string) config('solana_chain.flow_schema', '');

        return preg_match('/^[A-Za-z0-9_]{1,64}$/', $s) ? $s : '';
    }

    /** Table name to pass to DB::table(); accepts an alias ("flovatars as f"). */
    public static function table(string $table): string
    {
        $schema = self::schema();

        return $schema === '' ? $table : $schema.'.'.$table;
    }
}
