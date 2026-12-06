# Solana FUB: devnet read-only smoke

`tests/e2e/solfub-devnet-readonly.mjs` checks the Solana FUB pages against **real Solana devnet** in a real browser, with no `?mock` and no demo chain. It never signs, sends or simulates a transaction, and it never reads the repo `.env`.

```bash
# one-time setup, outside the app's dependencies (Chromium revision 1255 is already in ~/Library/Caches/ms-playwright)
mkdir -p ~/.hermes/cache/scratch/solfub-devnet-pw && (cd ~/.hermes/cache/scratch/solfub-devnet-pw && npm init -y && npm i playwright)

node tests/e2e/solfub-devnet-readonly.mjs        # exits 0 = PASS, 1 = FAIL
```

## What it sets up (all in scratch, own ports)

- **Isolated Laravel base** in `~/.hermes/cache/scratch/solfub-devnet-env`:
  - copies of `bootstrap/app.php`, `public/index.php` and `artisan`;
  - everything else is a symlink to this checkout;
  - its own `.env`, written by the script with no secrets and a random `APP_KEY`;
  - its own SQLite database (only the Solana FUB migration), storage and `bootstrap/cache`.
- **Server:** `php -S 127.0.0.1:8793`. The Solana host is `solfub-devnet.localhost`; any other host (e.g. `127.0.0.1`) must not show the feature.
- **Private `redis-server` on 127.0.0.1:8795**, with no persistence. The app's throttle middleware needs Redis.
- **Read-only JSON-RPC proxy on 127.0.0.1:8794** in front of devnet (`SFDEV_UPSTREAM_RPC`, default `https://api.devnet.solana.com`):
  - only read methods are forwarded; `sendTransaction`, `simulateTransaction`, `requestAirdrop` and every other method are refused;
  - it refuses to start unless the upstream genesis hash is devnet's;
  - the app and the browser only ever see the localhost proxy URL, so an RPC key in the upstream URL never reaches a page, screenshot, file or log.
- **Bundle under test:**
  - if `public/js/solfub.js` and `public/css/solfub.css` are newer than every solfub source, the script uses them;
  - otherwise it waits `SFDEV_BUILD_WAIT` seconds (default 120) for the peer's build, then builds both files privately with Mix into `scratch/build`;
  - the checkout's `public/` is never written;
  - `SFDEV_BUILD=repo|private` forces one source.

## What it proves (desktop 1440×900 + iPhone 13)

1. **Host gate**
   - Server side: `/fub` on the Solana host returns `window.SOLFUB` with `cluster: devnet`, the program id and the proxy RPC.
   - On `127.0.0.1`, `/fub` returns 404 with no Solana markup, and `/api/solfub/*` returns 404 off-host.
   - Browser side: the same check, with a screenshot.
2. **Live page reads.**
   - `/fub` loads the FUB program config and its FUB list from devnet. The count in the UI must be at least the `finalized` `fubCount`.
   - The proxy log must show the page's own `getAccountInfo` / `getProgramAccounts` calls with Origin = the Solana host.
3. **Finalized proof from the page.**
   - A `fetch()` from inside the page reads the genesis hash, which must be devnet's.
   - It reads the program config account at `finalized`, which must match Node's direct devnet read byte for byte.
   - It reads the smoke wallet's balance at `finalized`.
   - It tries `sendTransaction`, which the proxy must refuse.
4. **`/fub/1`** reads devnet. With 0 FUBs it must say "There is no FUB #1 on Solana devnet yet."; otherwise it must render the builder.
5. **Studio with the read-only smoke wallet.**
   - The wallet is a Phantom-shaped test provider with a real public devnet address (the program treasury) and no key.
   - Every signing call is rejected.
   - Connect works; Sign in is refused, and the page must say "You cancelled in your wallet. Nothing was sent."
   - No write RPC follows.
   - Its screenshots carry a "TEST EVIDENCE · read-only smoke wallet" label.

**BLOCKED by design** (needs a signing key): the wallet sign-in signature, commit, operator sync, publish and the F.U.N. mint.

## Output

The default output directory is `~/.hermes/cache/scratch/sol-fub-shots/` (`SFDEV_SHOTS`):

- `devnet-{desktop,mobile}-0-other-host-gated.png`
- `devnet-{desktop,mobile}-1-fub-home-live.png`
- `devnet-{desktop,mobile}-2-fub-1-live.png`
- `devnet-{desktop,mobile}-3-studio-wallet-connected.png`
- `devnet-{desktop,mobile}-4-studio-signin-refused.png`
- `devnet-summary.json`: every check, the RPC method counts, the blocked steps and the network errors, with upstream URLs redacted.

**Known harmless network errors:**

- the expected 404 of the gated other host;
- `p.typekit.net` when the sandbox has no access to third-party sites.
