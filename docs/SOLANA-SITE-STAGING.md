# Solana site — staging copy (runbook, NOT executed)

How to stand up a staging copy of the Solana site (`feature/solana-site`) next to `solana.flovatar.com` so the owner can
try the whole site on devnet before the switch. **Nothing here has been done.** The parent agent runs it after Luca adds
the DNS record. Limits that still hold: no change to Forge site **3538172** (solana.flovatar.com, the mainnet Portal from
16 Dec) or any other existing site, no Cloudflare changes by the agent, devnet only, never print secrets.

Values in `<ANGLE>` are chosen at run time. Suggested host: `solana-staging.flovatar.com` (below: `<HOST>`).

## 0. Before you start (owner)

1. **DNS (Luca):** a proxied `A` record `<HOST>` with the same target as `solana.flovatar.com` (server FlovatarWeb,
   Forge **1291506**). Nothing else in Cloudflare.
2. **Helius:** a devnet webhook can only be created by the account owner (paid plan). Step 8 lists the values.
3. Check the box has room: `free -m` (the server runs prod + testnet + solana.flovatar.com; this site adds no daemon).

## 1. Create the site (Forge API, server 1291506)

Token from `~/.laravel-forge/config.json` (never printed), a non-default `User-Agent`, org-scoped base
`https://forge.laravel.com/api/orgs/<org>/servers/1291506`. Read 3538172's settings first with
`GET /api/orgs/<org>/sites/3538172` (read only) and copy the PHP version and web directory.

```
POST /sites
{ "type": "laravel", "name": "<HOST>", "domain_mode": "custom", "allow_wildcard_subdomains": false,
  "web_directory": "/public", "php_version": "<same as 3538172, php85>",
  "source_control_provider": "custom", "repository": "https://github.com/flovatar/flovatar-web.git",
  "branch": "feature/solana-site", "install_composer_dependencies": true }
```

- **No `database_id`**: the site shares the testnet database `flovatar_testnet` like 3538172 does (the Solana pages
  read the Flow rows for the Flovatar art). Its `.env` comes from step 3.
- Certificate: `POST /sites/{id}/domains/<HOST>/certificates` `{type: "clone", clone: {certificate_id: 4020210},
  enable: true}` (the `*.flovatar.com` Cloudflare Origin cert already used by 3538172).

## 2. Deploy script

Start from 3538172's script (`GET /sites/3538172/deployments/script`, read only) and keep the same rule: the database and
Redis belong to testnet. `PUT /sites/{id}/deployments/script` `{content, auto_source: false}` with:

```
cd /home/forge/<HOST>
git pull origin $FORGE_SITE_BRANCH
$FORGE_COMPOSER install --no-dev --no-interaction --prefer-dist --optimize-autoloader
# no `migrate` (shared testnet DB: the Solana migrations are run once by hand, step 4)
# no `optimize:clear` (it would flush testnet's cache DB) and no `queue:restart`
$FORGE_PHP artisan config:clear && $FORGE_PHP artisan route:clear && $FORGE_PHP artisan view:clear
$FORGE_PHP artisan config:cache && $FORGE_PHP artisan route:cache && $FORGE_PHP artisan view:cache
( flock -w 10 9 || exit 1; sudo service $FORGE_PHP_FPM reload ) 9>/tmp/fpmlock
```

No webpack on the box (it gets OOM-killed): build the assets on the Mac with the site's `MIX_*` values and copy them
(step 5). Nobody presses Forge "Deploy" on 3538172 because of this site.

## 3. `.env`

Build it **on the server** from 3538172's `.env` with a script fed on stdin (pattern: `~/secure/testnet/make-solana-env.py`),
so no secret appears in tool output. Keep: `APP_KEY` (new one is fine too), DB_* (testnet DB), mail, Flow testnet values,
`PORTAL_PRIVY_*`. Override:

| Key | Staging value | Why |
|---|---|---|
| `APP_URL` | `https://<HOST>` | |
| `APP_BANNER` | `TESTNET + DEVNET - staging, nothing here is real` | |
| `SESSION_COOKIE` | `flovatar_solstaging_session` | own sessions |
| `REDIS_DB` / `REDIS_CACHE_DB` / `REDIS_PREFIX` / `CACHE_PREFIX` | a free pair (not 4/5) + `solstaging_` | `cache:clear` never touches testnet |
| `FLOW_INDEXER_ENABLED` | `false` | testnet's indexer already writes the shared DB |
| `HEADLESS_ENABLED` | `false` | |
| `PORTAL_ENABLED` | `false` | `/` = the Solana site home (the Portal stays on solana.flovatar.com) |
| `ISLANDS_MODE` / `FUB_MODE` | `off` | the Flow stealth paths would swallow `/islands`, `/fub` (see 3538172) |
| `FLOVATAR_ACCOUNT_PROOF_ORIGINS` | add `https://<HOST>` | Flow account proof on this host (Flow pages) |

