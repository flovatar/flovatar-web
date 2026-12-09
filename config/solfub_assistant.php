<?php

/*
 * Desiglicious assistant panel in the Solana FUB studio (docs/SOLFUB-ASSISTANT.md). Off unless ALL hold:
 *   SOLANA_FUB is active on SOLANA_FUB_HOST with SOLANA_FUB_CLUSTER=devnet (never mainnet/localnet),
 *   SOLANA_FUB_PROGRAM_ID is in SOLFUB_ASSISTANT_PROGRAMS (comma list; empty = the configured devnet FUB program),
 *   the FUB tank ĐUST mint is a valid address: SOLFUB_ASSISTANT_DUST_MINT, empty = SOLANA_MARKET_DUST_MINT,
 *   the draft-grant routes exist (FUB_TOOL_TOKEN, docs/SOLFUB-GRANTS.md),
 *   SOLFUB_DESIGLICIOUS_API_URL is a PUBLIC https base of a Desiglicious devnet API, e.g. https://desig-test.example/api/v1
 *   (sent to the browser; it carries no secret). http is accepted only for a loopback host while APP_ENV is local/testing.
 * Program and mint are public and sent to the browser, which refuses a Desiglicious API or refill plan naming others.
 * There is no token here: the browser signs in to Desiglicious itself (SIWS) and holds that session in memory only.
 */
return [
    'api_url' => trim((string) env('SOLFUB_DESIGLICIOUS_API_URL', '')),
    'programs' => array_values(array_filter(array_map('trim', explode(',', (string) env('SOLFUB_ASSISTANT_PROGRAMS', ''))))),
    'dust_mint' => trim((string) env('SOLFUB_ASSISTANT_DUST_MINT', '')),
];
