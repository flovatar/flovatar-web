<?php

/*
 * Pointers from the Flow site to the Solana side (App\Support\SolanaPointers): the chain pill in the navigation (Go to the
 * Solana side / Visit the Portal), the "now lives on the other side" panel on /islands and /fub (Flow host, only for
 * requests that can see those features) and the notice bar on the builders.
 *
 *   SOLANA_POINTERS      false (default) = none of it; every page renders as before. true = pointers on (testnet first).
 *   SOLANA_POINTERS_URL  origin of the Solana site for the links (default https://solana.flovatar.com). SOLANA_SITE_URL /
 *                        SOLANA_SITE_HOST (config/solana_site.php) win when set.
 *   SOLANA_PORTAL_URL    "Visit the Portal" from the Flow host. Default https://solana.flovatar.com/ (the Portal is the
 *                        root page of the deployed Solana site today); empty = <Solana site>/portal.
 *   PORTAL_LOCK_ADDRESSES  comma-separated Flow accounts that hold the items crossed through the Portal (keys revoked;
 *                        App\Support\PortalLocks: "crossed to the other side" panel, lock collection header, "On Solana"
 *                        badges, no Flow sale). Unset = lock_defaults of FLOW_NETWORK (services.flow.network).
 */

return [
    'enabled' => (bool) env('SOLANA_POINTERS', false),
    'url' => rtrim(trim((string) (env('SOLANA_POINTERS_URL') ?: 'https://solana.flovatar.com')), '/'),
    'portal_url' => trim((string) env('SOLANA_PORTAL_URL', 'https://solana.flovatar.com/')),
    'lock_addresses' => env('PORTAL_LOCK_ADDRESSES'),
    'lock_defaults' => [
        // LOCK (portal v1) + LOCK2 (portal v2)
        'testnet' => ['0x3faaefee0a8ab9b0', '0xdbcd56331b70b96f'],
        // LOCK2, signed by Luca 2026-12-06 (tx 52bc62ae…)
        'mainnet' => ['0x0e9a3299e5ab890d'],
    ],
];
