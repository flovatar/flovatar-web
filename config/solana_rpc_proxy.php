<?php

/*
 * Browser JSON-RPC proxy of the Solana host (App\Http\Controllers\Solana\RpcProxyController, docs/SOLANA-SITE.md
 * §RPC proxy). Pages on the Solana host never call a public Solana RPC from the browser: the public devnet/mainnet
 * endpoints answer 429 to home IPs ("Could not read your vouchers", Đ0 balance). Instead web3.js `Connection`s point at
 * POST /sol/rpc, which forwards an ALLOWLISTED subset of JSON-RPC to the server's RPC (SOLANA_CHAIN_RPC_URL, Helius;
 * the key never reaches the browser). No WebSocket: pages poll getSignatureStatuses.
 *
 * Registered on every Solana host (SOLANA_SITE_HOST, SOLANA_FUB_HOST while the FUB is active, SOLANA_ISLANDS_HOST while
 * the islands are on) unless SOLANA_RPC_PROXY=false. Limits are per IP.
 */
return [
    'enabled' => (bool) env('SOLANA_RPC_PROXY', true),
    'path' => 'sol/rpc',

    // throttle middleware on the route (every JSON-RPC request, reads and sends) + a separate per-IP budget for
    // sendTransaction (counted inside the controller, cache store)
    'reads_per_minute' => (int) env('SOLANA_RPC_PROXY_READS_PER_MINUTE', 600),
    'sends_per_minute' => (int) env('SOLANA_RPC_PROXY_SENDS_PER_MINUTE', 30),

    'max_body_bytes' => 32768,
    'max_batch' => 10,
    'max_keys' => 100,        // getMultipleAccounts
    'max_signatures' => 256,  // getSignatureStatuses
    'max_filters' => 4,       // getProgramAccounts
    'timeout' => 20,          // seconds per upstream call (getProgramAccounts: 30)
];
