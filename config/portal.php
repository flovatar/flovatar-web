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
 * The default destination is a Solana account made on the page with Face ID (a Privy embedded wallet):
 *   PORTAL_PRIVY_APP_ID     Privy App ID (PUBLIC: it is sent to the browser). Empty = the page offers Solana wallets only.
 *                           Never put the Privy app SECRET in this site's .env: nothing here needs it.
 *   PORTAL_PRIVY_CLIENT_ID  optional Privy app client id (public).
 *   PORTAL_PRIVY_FUNDING    true = "Add SOL with card or Apple Pay" (Privy funding) for accounts short of SOL. Mainnet
 *                           only: the page never shows it on a test cluster, whatever this says.
 * The account's script is built on its own (npm run portal:privy -> public/js/portal-privy); until it exists the page
 * behaves as if no App ID were set.
 */
return [
    'enabled' => (bool) env('PORTAL_ENABLED', false),
    'host' => strtolower(trim((string) env('PORTAL_HOST', ''))),
    'api_base' => '/'.trim((string) env('PORTAL_API_BASE', '/portal-api'), '/'),
    'image_base' => rtrim((string) env('PORTAL_IMAGE_BASE', ''), '/'),
    'privy' => [
        'app_id' => trim((string) env('PORTAL_PRIVY_APP_ID', '')),
        'client_id' => trim((string) env('PORTAL_PRIVY_CLIENT_ID', '')),
        'funding' => (bool) env('PORTAL_PRIVY_FUNDING', false),
        // where `npm run portal:privy` writes the script and its manifest (public path)
        'dir' => 'js/portal-privy',
    ],
];
