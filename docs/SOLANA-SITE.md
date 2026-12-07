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

## Wallet and sign-in (F3)

On the Solana host the v2 navigation has **"Connect Solana wallet"** instead of the Flow "Sign up / Connect wallet" and
the Flow account menu (`partials/v2/sol-wallet.blade.php`, column-0 `@if(Chain::isSolana())`, so the Flow host is
unchanged). The picker offers, in this order: the Solana account made with an **email code** (Privy embedded wallet, the
Portal's own package; only when `PORTAL_PRIVY_APP_ID` is set and `npm run portal:privy` has built
`public/js/portal-privy/`), the **detected wallets** (Wallet Standard: Phantom, Solflare, Backpack and any other Solana
wallet; the old injected providers as a fallback), then install / open-in-app links for the missing ones.

Connecting also **signs in** (Sign In With Solana, free, no transaction): `GET /api/v2/auth/nonce?address=` → the wallet
signs the message → `POST /api/v2/auth/login {address, signature}` → Laravel session. A refused signature leaves the
wallet connected but "not verified", and the account menu shows **"Verify wallet (free signature)"**. The message carries
only SIWS spec fields (Phantom refuses others): `<host[:port]> wants you to sign in with your Solana account:`, address,
statement, `URI` (page origin), `Version: 1`, `Chain ID` (cluster), `Nonce`, `Issued At`. The page checks the message
(host, origin, address, cluster, fields, age) before it asks the wallet to sign. Server (`App\Support\SolanaLogin`):
nonce in the session, bound to address + origin, single-use, `SOLANA_WALLET_LOGIN_TTL` (600 s); ed25519 check with
sodium. The same sign-in also opens the FUB studio session (`solfub.wallet`).

`/api/v2/auth/*` on the Solana host = SIWS (`Api\V2\SolanaAuthController`); on the Flow host the FCL login is unchanged.
`me` → `{chain: 'solana', authenticated, address}`. A Flow login never counts as a Solana login and vice versa.

Users: additive migration `2026_12_07_400001_add_chain_to_users` → `users.chain` (NULL = Flow, `solana`) and
`users.sol_address` (unique, `utf8mb4_bin` on MySQL: base58 is case-sensitive). `users.email` of a Solana user is
`sol:` + sha256(address), never a Flow address. Until the migration runs, login answers 503.

### `window.FlovatarWallet` (one API for every Solana-host page)

`public/js/sol-wallet.js` (`resources/js/sol-wallet`, loaded by the layout on the Solana host only, before app.js):

| | |
|---|---|
| `connect(id?, {signIn = true})` | no id: opens the picker, resolves with the address once signed in (rejects when the picker is closed) |
| `disconnect()` | wallet + server session |
| `address`, `signedIn`, `walletName`, `snapshot()` | state; `on('change', cb)` and the window event `sol-wallet-change` |
| `signIn()` | SIWS again |
| `signMessage(textOrBytes)` | → `Uint8Array(64)` |
| `signTransaction(tx)` | → signed wire bytes, nothing sent |
| `signAndSend(tx)` | the wallet signs, the PAGE sends to `SOLANA_WALLET_RPC` and waits for `confirmed` → signature |
| `explorerTx(sig)`, `explorerAddress(a)` | links for the site cluster |

`tx` = wire bytes, a web3.js `VersionedTransaction`/`Transaction` or base64. The page broadcasts itself so every wallet
lands on the site's cluster (a wallet set to mainnet never sends a devnet transaction). Plain v0 without lookup tables,
max 1232 bytes (Privy/Phantom social accounts refuse ALTs). On this host `fcl.authenticate()` (buttons shared with the
Flow site) opens the Solana picker with a note instead of a Flow wallet.

| `.env` | Default | |
|---|---|---|
| `SOLANA_WALLET_CLUSTER` | `SOLANA_FUB_CLUSTER`, else `devnet` | SIWS Chain ID + cluster of `signAndSend` |
| `SOLANA_WALLET_RPC` | public endpoint of the cluster | RPC the BROWSER uses: never a keyed URL |
| `SOLANA_WALLET_LOGIN_TTL` | `600` | seconds a sign-in message is valid |
| `SOLANA_WALLET_EMAIL` | `true` | offer the email account when the Privy package is built |
| `SOLANA_SITE_BANNER` | empty | test deploys (`APP_BANNER` set): banner text on the Solana host; empty = "TESTNET - Solana <cluster>, …" |

Footer on the Solana host: "Powered by Solana", works with Phantom / Solflare / Backpack / email sign-in.

