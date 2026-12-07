<?php

/*
 * Extra sections of the ĐUST page (/dust, v2 view) that go public when announced (App\Support\DustPage).
 *
 * Each section has its own Stealth mode (config/stealth.php → features):
 *   DUST_PAGE_DESIGLICIOUS_MODE   off | stealth | on   "Spend ĐUST at Desiglicious" (default off)
 *   DUST_PAGE_SOLANA_MARKET_MODE  off | stealth | on   "The ĐUST marketplace" (default off); on the Flow host it also
 *                                                      needs SOLANA_POINTERS, on the Solana host its market (/market)
 * stealth = only browsers with the stealth unlock cookie (or an admin wallet session) see the section; everyone else, every
 * static/headless build and the edge cache get the page without it.
 *
 * CTA targets (empty = automatic):
 *   DUST_PAGE_DESIGLICIOUS_URL     default: the FUB studio on the Solana site (Flow host with SolanaPointers on), else
 *                                  /fub on this site
 *   DUST_PAGE_SOLANA_MARKET_URL    default: <Solana site>/market (/market of this site on the Solana host)
 */
return [
    'desiglicious_url' => trim((string) env('DUST_PAGE_DESIGLICIOUS_URL', '')),
    'solana_market_url' => trim((string) env('DUST_PAGE_SOLANA_MARKET_URL', '')),
];
