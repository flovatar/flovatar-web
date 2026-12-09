# Solana devnet: operator and release checklist

Use `feature/solana-fub` locally. No public-repo push is needed for review. Keep the site flag off until the chain prerequisites and real wallet acceptance below have passed; the demo is not acceptance for real funds.

## Devnet prerequisites

1. In `fs-fub/scripts` run `pnpm exec tsx fub/preflight.ts <wallet>` and `pnpm exec tsx fub/devnet/enable.ts --operator <dedicated-public-key>`. Compare genesis, both program owners, operator, preserved Islands configuration, template IDs, simulated net cost and post-balance. Never reuse the admin, deployer or Portal relayer as operator. The two programs are already deployed; do not redeploy.
2. With the reviewed plan, authorized admin signer and peer acknowledgement, apply using `fs-fub/docs/FUB-DEVNET-ENABLE.md`. Require finalized readback of `attachCpi`, Island authority/buildings, operator and treasury ATA. A second plan must have no steps. Leave at least 0.3 devnet SOL in the shared payer. Fund **only the separate operator** for item account rent under an approved test budget.
3. Provision a genuine kind-8 voucher, an unbound permanent Island and the exact portal Token-2022 ĐUST mint. A quote, simulation, synthetic voucher or lookalike mint is not delivery. A buyer should be distinct from both payout and treasury. If these conditions fail, stop before a wallet prompt.

## Web site (integrator only; do not deploy just to look at the demo)

- Backup the site's database and take note of the current release. Merge the reviewed portal, Islands and FUB branches locally. Resolve `routes/web.php`, `StealthRoutes.php`, the guest layout, `webpack.mix.js` and shared Privy package; preserve all three features. Keep secrets server-side.
- Build the site using its existing lockfile/release recipe (`npm run production` for Mix; `npm run portal:privy` for a configured embedded wallet). `public/js/solfub.js`, the Mix manifest and the Privy entry manifest must exist in the release. Never put a keyed RPC URL in a browser-visible variable or compiled bundle.
- Set `SOLANA_FUB=true`, `SOLANA_FUB_HOST=solana.flovatar.com`, `SOLANA_FUB_CLUSTER=devnet`, `SOLANA_FUB_PROGRAM_ID=83hJbmm6erKXeBHMLk6XNDLnzFTfUzJW3KUUPkKAEXHz`. `SOLANA_FUB_RPC` is PUBLIC (a gateway or public devnet RPC); `SOLANA_FUB_SERVER_RPC` is server-only. Configure Portal Privy app/client IDs with the correct domain/passkey relying party. `SOLANA_FUB_OPERATOR_TOKEN` must be a high-entropy server-only token; `FUB_TOOL_TOKEN` for draft grants must be different.
- Install PHP dependencies; run `php artisan migrate --force`, refresh config / route / view caches with the site's usual release steps, and restart queue workers if configured. Check `/fub`, `/fub/studio` and `/fub/1` on the Solana host, absence of Solana markup on the Flow host, disabled flag behavior and that private endpoints are not cached at the edge. Roll back by turning the flag off on the Solana host and refreshing caches; **do not** drop user rows or undo an island binding.

## Operator (dedicated process, NOT PHP/JS in the browser)

`node bin/solfub-operator.mjs --help`. On its separate service account set `SOLANA_FUB_OPERATOR_ADDRESS`, `SOLANA_FUB_SITE=https://solana.flovatar.com`, `SOLANA_FUB_SERVER_RPC` and `SOLANA_FUB_OPERATOR_TOKEN`. The default path does not open a signing file:

```sh
node bin/solfub-operator.mjs             # list queued draft IDs
node bin/solfub-operator.mjs 7           # preview exact operations for draft 7
# Only after review; single devnet draft, up to 25 ops at a time:
node bin/solfub-operator.mjs 7 --apply
```

Apply requires `SOLANA_FUB_OPERATOR_KEYFILE` outside the repository/document root, readable only by the service account. No key is passed to the site. The runner refuses the current admin, upgrade authority and unregistered keys. Do not start overlapping runners. Repeat the dry-run after application; `already in sync` plus matching creator-side manifest is the acceptance criterion. Only the creator signs Publish; never let the operator sign for a user.

## Desiglicious later

Use private `feature/solana`, `SOLANA-DEVNET.md` and `SOLANA-BROWSER.md` in that repo. Back up the DB before the additive migration; ensure `sodium`, `gmp` and `bcmath`. Retain Flow defaults (`DESIGLICIOUS_LOGIN_CHAINS=flow,solana`, `DESIGLICIOUS_DEFAULT_CHAIN=flow`). Keep existing Flow tool settings; `SOLANA_FUB_TOOL_URL=https://solana.flovatar.com/api/solfub-tools` and `SOLANA_FUB_TOOL_TOKEN` select the new target for Solana users. Distinguish SIWS **signing origin** from API origin; pin the actual browser host in SIWS domain, URI, origin and CORS. The standalone private tester must use its own pinned origin if enabled. Keep provider keys off for stub acceptance. Do not change global USD or daily limits. Verify the debit and duplicate-refill handling locally before enabling either public flag.
