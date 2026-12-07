# The Solana site (one codebase, chain picked by the host)

`solana.flovatar.com` is the Solana side of Flovatar, served by the same Laravel app as the Flow site. The chain of a
request comes from its **host**: a configured Solana host → `solana`, every other host → `flow`. Plan:
`flovatar-kb/notes/solana-site-PLAN.md` (§2 option A, §3 UX). This page covers phase **F1** (the v2 shell on the Solana
host); reading/indexing, wallets, equip, market and builders come in later phases.

## Switches (`config/solana_site.php`)

| `.env` | Default | Meaning |
|---|---|---|
| `SOLANA_SITE_HOST` | empty | Solana host(s), comma separated (first = canonical). **Empty = no Solana host: every request is Flow and nothing changes.** |
| `SOLANA_SITE_URL` | `https://<first host>` | origin used for links from the Flow host to the Solana host |
| `SOLANA_SITE_FLOW_URL` | testnet → `https://testnet.flovatar.com`, else `https://flovatar.com` | origin used for links from the Solana host to the Flow host |
| `SOLANA_SITE_V2` | `true` | the Solana host always renders the v2 design (`SITE_V2_MODE` is ignored there) |
| `SOLANA_SITE_NOINDEX` | `true` | `<meta name="robots" content="noindex, nofollow">` + `X-Robots-Tag: noindex, nofollow` on every Solana-host response |
| `SOLANA_HOME_V2` | `false` | `false`: `/` of the Solana host stays the **Portal** (needs `PORTAL_ENABLED=true` + `PORTAL_HOST` = the Solana host); the Portal is also at `/portal`. `true`: `/` is the v2 homepage leading with the Portal, the Portal lives at `/portal` only |
| `SOLANA_SITE_FLOW_PILL` | `false` | also show the chain pill on the Flow host (changes the Flow pages; leave off until launch) |
| `SOLANA_SITE_FLOW_ONLY` | see below | comma list of `Request::is()` patterns that only exist on Flow (replaces the default list) |

Default Flow-only list: `treasure-hunting`, `pack/login` (Dapper / Flow Wallet pack login), `fub-sale`, `land-sale`,
`fub-test`, `evm` (Flow EVM gallery), `pack-rewind*`, `terrakit/check*`.

After changing them: `php artisan config:cache && php artisan route:cache`, reload FPM (routes read `SOLANA_HOME_V2`).

Typical Solana deploy (F1, Portal still the home): `SOLANA_SITE_HOST=solana.flovatar.com`, `PORTAL_ENABLED=true`,
`PORTAL_HOST=solana.flovatar.com`. Switching the homepage (planned ~23 Dec 2026): `SOLANA_HOME_V2=true` + route cache.

## How it is wired

- `App\Support\Chain`: `current()`, `isSolana()`, `isFlow()`, `forHost()`, `cacheKey()` (Flow keys unchanged, Solana keys
  get `sol:`; used by the homepage picks), cross-chain URLs (`samePageOnOtherChain()`, `samePageOnFlow()`, `portalUrl()`).
  Console and static (headless) builds have no request → `flow`.
- `App\Http\Middleware\ChainContext` (global stack, right after `TrustProxies`, so the host is the forwarded one): sets
  the request attribute `chain` and adds the `X-Robots-Tag` on the Solana host. (This app still uses `App\Http\Kernel`,
  not the Laravel 11 `bootstrap/app.php` middleware API, so that is where it is registered.)
- `App\Http\Middleware\FlowOnlyOnSolana` (end of the `web` group): on the Solana host a Flow-only path renders
  `v2/flow-only` ("This feature lives on Flow" + a button to the same path and query on the Flow host); non-GET requests
  get `409 {"error":"flow_only","url":…}`.
