<?php

/*
 * The Portal: one-way Flow -> Solana migration page (docs/PORTAL.md, App\Http\Controllers\PortalController).
 *
 * Off by default: without PORTAL_ENABLED=true no route, markup or script of the portal exists.
 *   PORTAL_ENABLED    true = the page is served at /portal on every host of the site
 *   PORTAL_HOST       host whose "/" IS the portal (e.g. solana.flovatar.com); every other path of that host is the
 *                     normal site. Empty = /portal only.
 *   PORTAL_API_BASE   path (same origin) of the portal service API; nginx proxies it to the service (port 8920).
 *   PORTAL_IMAGE_BASE origin for the item images (/api/image/...). Empty = this site. Only useful for local work.
 *
 * The default destination is a Solana account made on the page with an email code (a Privy embedded wallet; Face ID /
 * passkey is only an optional extra):
 *   PORTAL_PRIVY_APP_ID     Privy App ID (PUBLIC: it is sent to the browser). Empty = the page offers Solana wallets only.
 *                           Never put the Privy app SECRET in this site's .env: nothing here needs it.
 *   PORTAL_PRIVY_CLIENT_ID  optional Privy app client id (public).
 *   PORTAL_PRIVY_LOGIN_METHODS  comma list of sign-in methods: email (default), google, apple, discord, twitter. Each
 *                           one must ALSO be enabled in the Privy dashboard. The pages render buttons for email only
 *                           for now; the list is handed to Privy (PrivyProvider loginMethods).
 *   PORTAL_PRIVY_FUNDING    true = "Add SOL with card or Apple Pay" (Privy funding) for accounts short of SOL. Mainnet
 *                           only: the page never shows it on a test cluster, whatever this says.
 * The account's script is built on its own (npm run portal:privy -> public/js/portal-privy); until it exists the page
 * behaves as if no App ID were set.
 *
 * Devnet rehearsal (App\Support\PortalMode, docs/PORTAL.md § Rehearsal): proof of ownership on Flow MAINNET instead of a
 * lock transaction, copies minted on Solana devnet. Both keys are needed; any other combination = the normal Portal.
 *   PORTAL_MODE           lock (default) | rehearsal
 *   PORTAL_FLOW_NETWORK   the Flow network the Portal reads and signs on. Empty = the site's FLOW_NETWORK. Rehearsal
 *                         requires mainnet (FCL on the page is re-pointed at mainnet; the rest of the site keeps its own).
 *   PORTAL_FLOW_SITE      "View on Flow" for the Portal's Flow network (default https://flovatar.com).
 */
return [
    'enabled' => (bool) env('PORTAL_ENABLED', false),
    'mode' => strtolower(trim((string) env('PORTAL_MODE', 'lock'))),
    'flow_network' => strtolower(trim((string) env('PORTAL_FLOW_NETWORK', ''))),
    'flow_site' => rtrim(trim((string) (env('PORTAL_FLOW_SITE') ?: 'https://flovatar.com')), '/'),
    // FCL on the Portal page when its Flow network is not the site's (rehearsal): public values only (they ship to the
    // browser). Flow Wallet + Dapper only; Blocto (shut down, still listed by FCL Discovery) excluded.
    'fcl' => [
        'mainnet' => [
            'accessNode' => 'https://rest-mainnet.onflow.org',
            'discoveryWallet' => 'https://fcl-discovery.onflow.org/authn',
            'discoveryAuthnEndpoint' => 'https://fcl-discovery.onflow.org/api/authn',
            // FCL Discovery has no "only these": `include` adds opt-in wallets, `exclude` hides the rest it would list
            // (Blocto: shut down; NuFi + Ledger: not part of the Portal's Flow Wallet + Dapper lineup). onflow/fcl-discovery
            // data/wallets/<id>/<id>.ts holds the addresses.
            'include' => ['0x33f75ff0b830dcec', '0xead892083b3e2c6c'],
            'exclude' => ['0x55ad22f01ef568a1', '0x95b85a9ef4daabb1', '0xe5cd26afebe62781'],
            // the `0xName` aliases the site's Cadence scripts import (same keys as resources/js/bootstrap.js)
            'contracts' => [
                '0xFungible' => '0xf233dcee88fe0abe',
                '0xNonFungible' => '0x1d7e57aa55817448',
                '0xFlowToken' => '0x1654653399040a61',
                '0xFlovatar' => '0x921ea449dffec68a',
                '0xComponent' => '0x921ea449dffec68a',
                '0xTemplate' => '0x921ea449dffec68a',
                '0xPack' => '0x921ea449dffec68a',
                '0xMarketplace' => '0x921ea449dffec68a',
                '0xFindProfile' => '0x097bafa4e0b48eef',
                '0xFind' => '0x097bafa4e0b48eef',
                '0xMetadataViews' => '0x1d7e57aa55817448',
                '0xStorefront2' => '0x4eb8a10cb9f87357',
                '0xDuc' => '0xead892083b3e2c6c',
                '0xFut' => '0xead892083b3e2c6c',
                '0xTokenForwarding' => '0xe544175ee0461c4b',
                '0xDapperMerchant' => '0x8a86f18e0e05bd9f',
                '0xHybridCustody' => '0xd8a7e05a7ac670c0',
            ],
        ],
    ],
    'host' => strtolower(trim((string) env('PORTAL_HOST', ''))),
    'api_base' => '/'.trim((string) env('PORTAL_API_BASE', '/portal-api'), '/'),
    'image_base' => rtrim((string) env('PORTAL_IMAGE_BASE', ''), '/'),
    'privy' => [
        'app_id' => trim((string) env('PORTAL_PRIVY_APP_ID', '')),
        'client_id' => trim((string) env('PORTAL_PRIVY_CLIENT_ID', '')),
        'funding' => (bool) env('PORTAL_PRIVY_FUNDING', false),
        // App\Support\PortalPrivy::loginMethods() filters it (email, google, apple, discord, twitter)
        'login_methods' => (string) env('PORTAL_PRIVY_LOGIN_METHODS', 'email'),
        // where `npm run portal:privy` writes the script and its manifest (public path)
        'dir' => 'js/portal-privy',
    ],
];
