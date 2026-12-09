# Flovatar market on Solana (`/market`, `/get-dust`)

Branch `feat/dust-market` (from `feature/solana-integration`). Spec + status: flovatar-solana `docs/DUST-MARKET-SOLANA.md`.
**Off by default** (`SOLANA_MARKET`); host-only (`SOLANA_MARKET_HOST`, default `PORTAL_HOST`).

## What it is
Buy / sell / change price / delist Flovatar Core assets (Flovatars, Flobits, Flobots, Collectibles, Packs; any
collection in `solana_market.collections`) for **ĐUST** (Token-2022) or **SOL**, on **Tensor's Marketplace program**
(`TCMPhJdwDryooaGtiocG1u3xcYbRpiJzb283XfCZsDp`, Apache-2.0, OtterSec + Neodyme audits, same id on devnet and mainnet).
No program of ours. Listings made here are ordinary TCMP listings (they show on tensor.trade); TCMP listings of our
collections made anywhere show here. Treasury = maker broker of listings made here + taker broker of buys made here.

Money per sale (price P, royalty 5%): buyer pays P + 5% + 2%; seller gets P; treasury gets 5% (royalty receiver) +
0.8% (maker broker, our listings) + 0.2% (taker broker, our buys) = **6%**; Tensor Foundation 1%.

## Pieces
| Piece | File |
|---|---|
| Config | `config/solana_market.php` (env list in the header) |
| Routes | `routes/solana-market.php` (registered in `routes/web.php` before the Flow routes) |
| Controller | `app/Http/Controllers/SolanaMarketController.php` (pages + `/market/api/*`) |
| Chain reads | `app/Services/SolanaMarket/Market.php`, `MarketDecoder.php` (Core asset/collection + Royalties, ListState, TcompEvent) |
| Encoder | `resources/js/sol-market/tcmp.mjs` — byte-identical to `@tensor-foundation/marketplace` 1.0.0 (golden vectors `tests/js/fixtures/tcmp-vectors.json` from flovatar-solana `packages/dust-market/scripts/vectors.ts`) |
| Page code | `resources/js/sol-market/index.js` (+ `api.mjs`: API client, amounts, `?mock=1` demo) |
| Views | `resources/views/sol-market/*` (loads `css/sol-islands.css` + `css/sol-market.css`) |
| Tests | `node --test tests/js/sol-market.test.mjs` (9), `phpunit --filter=SolanaMarketTest` (4; real devnet bytes in `tests/Fixtures/sol-market-devnet.json`) |

## How listings are found (no Tensor API, no key)
1. **ĐUST listings**: `getProgramAccounts(TCMP)` with ListState discriminator + `currency` Option tag (offset 82) = 1 +
   mint (offset 83) = ĐUST. Kept when the asset is in our collections.
2. **SOL listings**: each collection's assets (`getProgramAccounts(Core)`, owner bytes only via `dataSlice`); owners off the
   ed25519 curve are fetched; TCMP-owned ListStates = listings (a listed Core asset sits in TCMP escrow).
3. Activity: `getSignaturesForAddress(collection)` → `getTransaction` → TcompEvent of the noop CPI (Maker = list/delist,
   Taker = buy) + outer instruction kind. Edits don't touch the collection account, so price changes don't show there.
Cache: listings 15 s (`SOLANA_MARKET_LISTINGS_TTL`), activity 60 s. Activity cold ≈ 13 s on devnet (40 sequential
`getTransaction`): batch it before mainnet.

## Transactions
One instruction, **legacy message, no lookup table** (Phantom social-login/MPC accounts can sign; 288–689 B). Simulated
via `/market/api/rpc` first. Wallets: Phantom / Solflare / Backpack sign + send; the Privy Solana account signs, the page
POSTs to `/market/api/send` (TxGuard: ≤ 1,232 B, no ALT, every ix TCMP or ComputeBudget, signatures verified; CSRF-exempt).

## Get ĐUST
`/get-dust`: mint address + copy (always). `SOLANA_MARKET_JUPITER=true` **and** mainnet → Jupiter Plugin
(`plugin.jup.ag/plugin-v1.js`, `integrated`, `fixedMint` = ĐUST, no referral). Privy accounts: `enableWalletPassthrough`
+ a minimal wallet-adapter shim (`privyPassthrough`) whose `signTransaction` goes through Privy. **Not verified** (Jupiter
has no devnet; no mainnet transactions in QA). Devnet shows an explanation instead.

## QA (2026-12-06, local serve against devnet)
- Real devnet transactions driven from the page (fake Phantom provider → out-of-band signing with test keys):
  buy SOL `5nQvQsEB…`, list ĐUST `5oLFmftU…`, buy ĐUST `3byxANmu…`, list SOL through `/market/api/send` (Privy path)
  `5HhpkCjM…`, edit `JR1aF8gA…`, delist `2qMSFXDy…`, list `5f2s2zYe…`. All legacy, 0 lookup tables.
- `/market`, `/market/me`, `/market/activity`, `/get-dust`, item pages desktop + phone screenshots.
- Local serve recipe: `~/.hermes/cache/scratch/dm/serve.sh` (env + throwaway Redis for the throttle middleware).
