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

    /*
     * Account menu, /wallet page and "Add SOL" (docs/SOLANA-SITE.md §Wallet page, App\Chain\Solana\WalletKit):
     *   SOLANA_WALLET_PAGE      true (default) = /wallet (balances, tokens, Send SOL / ĐUST) + its relay routes.
     *   SOLANA_WALLET_FUNDING   auto (default) | privy | faucet | off. auto: mainnet + Privy funding configured
     *                           (PORTAL_PRIVY_APP_ID + PORTAL_PRIVY_FUNDING=true) = Privy's card / Apple Pay / exchange
     *                           screen; a test cluster = the free test-SOL faucet below; mainnet without Privy funding =
     *                           the address + "buy in your wallet app". Privy card funding never runs on a test cluster.
     *   SOLANA_WALLET_FAUCET_KEY_FILE  optional keypair file (solana-keygen JSON) that pays the test SOL; without it (or
     *                           while it is empty) the server's RPC requestAirdrop is used. Devnet only (genesis hash).
     *   SOLANA_WALLET_EXTRA_DUST_MINTS comma list of other ĐUST test mints shown on test clusters only; default = the
     *                           market's mint (SOLANA_MARKET_DUST_MINT) when it differs from the site's.
     */
    'page' => (bool) env('SOLANA_WALLET_PAGE', true),
    'funding' => strtolower(trim((string) env('SOLANA_WALLET_FUNDING', 'auto'))),
    'faucet' => [
        'key_file' => trim((string) env('SOLANA_WALLET_FAUCET_KEY_FILE', '')),
        'default_lamports' => 50_000_000,   // 0.05 SOL when the page does not know what the action needs
        'cap_lamports' => 100_000_000,      // at most 0.1 SOL per drop (same as the Portal's faucet)
        'enough_lamports' => 1_000_000_000, // a wallet holding 1 SOL or more gets nothing
        'per_address' => (int) env('SOLANA_WALLET_FAUCET_PER_ADDRESS', 3),            // drops per address per 24 h
        'daily_lamports' => (int) env('SOLANA_WALLET_FAUCET_DAILY_LAMPORTS', 1_000_000_000), // all addresses, 24 h
        'per_ip' => (int) env('SOLANA_WALLET_FAUCET_PER_IP', 6),                       // drops per IP per 24 h
    ],
    'extra_dust_mints' => env('SOLANA_WALLET_EXTRA_DUST_MINTS'),
];
