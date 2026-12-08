# Asset pipeline: JS/CSS built by GitHub Actions, unpacked by the Forge deploy

The Forge box (3.8 GB RAM, five sites) cannot run webpack: Laravel Mix got OOM-killed (`rc=137` in `~/.locks/heavy.log`)
and took MySQL with it. So production assets are built off the box, on every push, and the deploy only unpacks them.

## Build (`.github/workflows/assets.yml`)

- Runs on every push to `develop` (sites `testnet` + `solana` + `staging`: all three hosts deploy develop) and
  `relaunch/laravel12` (`prod`); manual runs: Actions → assets → Run workflow (pick the branch,
  optional `sites` = `testnet,solana,staging,prod`, `force`).
- `staging` = staging.flovatar.com: develop code on Flow MAINNET with a copy of the prod DB (preview of the next
  release). Its build env has the same values as `prod.env`; keep the two in sync.
- Per site: `npm ci`, the site's public build env `.github/build-env/<site>.env` (`set -a`), `npm run production`
  (Mix + `bin/fx-assets.mjs`), `npm run portal:privy -- --force` when the env file sets `BUILD_PORTAL_PRIVY=1`, then
  `.github/scripts/check-assets.mjs` (every manifest entry exists with `?id=` = md5, every `webpack.mix.js` output is in
  the manifest or in `storage/app/fx`, fx-assets ran, portal-privy entry present).
- Publishes a single-commit ref **`refs/assets/<site>`** (force-pushed with the default `GITHUB_TOKEN`, no repo secrets):
  `public/js`, `public/css`, `public/mix-manifest.json`, `storage/app/fx`, plus `BUILD_SHA` (source commit),
  `BUILD_SITE`, `BUILD_INPUT`, `BUILD_RUN` (run URL) and `FILES.sha256`. It is not a branch: it never shows up in
  clones, branch lists or PRs and can't be merged. Look at it with
  `git fetch origin refs/assets/testnet && git show FETCH_HEAD:BUILD_SHA`.
- Commits that only touch PHP/Blade/docs (`app/ bootstrap/ config/ database/ routes/ tests/ docs/ lang/ storage/
  resources/views/ resources/lang/`, root `*.md`, composer files, `phpunit.xml`, `artisan`) re-publish the previous
  build of that site with the new `BUILD_SHA` (~20 s instead of a full build). Anything else rebuilds.

## Build env (`.github/build-env/<site>.env`)

Only the `MIX_*` lines of the site's server `.env` and the variables they reference (`PUSHER_APP_CLUSTER`, …). Mix
embeds these values in the browser JS, so they are public by design. **Never put a secret here** (no `*_SECRET`,
private keys, API tokens). When a `MIX_*` value changes on the server, copy the line here too and push; the next
deploy picks the new build up.

## Deploy (Forge deploy script of testnet 3515588, solana 3538172, staging 3540939; prod 3514579 once `relaunch/laravel12` has this pipeline)

1. `git fetch origin $FORGE_SITE_BRANCH` → `TARGET` (the checkout is not touched yet).
2. Every 20 s for up to 9 min: `git fetch --depth=1` of `refs/assets/<site>` into `~/.deploy-assets/<site>.git`
   until its `BUILD_SHA` = `TARGET`. No build → the deploy FAILS with the old code and old assets intact.
3. Unpack into `~/.deploy-assets/<site>-stage`, check `BUILD_SITE` + `sha256sum -c FILES.sha256`.
4. Back up the live `public/js public/css public/mix-manifest.json storage/app/fx` to `~/.deploy-backup/<site>/` (last 5).
5. `git merge --ff-only TARGET`, copy bundles (overlay), replace `storage/app/fx`, manifest last.
6. composer, migrations (testnet + staging; staging migrates only its own copy `flovatar_staging`), caches, FPM
   reload, … unchanged. Staging has no queue worker, scheduler, stream daemon or headless build.

So: push, wait for the green `assets` run (or don't: the deploy waits), press Deploy in Forge.

Rollback of assets only: `tar xzf ~/.deploy-backup/<site>/<ts>-<sha>.tgz` in the site dir + `view:clear && view:cache`
+ FPM reload.
