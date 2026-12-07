<?php

/*
 * ĐUST on the Solana site (W1 slice 4, docs/SOLANA-SITE.md §ĐUST, rankings, activity). Only used on the Solana host
 * with W2's data pages on (SOLANA_SITE_DATA, App\Chain\Solana\SolSite::enabled()).
 *
 *   SOLANA_SITE_DUST_MINT     ĐUST mint shown on the page (Token-2022, 8 decimals). Default: the market's
 *                             (SOLANA_MARKET_DUST_MINT), else the devnet Portal instance's mint.
 *   SOLANA_BUILDERS           true = the drip "Claim" button (claim_drip of the builders program, P1 spec v1). Off until
 *                             the builders program is live on the site's cluster.
 *   SOLANA_BUILDERS_PROGRAM   builders program id (devnet: the separate builders instance BuwUz…).
 *
 * Drip rule (FlovatarInbox.cdc, programs/flovatar/src/builders.rs h_claim_drip): claimable when more than one day passed
 * since the last claim; days = floor(Δt / 86,400); amount = days × (3 + rarityScore) × 0.91447 ĐUST; the last claim is
 * the asset attribute `last_drip` (0 = the distribution start 2023-07-07 22:21:55 UTC).
 */

$mint = trim((string) env('SOLANA_SITE_DUST_MINT', ''));

return [
    'mint' => $mint !== '' ? $mint : (string) env('SOLANA_MARKET_DUST_MINT', 'GoviB1iy2QY5kq9wxw7raKGoAdFc9FHHFsnZaWUpY5C5'),
    'decimals' => 8,

    'claim' => (bool) env('SOLANA_BUILDERS', false),
    'builders_program' => trim((string) env('SOLANA_BUILDERS_PROGRAM', 'BuwUzZezhJSsbQaB1vvcCQiy5GBKW7To7SAnUae1SZkS')),

    'drip' => [
        'start' => 1688768515,      // DRIP_DISTRIBUTION_START (2023-07-07 22:21:55 UTC)
        'rate_e8' => 91447000,      // 0.91447 ĐUST per score point per day
        'day' => 86400,
    ],

    // seconds the read-model answers (stats, rankings, balances) are cached
    'ttl' => (int) env('SOLANA_SITE_DATA_TTL', 60),
];