- `SiteV2::active()` is `true` on the Solana host (`SOLANA_SITE_V2`); `SiteV2::bodyClass()` adds `chain-solana` there.
- Chain pill: `partials/v2/chain-pill.blade.php`, included by `partials/v2/navigation` between the nav list and the
  account menu (outside `ul.nav`, so it stays in the top bar on phones). A `<details>` element: works without JS, Alpine
  only closes it on outside click / Esc. Menu: "Same page on Flow/Solana" (same path + query on the other host) and
  "Bring your items → Portal". Styles: `resources/scss/v2/_chain.scss`; accent token `--v2-chain` (`_tokens`: Flow green
  `--v2-flow`, overridden to `--v2-solana` #9945FF under `.site-v2.chain-solana`).
- Homepage with `SOLANA_HOME_V2=true`: the `home` route + `home-v2` view; on the Solana host the hero and closing calls
  to action point at `/portal` and the Portal band (`partials/v2/home-portal`) follows the stage (only while the Portal
  is enabled).
- noindex also in `layouts/guest` and `login` (`Chain::noindex()`). The Portal and the Solana Islands/FUB pages have their
  own documents and already carry `noindex` off mainnet; the header covers them on the Solana host in any case.

## Flow host guarantee

With the Solana host configured or not, and with `SOLANA_HOME_V2` on or off, the Flow host renders byte-identical pages
and headers (`tests/Feature/SolanaSiteTest.php`, plus a cross-tree comparison against the base branch done for F1). Every
markup change sits behind a column-0 `@if(...)` so the off path emits exactly the old bytes.

## Tests

`php artisan test --filter=SolanaSiteTest` (host → chain, cache keys, Flow byte-identity, forced v2, pill markup and
placement, noindex meta + header and their flags, Portal on `/` and `/portal`, `SOLANA_HOME_V2`, Flow-only pages).

## Not in F1

Wallet button that says what it connects ("Connect Solana wallet"), first-visit banner, deep-link redirects between
hosts, per-host canonical/sitemaps and static builds for the Solana host, Islands/FUB inside the v2 navigation (track W1).

## F2 + F4: Solana data pages, read layer, indexer, owner tools (`SOLANA_SITE_DATA`)

Off by default. With `SOLANA_SITE_DATA=true` (and `SOLANA_SITE_HOST` set) the Solana host serves these paths itself
(`routes/solana-site.php`, registered by `App\Chain\Solana\SolSite::routes()` before the Flow routes, Solana host only;
the Flow host keeps every Flow route and page, `tests/Feature/SolanaDataTest.php`):

| Path (Solana host) | What |
|---|---|
| `/showroom`, `/showroom/flobot`, `/showroom/dust-collectible` | the whole collection (Luca Q4 a): Flow tables LEFT JOIN `sol_assets`, plus Solana-only items; badge **On Solana / On Flow** per card; chain filter all / solana / flow with counts; search (# or name), sort, pages. Plain GET links (no JS, cacheable). |
| `/flovatars/{id}[/{addr}]`, `/flobots/{id}[/{addr}]`, `/components/{id}[/{addr}]` | item read live from its PDA `["asset", kind, id]`: art, worn Flobits per slot, traits, owner, explorer link. Not on Solana → "On Flow" card (Flow page + Portal). |
| `/sol/image/flovatar/{id}.svg` | the Flovatar as it looks on Solana: Flow face (`flovatars.svg`) + the Flobits worn **on Solana**, Flow's layer order |
| `/collection/{base58}` | a Solana wallet (DAS + raw reads), hosts with their slots; **"Still on Flow: N → Portal"** for `?flow=0x…` (remembered per browser). A `0x…`/name still reaches the Flow collection routes. |
| `/my-collection` | connect → `/collection/{address}` |
| `/sol/api/showroom`, `/sol/api/item/{kind}/{id}`, `/sol/api/wallet/{addr}` | JSON of the same reads (`?fresh=1` skips the 15 s cache) |
| `POST /sol/api/rpc` | read-only RPC proxy (blockhash, simulate, statuses, accounts) — the keyed URL stays on the server |
| `POST /sol/api/send` | broadcast for sign-only accounts (Privy): `App\Chain\Solana\TxGuard` = signed, ≤ 1,232 B, no ALT, only flovatar program / mpl-core / ComputeBudget |
| `POST /sol/api/webhook` | Helius webhook (raw or enhanced); `Authorization` = `SOLANA_CHAIN_WEBHOOK_SECRET`, else 404 |

**Env** (`config/solana_chain.php`): `SOLANA_SITE_DATA`, `SOLANA_CHAIN_CLUSTER` (devnet), `SOLANA_CHAIN_RPC_URL` **or**
`SOLANA_CHAIN_HELIUS_KEY_FILE` (file holding a Helius URL/key: the key is read at runtime, the cluster's Helius host
is used; never commit either), `SOLANA_CHAIN_FLOVATAR_PROGRAM` (devnet default = the **portal instance** `5x55…`, the
one with the crossed assets and the typed-slot category map; `xKLZ…` on devnet has no category map, so equip there
fails), `SOLANA_CHAIN_COLLECTIONS` (JSON, mainnet), `SOLANA_CHAIN_ART_HOST` (template/Flow art host; devnet crossings
come from Flow testnet → `https://testnet.flovatar.com`; when set, template names from this DB are not shown because
the ids differ), `SOLANA_CHAIN_WEBHOOK_SECRET`, `SOLANA_CHAIN_DAS` (force DAS on/off; default auto = Helius URL).

**Read layer** `app/Chain/Solana/`: `SolanaRpc` (URL resolution, DAS flag), `Addresses` (PDAs: asset, equip, catmap;
collection ↔ kind), `AssetData` (one shape from DAS or raw Core bytes; `eq:<flobit>` = template), `ChainReader`
(collection / wallet / asset reads; DAS confirmed by raw accounts because DAS keeps burned assets), `CategoryMap`
(on-chain map → slot, wear rules), `Reader` (item, wallet, still-on-Flow counts; every live read also upserts the
index), `Showroom`, `Art`, `Indexer`, `TxGuard`, `SolSite`.

**Indexer v1** (tables from `2026_12_07_200001_create_sol_chain_tables`, additive): `sol_assets` (address unique,
`(kind, flow_id)` unique = the flow_id ↔ mint map, owner, holder wallet|equip|listing, equip_host, attrs, burnt),
`sol_equips` (host, slot, Flobit, template), `sol_listings` (F5), `sol_events` (signature, type, asset). Feed:
`php artisan sol:backfill [--kind=] [--listings]` (idempotent; run after deploy and on a schedule) + the webhook
(touched accounts re-read from chain; mints and burns included) + self-healing writes from item reads.
Helius webhook to create (owner step, paid plan): type raw (or enhanced), account addresses = the flovatar program,
the 5 collections and TCMP, URL `https://<solana host>/sol/api/webhook`, authHeader = `SOLANA_CHAIN_WEBHOOK_SECRET`.

**Owner tools (F4)** `resources/js/sol-site/` (bundle `js/sol-site.js` + `css/sol-site.css`): on an item page the
connected owner gets, per slot, **Equip / Change (swap) / Remove**, a visual Flobit picker (only the Flobits whose
template fits that slot and series, from the on-chain map; others greyed with the reason) and a two-step **Gift**.
Transactions: `equip_host` / `unequip_host` (swap = `prev_flobit`, Flow's `setX` semantics) and mpl-core `TransferV1`;
one instruction + compute limit, v0 **without lookup table**, owner pays; simulated through `/sol/api/rpc` first;
program errors shown as sentences. Sizes: equip/unequip 569 B, swap 601 B, gift 316 B.
Wallet: `window.FlovatarWallet` (track W1) `{connect, disconnect, address, signMessage, signAndSend(tx) → signature}`
+ window event `sol-wallet-change` (W1 landed in `feature/solana-site-w1`: `public/js/sol-wallet.js`, loaded before
app.js, `signAndSend` signs, broadcasts and waits for confirmation); without W1's script `wallet.mjs` installs a
stand-in over the injected Phantom / Solflare / Backpack providers (no Privy). For Privy accounts the relay
`/sol/api/send` (TxGuard) is available.

Tests: `php artisan test --filter=SolanaDataTest` (routing per host + flag, Flow host unchanged, PDAs + category map,
showroom union/filter/search/sort, live item + index healing + Solana art, collection + still-on-Flow + wallet API,
backfill + webhook with the real swap transaction, TxGuard + send/rpc), `node --test tests/js/sol-site.test.mjs`
(builders byte-for-byte equal to the devnet transactions the page produced). Fixture: real devnet bytes
`tests/Fixtures/sol-site-devnet.json` (public chain data).
