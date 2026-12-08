# Solana FUB studio: Desiglicious 3000 vending machine (devnet)

The design assistant (Desiglicious) inside `/builder/fub/{draft}` on the Solana FUB host — the testnet FUB v1 vending
machine (`.fub-vm`, see `docs/SOLANA-FUB-BUILDER.md`); the first Solana studio URL `/fub/studio/{draft}` redirects there. It uses the wallet the studio
**already connected**: the Face ID account (Privy embedded wallet from the portal package) or Phantom / Solflare / Backpack
(`resources/js/solfub/wallet.mjs`). With that wallet the panel can:

1. **sign in to Desiglicious** (SIWS),
2. **allow the assistant on this one draft** (a draft grant minted by this site's owner-only endpoint),
3. make **one assistant run** with that grant (a stub run on a Desiglicious server without provider keys),
4. **refill the tank** (FUB `refill_tank`: burns ĐUST on devnet; Desiglicious credits it once the tx is finalized).

Contract: Desiglicious `SOLANA-DEVNET.md` §2, `SOLANA-BROWSER.md` §2, `app/Services/Solana/Siws.php` (message text). Grants:
`docs/SOLFUB-GRANTS.md` (`SolFubToolGrantController`, `/api/solfub-tools/*`). Neither of those, nor the Desiglicious repo, was changed.

## 1. Switching it on (default: off)

The panel is rendered only when **all** of these hold (`App\Support\SolFubAssistant::visible()`). Otherwise the partial outputs nothing:

| Condition | Where |
|---|---|
| `SOLANA_FUB=true`, request on `SOLANA_FUB_HOST` | `SolFub::onHost()` |
| `SOLANA_FUB_CLUSTER=devnet` **and** program in `SOLFUB_ASSISTANT_PROGRAMS` (comma list; empty = the configured `SOLANA_FUB_PROGRAM_ID`) | localnet/mainnet: refused whatever the list says; other programs: refused when the list is set |
| the FUB tank ĐUST mint is a valid address: `SOLFUB_ASSISTANT_DUST_MINT`, empty = `SOLANA_MARKET_DUST_MINT` | `SolFubAssistant::dustMint()` |
| grant routes enabled (`FUB_TOOL_TOKEN` ≥ 32 chars, ≠ operator token) | `SolFubTools::enabled()` |
| `SOLFUB_DESIGLICIOUS_API_URL` = public **https** base of a Desiglicious **devnet** API, e.g. `https://desig-test.example/api/v1` | `config/solfub_assistant.php` |

The API URL is rejected when it carries userinfo, a query or a fragment, is relative, is not https, or points at this site's
`/api/solfub*`. `http://127.0.0.1|localhost` is accepted **only** while `APP_ENV` is `local`/`testing` (the hermetic e2e).
The URL is public: it is sent to the browser. There is **no** Desiglicious credential in this app's config or page.

The boot (`window.SOLFUB_ASSISTANT`) carries `program` + `dustMint`; the browser derives the `fub_config` PDA from the
program (`core.mjs` `pinned()`) and refuses a Desiglicious `/meta` or refill plan naming any other program/config/mint,
and a FubConfig on chain holding another mint. Until 8 Dec 2026 these were constants (`83hJ…EXHz` / `AmpE…suc4` /
`GoviB1…C5`, the first devnet instance, now closed); the devnet rehearsal runs `HbqH…iaEW` / `64Hi…bZu5` / `5Q2G…bsiR`.

**On the Desiglicious side** (their env, not this repo): `DESIGLICIOUS_LOGIN_CHAINS=flow,solana`,
`DESIGLICIOUS_SIWS_DOMAIN=<SOLANA_FUB_HOST>`, `DESIGLICIOUS_SIWS_URI=https://<SOLANA_FUB_HOST>`, the studio origin in
`DESIGLICIOUS_SIWS_ORIGINS` **and** `DESIGLICIOUS_CORS_ORIGINS`, and its web tool URL pointing at this site's
`https://<SOLANA_FUB_HOST>/api/solfub-tools` with the same `FUB_TOOL_TOKEN` (server-to-server only).

### No same-origin proxy

None is needed, and none was added. The browser calls the approved Desiglicious origin directly (CORS) with
`Authorization: Bearer <session token>`, `credentials: 'omit'` (no cookies either way), `redirect: 'error'`, and
`referrerPolicy: 'no-referrer'`. SIWS binds the login to **this** page (domain = this host, URI origin = this origin),
and Desiglicious only accepts Solana logins whose `Origin` is in `DESIGLICIOUS_SIWS_ORIGINS`. A proxy would only matter if
Desiglicious could not list this origin for CORS. If that ever happens, the proxy must forward `/api/v1/*` to one pinned
upstream without adding any credential, and `SOLFUB_DESIGLICIOUS_API_URL` would then be `https://<SOLANA_FUB_HOST>/<proxy path>`.

## 2. Files

| File | Owner / note |
|---|---|
| `resources/js/solfub/assistant/core.mjs` | pure checks + byte builders (SIWS, plan, `refill_tank`, wire compare, API client) |
| `resources/js/solfub/assistant/session.mjs` | stateful adapter; the token and the grant live **only** in its closure (`openConversation`, `request` with the `MACHINE_PATHS` allowlist, `transcribe`) |
| `resources/js/solfub/machine.mjs` | `machineMixin`: the v1 vending machine on top of the session (tank, Insert ĐUST / refill dialog, conversation, Sip/Gulp/Slooosh, voice) — public UI state only |
| `resources/views/solfub/v1/studio.blade.php` | the studio + machine markup (from `fub-v1/studio.blade.php`) |
| `app/Support/SolFubAssistant.php`, `config/solfub_assistant.php` | gate + public bootstrap (`window.SOLFUB_ASSISTANT`) |
| `tests/Feature/SolFubAssistantTest.php`, `tests/js/solfub-assistant.test.mjs`, `tools/solfub/assistant-e2e/*` | tests + hermetic fakes |

The machine is part of the `solfubFubStudio` scope. `x-effect="aBind(wallet, signedIn, d && d.id)"` passes the studio's
wallet, its server session and the open draft to the adapter; when a run changes the draft the studio reloads it.
(The first panel, `assistant/panel.mjs` + `solfub/partials/assistant.blade.php`, was removed with the v1 UI port.)
There is no new dependency, and Privy is not imported again: the Face ID account is the studio's own `faceWallet` instance.

## 3. What happens, and what is checked first

**Boot** (nothing else works until these pass): page cluster `devnet`, program = devnet FUB, page host = configured site host,
API base approved (https or local loopback, origin = server-pinned origin). Then `GET /meta`: Solana login on, `cluster`
devnet, program / config PDA / mint / Token-2022 / decimals = the pinned devnet values, `siwsDomain` = this page's host.

**SIWS**: `POST /auth/nonce {chain: solana, address}` (the server's real nonce). The panel checks chain, address = the
connected wallet, domain = this host = the API's SIWS domain, URI origin = this origin, `Chain ID: devnet`, version 1,
nonce = the returned 64-hex nonce, issued within ±2 min, ≥ 30 s left, lifetime ≤ 10 min, and the message = exactly the SIWS
text of the fields. **Only then** does it call the existing `wallet.signMessage(bytes)`. Next comes
`POST /auth/verify` (base64 signature + `signedMessage`), then `GET /me` must be `solana` + this exact address, or the
token is logged out and dropped.

**Grant**: `POST /api/solfub/tool-grant/{draft}` (same origin, CSRF, owner session). It requires that the studio
session wallet = the connected wallet. The answer must name this draft and this wallet, have the `sfg1_…` shape, and be unexpired. The grant is kept in
memory. Another draft, a sign-out or another wallet drops it, and the panel revokes it on the site (best effort).

**One run**: `POST /conversations {draft_id, grant}` → `POST /conversations/{id}/messages {content, level}` → poll
`/runs/{id}`. The panel allows one run per grant. "Allow on this draft" again mints a new grant (the old one dies) for another run.

**Refill** (`prepareRefill` → explicit tick → `approveRefill`):
- devnet guard on the studio RPC (genesis); `POST /tank/refills/intent {amount}`;
- plan checks: whole amount in `max(100, refill.min)…min(10,000,000, refill.max)`, server amount = typed amount, cluster
  devnet, program/config/mint/Token-2022/decimals = pinned, config = the program's `fub_config` PDA, base units =
  amount × 10^8 exactly (BigInt), reference = intent ref `dg-[a-z0-9]{24}`, ≥ 60 s left on the intent;
- the plan is **pinned** (frozen copy: amount, owner, ref, expiry, base units, accounts, tx version 0);
- on-chain `FubConfig` must agree: same ĐUST mint, tank not paused, base units within `tank_min…tank_max`, 8 decimals;
  the owner's ĐUST ATA must be a Token-2022 account holding ≥ base units;
- a plain **v0** tx without lookup tables or compute-budget ix (`refill_tank` is the only top-level ix), ≤ 1,232 B,
  **simulated** read-only. The confirmation lists amount, base units, wallet, token account, program, mint, reference and expiry;
- "Approve in wallet" stays disabled until the box "I want to burn N ĐUST on Solana devnet … Burns are final" is ticked.
  On approve the panel re-checks the expiry and owner, rebuilds with a fresh blockhash, **re-simulates**, then calls the existing
  `wallet.signTransaction(tx)`. The returned wire must hold one non-zero signature over **exactly** the built v0 message
  (a wallet that rewrites the tx is refused, nothing is sent);
- the page broadcasts (`chain.sendSigned`); the network's signature must equal the signed one. The panel polls until **finalized**,
  then runs an **account check**: the finalized ATA balance went down by ≥ base units. After that, `POST /tank/refills {tx}`
  retries only on "not finalized"/"could not reach". **Credit again** reposts the same signature, and the server answers `already: true`.

**Wallet / account changes**: any change of wallet id or address (studio `connectWith`, Phantom `accountChanged`) or of the
studio session clears the token and the grant. An epoch guard aborts any request in flight, and the old Desiglicious session
is logged out and the grant revoked (best effort). The studio also hides the draft view on a wallet switch. The panel's
`destroy()` then does the same clean-up.

**Secrets**: the bearer token and the grant are never in Alpine state, the DOM, a URL, `localStorage`/`sessionStorage`, a
cookie or a log (the code has no `console.*`). A reload signs out of Desiglicious.

## 4. Tests (what was actually run)

- `php artisan test --compact tests/Feature/SolFubAssistantTest.php`: 16 tests. They cover: panel rendered with public config only
  (no tool/operator token in the HTML), off without the API URL or without grants (or tool token = operator token), off on
  localnet / mainnet / another program, 404 on other hosts, and the API URL rules (https, port, plain http, loopback in testing vs
  production, userinfo, query, fragment, `javascript:`, relative, own `/api/solfub-tools`, quotes).
- `node --test tests/js/solfub-assistant.test.mjs`: 17 tests, with a real web3.js `Connection` + `chain.mjs` against the fake RPC.
  They cover: approved-origin rules; boot refusals; SIWS (every tampered field refused); `refill_tank` discriminator = sha256
  `global:refill_tank` = `C.ixDisc`, data layout, account order/flags, v0 without ALT or compute budget; plan tampering (amount, base
  units, mint, program, cluster, reference, ref shape, expiry, decimals); the full session (SIWS → grant → one run, a second run refused →
  prepare → tick required → finalized → credited 2000 → credit again `already` → wallet change clears and logs out the old
  token); a wallet change during sign-in aborts; domain/URI/chain-id/message tampering never asks the wallet; `/me` naming another account is refused; an
  API with other ids is unused; a refused boot never calls the API; a grant for another draft/wallet or under a foreign studio session is refused;
  another draft drops the grant; a tampered intent, a paused tank or the wrong on-chain mint, and too little ĐUST are refused before signing; a
  wallet that rewrites the tx is refused and nothing is sent; redirected answers are refused.
- Browser end to end (**hermetic**): `PLAYWRIGHT_DIR=<dir with playwright-core> node tools/solfub/assistant-e2e/e2e.mjs`
  (after `npm run dev`). It starts a throwaway `redis-server`, this app under `php -S` (throwaway SQLite + compiled views in
  `$TMPDIR`, `SOLANA_FUB` devnet on host `sol.localhost`), the fake devnet RPC and the fake Desiglicious API, all on 127.0.0.1.
  Chromium gets a Phantom-shaped test wallet with a **non-extractable WebCrypto Ed25519** key, injected only on loopback pages. It runs on desktop
  (1440×1000) and mobile (390×844):
  connect + sign in to the studio, create a draft; SIWS with a wrong domain (refused, wallet not asked); SIWS (the fake
  verifies the real Ed25519 signature); grant from the **real** grant endpoint; one stub run, where the fake Desiglicious validates the
  grant against the **real** `/api/solfub-tools/grant` and makes one **real** tool call (adds a layer, which the studio then shows);
  a second run disabled; refill 2000 Đ (confirm, tick, wallet, fake chain checks the real tx signature, finalized,
  credited, balance 2000 Đ, credit again = already); switching the wallet account removes the panel, logs out the
  Desiglicious token and revokes the grant (the real tool API then refuses it); no bearer/grant in any request URL, storage or
  cookie; no page errors; no horizontal overflow on mobile. Screenshots: `~/.hermes/cache/scratch/sol-fub-shots/assistant-*.png`.

## 5. Limits

- **No real Desiglicious, chain or wallet was used.** The Desiglicious API and the devnet RPC are local fakes that follow the
  documented contract; no real devnet refill or real Desiglicious run was made from this panel. The real local Desiglicious
  app was **not** started against it. Phantom/Solflare/Backpack extensions and the Privy Face ID account were not driven:
  they go through the studio's existing `wallet.mjs` adapters, whose `signMessage`/`signTransaction` shapes the panel uses as-is.
- Wallets that add instructions in `signTransaction` (priority fees, guards) are refused on purpose.
- The Face ID account signs through the portal-privy package's `signTransaction(bytes)`. Whether it returns the exact
  bytes was not tested here.
- Devnet only. There is no mainnet path: the server gate, the boot checks and the pinned ids all refuse it.
- Public devnet RPC rate limits apply (the studio's `SOLANA_FUB_RPC`).
