# The Portal (one-way Flow → Solana migration page)

The page real holders use to move Flovatars and Flobits from Flow to Solana. It lives in this repo (Blade + Alpine + the
site's FCL) and talks to the **portal service** (another repo: `flovatar-solana/claim-service`, portal mode) through
`/portal-api/`, which nginx proxies to the service on the same host. Service spec: `flovatar-solana/docs/PORTAL-SPEC.md`
(v1.1). Test deployment: https://solana.flovatar.com (Flow testnet → Solana devnet).

## Switches (`config/portal.php`)

| `.env` | Meaning |
|---|---|
| `PORTAL_ENABLED=true` | registers `GET /portal` on every host of the site. Unset = no route, no markup, no script (the site is unchanged) |
| `PORTAL_HOST=solana.flovatar.com` | on this host `/` IS the portal (route `portal.home`, registered before `home`); every other path of the host is the normal site |
| `PORTAL_API_BASE=/portal-api` | same-origin path of the service API (nginx `location /portal-api/ { proxy_pass http://127.0.0.1:8920/; }`) |
| `PORTAL_IMAGE_BASE=` | origin of the item images (`/api/image/...`); empty = this site (only useful for local work) |

After changing them: `php artisan config:cache && php artisan route:cache`, reload FPM. Testnet behaviour is kept: the
`APP_BANNER` bar shows, and the page carries `noindex` whenever the Flow network is not mainnet.

## Files

| File | What |
|---|---|
| `app/Http/Controllers/PortalController.php` | renders the static page (no data, no session, edge-cacheable) |
| `resources/views/portal.blade.php` | the page: its own document (no site navigation), 4 steps + the portal scene; the swirl is drawn by a small PHP loop |
| `resources/js/portal/index.js` | Alpine component `portal`: state machine of the 4 steps, API client, resume after reload |
| `resources/js/portal/core.mjs` | pure helpers (base58 / Solana address check, amounts, plan, job normalising, messages); unit-tested |
| `resources/js/portal/solana.js` | the ONE thing the Solana wallet signs: the SOL deposit (`@solana/web3.js`) |
| `resources/js/portal/mock.mjs` | demo service (`?mock=1`), same answers as the real API |
| `resources/js/portal/scene.js` | sparks canvas of the portal (decorative; off under `prefers-reduced-motion`) |
| `resources/scss/portal.scss` | the page's own stylesheet (brand tokens = Site v2 tokens; only fonts the site already ships) |
| `tests/js/portal.test.mjs`, `tests/Feature/PortalTest.php` | unit + route/markup tests |

Bundles: `js/portal.js` and `css/portal.css` (Mix). `portal.js` is loaded **before** `app.js`: it registers the Alpine
component on `alpine:init` and uses what `app.js` brings (Alpine, `window.fcl` configured for the site's Flow network with
Flow Wallet + Dapper discovery, `window.getCollectionsFlovatar` / `getCollectionsComponent` with their big-wallet fallback).
The page never calls `initApp()`, so the site's own user handling stays out of the way.

## The four steps

1. **Choose your destination.** Connect Phantom / Solflare / Backpack (`window.phantom.solana`, `window.solflare`,
   `window.backpack`). Connecting only shares the address. That wallet **pays the Solana cost** and is the default
   destination; "Send them to a different Solana address" takes any valid address (base58, exactly 32 bytes). On a phone
   without an injected wallet the buttons become "Open in Phantom / Solflare" deep links (in-app browser).
2. **Step into the portal.** `fcl.authenticate()`; the wallet is read from chain with the site's readers; up to
   `config.flow.maxItems` (20) Flovatars / loose Flobits; Flobits worn by a Flovatar are shown on its card and travel with it.
   Dapper Wallet accounts are told to switch (they cannot send this transaction).
3. **Cross**: summary, the one-way warning + a checkbox, then two buttons in sequence:
   - **A "Pay X SOL"**: `POST /quote {flowAddress, solanaAddress, flovatarIds, flobitIds}` (asked when the step opens) →
     `getBalance` through `POST /rpc` ("Not enough SOL: you need X" + faucet / buy hint) → `getLatestBlockhash` → a **v0
     transaction without lookup table**: `SystemProgram.transfer(wallet → relayer, lamports)` with the job's `reference`
     appended to the instruction keys as read-only non-signer → `signAndSendTransaction` → `POST /fund {job, signature}`
     (the service confirms the deposit; retried while it settles).
   - **B "Send through the portal"**: `fcl.mutate` with the exact `config.flow.txCode` and
     `[flovatarIds:[UInt64], flobitIds:[UInt64], solanaAddress:String, jobId:String]`, proposer = payer = authorizer = the
     user → wait for the seal → `POST /lock {txId}`.
   After the payment the travellers and addresses are locked (the quote is for exactly them).
4. **Arrival.** Polls `GET /job/:job`: per item status, Solana Explorer links, what the trip cost and what was refunded,
   how to see the items in Phantom (devnet). `awaiting_payment` (items locked on Flow, deposit missing) shows
   **Pay to complete**; `expired`, `needs_review` and `failed` have their own notes.

**Your crossings** = `GET /history?flow=…` + `?solana=…` merged; a row opens its job (`?job=<id>` in the URL, also accepts a
Flow transaction id), `awaiting_payment` rows offer "Pay to complete".

Resume: the current job (id, deposit signature, paid flag, travellers, Flow tx id) is kept in `localStorage`
(`flovatar.portal.v2`), so a reload continues where it was: payment being confirmed, paid-but-not-sent (travellers come
back selected once the same Flow wallet is connected), sealing, arrival.

If the service is down the page says so, keeps steps 1–2 usable, retries by itself and links to the demo.

## Demo mode (`?mock=1`)

Runs the whole flow in the browser against `mock.mjs`: nothing is signed, paid or sent. Extra buttons "Use a demo Solana
wallet" / "Use a demo Flow wallet" (reads the testnet test account from chain, canned items if that fails). Options for QA:
`&speed=4` (faster), `&broke=1` (not enough SOL), `&unpaid=1` (crossing ends in `awaiting_payment` → Pay to complete),
`&fail=1` (an item fails → `needs_review`). Demo jobs live in `localStorage` (`flovatar.portal.mock.jobs.v2`).

## QA without real wallets

- The page honours the site's external-signer switch (`window.extSession.active` + `window.extMutate`, as
  `resources/js/flow/fcl-tx.js`), so the wallet QA bridge can capture/sign the Flow transaction.
- A fake `window.phantom.solana` (`connect`, `signAndSendTransaction`) + a stubbed `/portal-api/*` exercise the real code
  path; the deposit can be decoded with `@solana/web3.js` (`VersionedTransaction.deserialize`).

## Tests

```
node --test tests/js/portal.test.mjs
php artisan test --filter=PortalTest
```