Every `SOLANA_*` switch (`grep -ho "env('SOLANA[A-Z0-9_]*'" config/*.php | sort -u` at merge time, W2 may add more):

| Key | Staging value | Notes |
|---|---|---|
| `SOLANA_SITE_HOST` | `<HOST>` | the host that serves the Solana site |
| `SOLANA_SITE_URL` | `https://<HOST>` | |
| `SOLANA_SITE_FLOW_URL` | `https://testnet.flovatar.com` | "Flow site" links |
| `SOLANA_SITE_NOINDEX` | `true` | Q10 a; keeps the sitemap and alternates off |
| `SOLANA_SITE_CANONICAL` | `flow` | |
| `SOLANA_SITE_V2` / `SOLANA_HOME_V2` | `true` / `true` | v2 pages + Solana home section |
| `SOLANA_SITE_WELCOME` / `SOLANA_SITE_REDIRECTS` / `SOLANA_SITE_FLOW_PILL` | `true` / `true` / `false` | defaults |
| `SOLANA_FLOW_CROSSLINKS` | `false` on the Solana staging site (it only acts on a Flow host); set it on a Flow testnet copy that shares the staging DB to see the Flow-side links | |
| `SOLANA_SITE_BANNER` | empty (APP_BANNER is enough) | |
| `SOLANA_SITE_DATA` | `true` | data pages (showroom, items, collection, rankings, activity, ĐUST, packs) |
| `SOLANA_SITE_DATA_TTL` | `60` | |
| `SOLANA_SITE_PACKS` | `true` | `/pack` on Solana |
| `SOLANA_PACKS_PORTAL_API` | `https://solana.flovatar.com/portal-api` | pack salt + contents (devnet Portal service). After 16 Dec that host is mainnet: point it at the devnet service URL then |
| `SOLANA_PACK_SALES` | `1` | builders sale ids |
| `SOLANA_PACK_RESERVATION_KEY_FILE` | path of the devnet reservation keypair on the box (copy of `~/secure/solana-migration/keys/pack-reservation-devnet.json`, pubkey `AMa7LrMhYzADdJCXkCiXAwP7KCZU6AYu7RyZYyRtxjmk`, `chmod 600`, owner forge) | signs reserved pack sales; must be the sale's `signer` |
| `SOLANA_PACK_RESERVATION_TTL` | `300` | seconds |
| `SOLANA_SITE_DUST_MINT` | empty (= `SOLANA_MARKET_DUST_MINT`) | |
| `SOLANA_CHAIN_CLUSTER` | `devnet` | |
| `SOLANA_CHAIN_FLOVATAR_PROGRAM` | `5x55XNDyeCaLyjyU8Snb3Amk5m8go6dEewsi7K5Roi5K` | devnet Portal instance (default) |
| `SOLANA_CHAIN_COLLECTIONS` | empty (devnet defaults) | |
| `SOLANA_CHAIN_HELIUS_KEY_FILE` | `/home/forge/secure/<file with the devnet Helius URL>` | key stays in a file (600) |
| `SOLANA_CHAIN_RPC_URL` | empty (the key file wins) | |
| `SOLANA_CHAIN_DAS` | empty (auto) | |
| `SOLANA_CHAIN_WEBHOOK_SECRET` | a new random string (generated on the server) | same value in the Helius webhook |
| `SOLANA_CHAIN_ART_HOST` | empty | |
| `SOLANA_CHAIN_ASSET_TTL` / `SOLANA_CHAIN_WALLET_TTL` / `SOLANA_CHAIN_FLOW_URL_ITEMS` | defaults (15 / 15 / true) | |
| `SOLANA_WALLET_CLUSTER` | `devnet` | SIWS chain id |
| `SOLANA_WALLET_EMAIL` | `true` | Privy email login (needs `PORTAL_PRIVY_APP_ID` + `<HOST>` in Privy's allowed origins) |
| `SOLANA_WALLET_RPC` | empty | browser never gets the keyed RPC; the site relays |
| `SOLANA_WALLET_LOGIN_TTL` | `600` | |
| `SOLANA_MARKET` / `SOLANA_MARKET_HOST` | `true` / `<HOST>` | Tensor TCMP market (Q5 a) |
| `SOLANA_MARKET_CLUSTER` / `SOLANA_MARKET_SOURCE` / `SOLANA_MARKET_TRADING` | `devnet` / `chain` / `true` | |
| `SOLANA_MARKET_DUST_MINT` | `GoviB1iy2QY5kq9wxw7raKGoAdFc9FHHFsnZaWUpY5C5` | devnet ĐUST |
| `SOLANA_MARKET_TREASURY` | default | |
| `SOLANA_MARKET_RPC_URL` / `SOLANA_MARKET_JUPITER` | empty / `false` | Jupiter has no devnet |
| `SOLANA_MARKET_*_TTL`, `SOLANA_MARKET_INDEX_MAX_AGE`, `SOLANA_MARKET_ART_HOST`, `SOLANA_MARKET_COLLECTIONS` | defaults | |
| `SOLANA_ISLANDS` / `SOLANA_ISLANDS_HOST` / `SOLANA_ISLANDS_CLUSTER` / `SOLANA_ISLANDS_PROGRAM` | `true` / `<HOST>` / `devnet` / `FH1QbyfWsJkmamkuTx9iYRyAKaWn6qnYhRDEvZwcvJv6` | |
| `SOLANA_ISLANDS_RPC_URL` | the devnet RPC URL from the key file (server-side only) | |
| `SOLANA_ISLANDS_ART_FILE` / `SOLANA_ISLANDS_TESTNET_ART` | as 3538172 | |
| `SOLANA_FUB` / `SOLANA_FUB_HOST` / `SOLANA_FUB_CLUSTER` / `SOLANA_FUB_PROGRAM_ID` | `true` / `<HOST>` / `devnet` / default `83hJbmm6…` | |
| `SOLANA_FUB_SERVER_RPC` / `SOLANA_FUB_RPC` | devnet RPC (server) / default | |
| `SOLANA_FUB_OPERATOR_TOKEN` | as 3538172 (from its `.env`, copied server-side) | never printed |
| `SOLANA_BUILDERS` | `false` until the builders program is on devnet (P1 deploy blocked on SOL); then `true` | builder UIs, drip Claim, Buy packs |
| `SOLANA_BUILDERS_PROGRAM` | `BuwUzZezhJSsbQaB1vvcCQiy5GBKW7To7SAnUae1SZkS` | devnet builders instance |

`chmod 640 .env`, then `config:cache && route:cache` (routes depend on these flags) and FPM reload.

## 4. Migrations (once, by hand)

The testnet DB is shared, so run only the Solana files, one by one (a plain `migrate` would run anything else pending
on this branch against testnet's DB). All are additive (new tables; `users.chain` is a new nullable column):

```
cd /home/forge/<HOST>
for f in 2026_12_06_023402_create_sol_fub_tables 2026_12_06_120000_create_sol_fub_tool_grants_table \
         2026_12_07_200001_create_sol_chain_tables 2026_12_07_200002_add_data_to_sol_listings \
         2026_12_07_400001_add_chain_to_users 2026_12_08_100001_create_sol_backfill_cursors_table; do
  php8.5 artisan migrate --force --path=database/migrations/$f.php
done
```

Skip the files whose tables already exist in `flovatar_testnet` (3538172 may have created the FUB ones):
`php8.5 artisan migrate:status | grep 2026_12_0`.

## 5. Assets

On the Mac, in a clean worktree of `feature/solana-site` at the deployed commit: export the site's `MIX_*` values
(public; `ssh … 'grep ^MIX_ /home/forge/<HOST>/.env'`), `npx mix --production`, `node bin/fx-assets.mjs`, then rsync
`public/js`, `public/css`, `public/mix-manifest.json` and `storage/app/fx` to the site; `view:cache` + FPM reload.
If Face ID sign-in is wanted: `npm run portal:privy` too (→ `public/js/portal-privy/`).

## 6. nginx

`GET /sites/{id}/nginx` → edit → `PUT` `{config}`:

- robots per host: replace Forge's `location = /robots.txt { access_log off; log_not_found off; }` with
  `location = /robots.txt { access_log off; try_files /index.php?$query_string; }` (`public/robots.txt` would win
  otherwise; Laravel answers per host: while `SOLANA_SITE_NOINDEX=true` it allows all on purpose, so crawlers fetch
  the pages and see their `noindex`; no sitemap is served then).
- keep a staging guard: `add_header X-Robots-Tag "noindex, nofollow" always;` in the server block.
- no `/portal-api/` proxy needed (pack data is read server-side from `SOLANA_PACKS_PORTAL_API`).

`sudo nginx -t` is run by Forge on PUT; check `curl -sk --resolve <HOST>:443:<server ip> https://<HOST>/robots.txt`.

## 7. Index: backfill, schedule, queue

- First fill (after step 4): `php8.5 artisan sol:backfill --listings` (assets + listings), then
  `php8.5 artisan sol:backfill --events --max-pages=50` (past history; resumable, run it again until every address
  says `complete`).
- **No Laravel scheduler on this site** (it would run testnet's jobs a second time against the shared DB). Add plain
  Forge scheduled jobs instead (`POST /servers/1291506/jobs`, user forge):
  - every 15 min: `php8.5 /home/forge/<HOST>/artisan sol:backfill --listings` (gap filler next to the webhook)
  - hourly: `php8.5 /home/forge/<HOST>/artisan sol:backfill --events --max-pages=5`
- No queue worker needed: the webhook and the data pages work synchronously; FUB/Islands jobs use what 3538172 uses
  today (check its background processes before adding one).

## 8. Helius webhook (owner, devnet)

Helius dashboard → Webhooks → New: network devnet, type **raw** (enhanced also works), URL
`https://<HOST>/sol/api/webhook`, auth header = the `SOLANA_CHAIN_WEBHOOK_SECRET` value (read it on the server, paste
it in the dashboard; never in chat), account addresses:

- flovatar program `5x55XNDyeCaLyjyU8Snb3Amk5m8go6dEewsi7K5Roi5K`
- collections (`config/solana_chain.php` devnet defaults): `GrrGfMfdi73js8m5xzKymEK78GUp1ndzMmGka4X4SUmg` (Flovatars),
  `3HpAwe1LEVgExEi9W6DrUcxVxAUjgdvCSSuGBMGrRbeh` (Flobits), `BX2RrKkyCwoceobyTzyK2UXGtYbyqKysY3sMgzdcS3PL`,
  `6avCnDHrsd84LqdRfngtR8hniCpx7Wo6CVm2SrrmkdeG`, `8kzYkPtQhi6DXCQx86GKiztAnAPYSG7UwgL5uaE2FXLF` (Packs)
- Tensor TCMP `TCMPhJdwDryooaGtiocG1u3xcYbRpiJzb283XfCZsDp`
- builders program `BuwUzZezhJSsbQaB1vvcCQiy5GBKW7To7SAnUae1SZkS` once deployed

Test: the dashboard's "send test" must answer 200; a wrong secret answers 404.

## 9. Smoke checks (through Cloudflare)

| URL | Expect |
|---|---|
| `/` | 200, Solana home with the "Flovatar on Solana" section, banner, `noindex` |
| `/robots.txt` | the Laravel per-host answer (allow all + no sitemap line while noindex), header `X-Robots-Tag: noindex` on pages |
| `/sitemap.xml` | 404 while noindex |
| `/showroom`, `/flovatars/12`, `/collection/<devnet wallet>` | 200 with devnet items |
| `/market` | 200 (TCMP listings) |
| `/dust`, `/rankings`, `/transactions`, `/transactions/<devnet wallet>` | 200; activity shows backfilled rows |
| `/pack` | 200 "Your packs" (connect a devnet wallet that holds a crossed pack) |
| `/islands`, `/fub/studio` | 200 |
| `/login` | Solana sign-in (SIWS) works with Phantom on devnet; `/api/v2/auth/me` → `authenticated: true` |
| `/builder` | Flow-only note (until `SOLANA_BUILDERS=true`) |
| testnet.flovatar.com, solana.flovatar.com, flovatar.com | still 200 and unchanged |

Automated version of this table (plus the Flow host markers, redirects and a wallet sign-in), from the Mac:

```
BASE_SOL=https://<HOST> BASE_FLOW=https://testnet.flovatar.com node tests/e2e/solana-site-smoke.mjs
# + the devnet equip/unequip round trip with a devnet test wallet that owns a Flovatar wearing a Flobit:
SMOKE_DEVNET_OK=1 SMOKE_WALLET_KEY=~/secure/solana-migration/keys/phantom-test-devnet.json BASE_SOL=… BASE_FLOW=… node tests/e2e/solana-site-smoke.mjs
```

Flags that differ from the defaults must be passed (`SMOKE_BUILDERS=1` once builders are on, `SMOKE_MARKET=0` without the
market, `SMOKE_MOVED_ID=<id>` when the Flow host has the index). Report + screenshots: `~/.hermes/cache/scratch/sol-site-smoke/`.
`testnet.flovatar.com` has no Solana host configured, so its "→ Solana" redirect checks FAIL there by design: point
`BASE_FLOW` at a Flow host that shares the staging config, or read those lines as expected.

## 10. Remove

`DELETE /sites/{id}` (removes nginx, cert, deploy script), delete the Forge scheduled jobs, the Helius webhook, the DNS
record; optionally drop the Solana tables from `flovatar_testnet` (only if 3538172 doesn't use them).
