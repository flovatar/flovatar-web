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
 */

return [
    'enabled' => (bool) env('SOLANA_POINTERS', false),
    'url' => rtrim(trim((string) (env('SOLANA_POINTERS_URL') ?: 'https://solana.flovatar.com')), '/'),
    'portal_url' => trim((string) env('SOLANA_PORTAL_URL', 'https://solana.flovatar.com/')),
];