### Wallet QA without Phantom

`tests/e2e/sol-wallet-qa-wallet.js` registers a Wallet Standard test wallet ("QA Wallet") with a throwaway Ed25519 key
made by WebCrypto in the tab: inject it before the page scripts (CDP `Page.addScriptToEvaluateOnNewDocument`,
Playwright `addInitScript`) or paste it in the console. It runs the real path (picker → connect → SIWS checked by the
server → session) and signs transactions for real (fund its address with devnet SOL first). `window.__qaWallet.reject =
true` refuses the next signature. `?mock=1` (never on mainnet) turns the email entry into a demo account that signs with
a throwaway browser key, so email → code (any 6 digits except 000000) → SIWS → session runs without Privy.
Local serve: `php -S` with `SOLANA_SITE_HOST=127.0.0.1` (127.0.0.1 = Solana host, localhost = Flow host) and a DB with
the users migrations.

## Between the hosts (F6)

`config/solana_nav.php`, `App\Support\CrossChain`, all inert without `SOLANA_SITE_HOST`:

- **Deep links** (`CrossChainRedirect`, global middleware before routing): an item / collection / transactions URL whose
  last segment is the OTHER chain's address format (a `0x…` Flow address on the Solana host, a base58 Solana public key
  on the Flow host) answers **302 to the same path + query on the other host** (item ids are the same on both chains).
  GET/HEAD only; paths in `solana_nav.address_paths`; `SOLANA_SITE_REDIRECTS=false` turns it off. Names (`/collection/luca`)
  and own-chain addresses are never redirected. Set `SOLANA_SITE_URL` when the Solana origin is not `https://<host>`.
  With W2's data pages on (`SOLANA_SITE_DATA`), item pages of the Solana host are not redirected (they show any item by
  id with its chain badge); collections / transactions still are.
- **Canonical**: Solana-host pages get the same path on the Flow site (`SOLANA_SITE_CANONICAL=flow`, until the public
  launch) or on themselves (`self`). Item pages call `CrossChain::setCanonical($url)` with the host where the item lives
  now. The Flow host's canonical is untouched.
- **First-visit banner** (`partials/v2/chain-welcome`, `SOLANA_SITE_WELCOME`): a floating card at the bottom ("You're on
  Flovatar Solana…", Portal + Flow site links), hidden in the markup and shown by JS until "Got it"
  (`localStorage['flovatar.sol-welcome.v1']`), so edge-cached pages are the same for everyone.
- **Islands + FUB in the v2 navigation** of the Solana host: one entry ("Islands", or "FUB" when only FUB is served)
  with Asteroid belt / Terraform / Universe Builder / FUB studio, shown only when those pages are served on this host
  (`SOLANA_ISLANDS` + `SOLANA_ISLANDS_HOST`, `SolFub::active()` + `SOLANA_FUB_HOST`); the Flow islands entry is hidden on
  the Solana host. Footer links too. The FUB pages already use the site layout (v2 bar, wallet, pill). The Islands pages
  keep their own document and get "← Flovatar" (site home), the chain pill and the first-visit banner when their host is
  the Solana site host (styles in `sol-islands.scss`).

## Flow host guarantee

With the Solana host configured or not, and with `SOLANA_HOME_V2` on or off, the Flow host renders byte-identical pages
and headers (`tests/Feature/SolanaSiteTest.php`, plus a cross-tree comparison against the base branch done for F1). Every
markup change sits behind a column-0 `@if(...)` so the off path emits exactly the old bytes.

## Tests

`php artisan test --filter='SolanaSiteTest|SolanaWalletTest|SolanaNavTest'` (host → chain, cache keys, Flow byte-identity, forced v2,
pill markup and placement, noindex meta + header and their flags, Portal on `/` and `/portal`, `SOLANA_HOME_V2`,
Flow-only pages; SIWS nonce/login/replay/expiry/host binding, users migration, Solana nav/footer/banner; deep-link
redirects, canonical, first-visit banner, Islands/FUB entries, Islands layout) and
`node --test tests/js/sol-wallet.test.mjs` (SIWS checks, Wallet Standard discovery, connect → sign-in → restore →
disconnect, signAndSend, RPC, CSRF).

## Not done yet

Item/collection/showroom data from Solana (indexer, DAS: W2), "item lives on the other chain" redirects (need the
flow_id ↔ mint map), sitemaps / `alternate` links and static builds for the Solana host, one shared wallet between the
site bar and the FUB / Islands page wallets (they keep their own connection; the site sign-in already opens the FUB
studio session).
