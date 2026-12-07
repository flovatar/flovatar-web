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

Wallet button that says what it connects ("Connect Solana wallet"), first-visit banner, item/collection/showroom data
from Solana (indexer, DAS), deep-link redirects between hosts, per-host canonical/sitemaps and static builds for the
Solana host, Islands/FUB inside the v2 navigation.
