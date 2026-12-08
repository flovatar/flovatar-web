<?php

/*
 * Navigation between the two chain sites (docs/SOLANA-SITE.md §Between the hosts, App\Support\CrossChain). Only used
 * while a Solana host is configured (SOLANA_SITE_HOST); the Flow host's pages stay byte-identical.
 *
 *   SOLANA_SITE_WELCOME      true (default) = first visit of the Solana host shows a thin banner ("You're on Flovatar
 *                            Solana…"), dismissed once per browser (localStorage).
 *   SOLANA_SITE_REDIRECTS    true (default) = an item / collection link whose address belongs to the OTHER chain
 *                            (0x… Flow address on the Solana host, base58 Solana address on the Flow host) answers
 *                            302 to the same path on the other host (the item id is the same on both chains).
 *   SOLANA_SITE_CANONICAL    flow (default) | self. Canonical of generic Solana-host pages: the same path on the Flow
 *                            site until the public launch (plan §3 SEO), or the Solana host itself. Item pages can set
 *                            their own (the host where the item lives) with CrossChain::setCanonical().
 */

return [
    'welcome' => (bool) env('SOLANA_SITE_WELCOME', true),
    'redirects' => (bool) env('SOLANA_SITE_REDIRECTS', true),
    'canonical' => strtolower(trim((string) env('SOLANA_SITE_CANONICAL', 'flow'))) === 'self' ? 'self' : 'flow',

    // path prefixes whose LAST segment is an owner address (item pages and collections, routes/web.php)
    'address_paths' => [
        'flovatars/*/*', 'flobots/*/*', 'collectibles/*/*', 'components/*/*', 'dust/accessories/*/*',
        'collection/*', 'transactions/*',
    ],

    // Solana host /sitemap.xml (App\Http\Controllers\SolanaSeoController): public pages of the Solana site, only once
    // SOLANA_SITE_NOINDEX is off (404 until then). Flow-only paths (solana_site.flow_only) are dropped; /islands, /fub and
    // /market are added when they are served on this host. Item pages: W2's data pages (later).
    // "More" menu of the Solana host's v2 navigation (partials/v2/navigation-solana): brand styleguide + DAO = the Squads
    // multisig (notes: 5m1B… multisig, vault B8Gz…). Squads app link = /squads/<multisig address>/home.
    'brand_url' => env('SOLANA_NAV_BRAND_URL', 'https://brand.flovatar.com/'),
    'dao_url' => env('SOLANA_NAV_DAO_URL', 'https://app.squads.so/squads/5m1BzEbH6WPhwh8jfkP6J6pbbFErd6eJQiwun2RkWx4a/home'),

    'sitemap' => ['/', 'showroom', 'get-started', 'dust', 'story', 'privacy'],
];
