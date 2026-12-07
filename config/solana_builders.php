<?php

/*
 * Builders on the Solana site (docs/SOLANA-SITE.md §F6; program side: flovatar-solana docs/BUILDERS.md, branch
 * feat/builders). Off by default. Needs the Solana data pages (SOLANA_SITE_DATA=true, config/solana_chain.php): the
 * routes live in routes/solana-site.php, Solana host only, named sol.* so they win over the Flow-only list
 * (config/solana_site.php flow_only: builder, builder/*, flobot/builder…) while this flag is on.
 *
 *   SOLANA_BUILDERS          false (default) | true: /builder, /builder/flobot, /builder/dust(/{series}) = the Solana
 *                            builders; /dust/claim = ĐUST balance + drip claims; customisations in the item page tools.
 *   SOLANA_BUILDERS_PROGRAM  the program that has the builders instructions. Devnet: the separate builders instance
 *                            M321R6… (testnet-native instance: Flow TESTNET template ids; BuwUzZ… closed; built with --features builders-devnet). Mainnet: the flovatar program after the
 *                            builders upgrade (empty = the site's flovatar program, solana_chain.flovatar_program).
 *   SOLANA_BUILDERS_LIKEE_SERIES  comma list of Likee series on sale (default 1 = Psyche Likee)
 *   SOLANA_BUILDERS_GET_DUST_URL  the "Get ĐUST" link (empty = /get-dust while the market is on, else Jupiter)
 */

$program = trim((string) env('SOLANA_BUILDERS_PROGRAM', ''));

return [
    'enabled' => (bool) env('SOLANA_BUILDERS', false),
    'program' => $program !== '' ? $program : (string) env('SOLANA_CHAIN_FLOVATAR_PROGRAM', '5x55XNDyeCaLyjyU8Snb3Amk5m8go6dEewsi7K5Roi5K'),
    'get_dust_url' => trim((string) env('SOLANA_BUILDERS_GET_DUST_URL', '')),
    // another site whose template table matches the builders program's maps (v4 = mainnet ids), for a server whose own DB
    // is Flow testnet's (solana.flovatar.com on devnet): https://flovatar.com. '' = this site's DB (App\Chain\Solana\RemoteTemplates)
    'templates_origin' => rtrim(trim((string) env('SOLANA_BUILDERS_TEMPLATES_ORIGIN', '')), '/'),
    'likee_series' => array_values(array_filter(array_map('intval', explode(',', (string) env('SOLANA_BUILDERS_LIKEE_SERIES', '1'))))),
    // programs the builder transactions use besides the builders program (relay helpers, App\Chain\Solana\TxGuard)
    'token_program' => 'TokenzQdBNbLqP5VEhdkAS6EPFLC1PHnBqCXEpPxuEb',
    'ata_program' => 'ATokenGPvbdGVxr1b2hvZbsiqW5xWH25efTNsLJA8knL',
];
