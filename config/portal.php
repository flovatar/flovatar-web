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
 */
return [
    'enabled' => (bool) env('PORTAL_ENABLED', false),
    'host' => strtolower(trim((string) env('PORTAL_HOST', ''))),
    'api_base' => '/'.trim((string) env('PORTAL_API_BASE', '/portal-api'), '/'),
    'image_base' => rtrim((string) env('PORTAL_IMAGE_BASE', ''), '/'),
];
