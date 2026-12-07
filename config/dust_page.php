<?php

/*
 * Extra sections of the ĐUST page (/dust, v2 view) that go public when announced (App\Support\DustPage).
 *
 * Each section has its own Stealth mode (config/stealth.php → features):
 *   DUST_PAGE_DESIGLICIOUS_MODE   off | stealth | on   "Spend ĐUST at Desiglicious" (default off)
 *   DUST_PAGE_SOLANA_MARKET_MODE  off | stealth | on   "The ĐUST marketplace" (default off); Solana host only, while its
 *                                                      market (/market, SOLANA_MARKET) runs here
 * stealth = only browsers with the stealth unlock cookie (or an admin wallet session) see the section; everyone else, every
 * static/headless build and the edge cache get the page without it.
 *
 * CTA targets (empty = automatic):
 *   DUST_PAGE_DESIGLICIOUS_URL     default: /fub of this site (the FUB studio, where Desiglicious lives)
 *   DUST_PAGE_SOLANA_MARKET_URL    default: /market of this site
 */
return [
    'desiglicious_url' => trim((string) env('DUST_PAGE_DESIGLICIOUS_URL', '')),
    'solana_market_url' => trim((string) env('DUST_PAGE_SOLANA_MARKET_URL', '')),
];
