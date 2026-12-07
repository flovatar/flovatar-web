<?php

/*
 * Wallet + sign-in on the Solana host (docs/SOLANA-SITE.md §Wallet, App\Support\SolanaLogin, resources/js/sol-wallet).
 * Only read on the Solana host (SOLANA_SITE_HOST); the Flow host never uses these values.
 *
 *   SOLANA_WALLET_CLUSTER   devnet (default) | mainnet | testnet | localnet. SIWS "Chain ID" and the cluster the page sends
 *                           transactions to. Default: the FUB cluster (SOLANA_FUB_CLUSTER), else devnet.
 *   SOLANA_WALLET_RPC       JSON-RPC URL the BROWSER uses to send/confirm signed transactions. Public by design: never
 *                           put a keyed RPC URL here (the page shows it). Default: the public endpoint of the cluster.
 *   SOLANA_WALLET_LOGIN_TTL seconds a sign-in message stays valid (default 600).
 *   SOLANA_WALLET_EMAIL     true (default) = offer the Solana account (Privy email) when the Privy App ID and the built
 *                           portal-privy script exist (App\Support\PortalPrivy::boot()); false = extension wallets only.
 */

$cluster = strtolower(trim((string) env('SOLANA_WALLET_CLUSTER', env('SOLANA_FUB_CLUSTER', 'devnet'))));
$publicRpc = [
    'mainnet' => 'https://api.mainnet-beta.solana.com',
    'mainnet-beta' => 'https://api.mainnet-beta.solana.com',
    'testnet' => 'https://api.testnet.solana.com',
    'localnet' => 'http://127.0.0.1:8899',
    'localhost' => 'http://127.0.0.1:8899',
];

return [
    'cluster' => $cluster,
    'rpc' => trim((string) env('SOLANA_WALLET_RPC', '')) ?: ($publicRpc[$cluster] ?? 'https://api.devnet.solana.com'),
    'login_ttl_seconds' => (int) env('SOLANA_WALLET_LOGIN_TTL', 600),
    'email' => (bool) env('SOLANA_WALLET_EMAIL', true),
    'explorer' => 'https://explorer.solana.com',
    // test deploys (APP_BANNER set): the bottom banner text on the Solana host; empty = "TESTNET - Solana <cluster>, …"
    'banner' => (string) env('SOLANA_SITE_BANNER', ''),
];
