<?php

/*
 * Flovatar market on Solana (docs/SOLANA-MARKET.md, App\Http\Controllers\SolanaMarketController): buy and sell Flovatar
 * Core assets for ĐUST or SOL on the Solana host, on top of Tensor's audited open-source Marketplace program (TCMP,
 * Apache-2.0, OtterSec + Neodyme audits; same id on devnet and mainnet). No program of ours: listings made here are
 * ordinary Tensor listings (visible on tensor.trade), and TCMP listings of our collections made elsewhere show here.
 * The treasury is the maker broker of listings made here and the taker broker of purchases made here (Tensor gives
 * brokers 1% of the 2% taker fee), on top of the 5% Core royalty that TCMP always pays in full.
 *
 * Off by default: without SOLANA_MARKET=true no route, markup or script of these pages exists.
 *   SOLANA_MARKET             true = /market, /market/*, /get-dust on SOLANA_MARKET_HOST
 *   SOLANA_MARKET_HOST        default: first SOLANA_SITE_HOST, else PORTAL_HOST (solana.flovatar.com)
 *   SOLANA_MARKET_SOURCE      chain (default) | index (sol_listings, docs/SOLANA-SITE.md §F5)
 *   SOLANA_MARKET_RPC_URL     server-side keyed RPC (default SOLANA_ISLANDS_RPC_URL); never sent to the browser
 *   SOLANA_MARKET_CLUSTER     devnet (default) | mainnet-beta
 *   SOLANA_MARKET_DUST_MINT   ĐUST mint (Token-2022, 8 decimals); devnet default = the portal instance's
 *   SOLANA_MARKET_TREASURY    broker address (Squads vault on mainnet); devnet default = the portal treasury
 *   SOLANA_MARKET_COLLECTIONS optional JSON {"<collection address>": "<kind>"} overriding the devnet portal set below
 *   SOLANA_MARKET_TRADING     true (default) = on-site list/buy/delist; false = read-only market with "Buy on Tensor" links
 *   SOLANA_MARKET_JUPITER     true = the Jupiter Plugin on /get-dust (mainnet only; Jupiter has no devnet)
 */
$collections = json_decode((string) env('SOLANA_MARKET_COLLECTIONS', ''), true);

return [
    'enabled' => (bool) env('SOLANA_MARKET', false),
    // default host: the first Solana site host (config/solana_site.php), else the Portal host
    'host' => strtolower(trim((string) env('SOLANA_MARKET_HOST', trim(explode(',', (string) env('SOLANA_SITE_HOST', ''))[0]) ?: env('PORTAL_HOST', '')))),
    // empty = the Solana site's RPC (config/solana_chain.php: SOLANA_CHAIN_RPC_URL or the Helius key file)
    'rpc_url' => (string) env('SOLANA_MARKET_RPC_URL', env('SOLANA_ISLANDS_RPC_URL', '')),
    // where /market reads listings: 'chain' = the gPA / escrow scan (always right, slow on mainnet); 'index' = the
    // sol_listings table kept by sol:backfill --listings + the webhook (falls back to the scan when the index is empty
    // or older than index_max_age seconds)
    'source' => (string) env('SOLANA_MARKET_SOURCE', 'chain'),
    'index_max_age' => (int) env('SOLANA_MARKET_INDEX_MAX_AGE', 900),
    'cluster' => (string) env('SOLANA_MARKET_CLUSTER', 'devnet'),
    'trading' => (bool) env('SOLANA_MARKET_TRADING', true),
    'jupiter' => (bool) env('SOLANA_MARKET_JUPITER', false),
    // origin of the Flow-side art (Flobit templates, Flobot / Collectible renders); '' = this site (the Solana host
    // shares the testnet site/DB). Mainnet: https://flovatar.com
    'art_host' => rtrim((string) env('SOLANA_MARKET_ART_HOST', ''), '/'),

    'program' => 'TCMPhJdwDryooaGtiocG1u3xcYbRpiJzb283XfCZsDp',
    'dust' => [
        'mint' => (string) env('SOLANA_MARKET_DUST_MINT', 'GoviB1iy2QY5kq9wxw7raKGoAdFc9FHHFsnZaWUpY5C5'),
        'decimals' => 8,
        'token_program' => 'TokenzQdBNbLqP5VEhdkAS6EPFLC1PHnBqCXEpPxuEb',
    ],
    'treasury' => (string) env('SOLANA_MARKET_TREASURY', 'GR9uhyR8ohS7Xz7B3AZhrdUCtqxCGAAZiQsRULX6bkdh'),

    // collection address => kind (the portal devnet instance 5x55…; mainnet: the wave-1 collections)
    'collections' => is_array($collections) && $collections ? $collections : [
        'GrrGfMfdi73js8m5xzKymEK78GUp1ndzMmGka4X4SUmg' => 'flovatar',
        '3HpAwe1LEVgExEi9W6DrUcxVxAUjgdvCSSuGBMGrRbeh' => 'flobit',
        'BX2RrKkyCwoceobyTzyK2UXGtYbyqKysY3sMgzdcS3PL' => 'flobot',
        '6avCnDHrsd84LqdRfngtR8hniCpx7Wo6CVm2SrrmkdeG' => 'collectible',
        '8kzYkPtQhi6DXCQx86GKiztAnAPYSG7UwgL5uaE2FXLF' => 'pack',
    ],
    'kinds' => ['flovatar' => 'Flovatars', 'flobit' => 'Flobits', 'flobot' => 'Flobots', 'collectible' => 'Stardust Collectibles', 'pack' => 'Packs', 'island' => 'Islands'],

    // cache seconds of the listings scan (devnet small; mainnet: the scan reads every asset owner of each collection)
    'listings_ttl' => (int) env('SOLANA_MARKET_LISTINGS_TTL', 15),
    'activity_ttl' => (int) env('SOLANA_MARKET_ACTIVITY_TTL', 60),
];
