# Solana FUB builder: `/builder/fub` (testnet FUB v1 UI on Solana)

The FUB studio that lived on testnet.flovatar.com (Flow, stealth `fub`: `fub-v1/*` views, `app/fub-v1.js`) now runs on the
Solana host, wired to the Solana FUB program and the existing Solana FUB services. The Flow host is unchanged.

## Routes (Solana FUB host only, `routes/solfub.php`)

| URL | What |
|---|---|
| `/builder/fub`, `/builder/fub/{draft}` | studio: `.fub-shell` (options left, big preview right), layers/items/budget, Commit (burn vouchers + pick a free island; `?island={asset}` from the island page's "Add FUB" preselects it), Publish, Manage, **Desiglicious 3000** vending machine |
| `/fub/studio[/{draft}]` | 302 → `/builder/fub[/{draft}]`, query kept (`?mock=1`) |
| `/fub` | Solana FUB directory (unchanged behaviour; links point to `/builder/fub`) |
| `/fub/{id\|address}` | F.U.N. builder (v1 markup, `solfubBuilder`) — mint with ĐUST (`fun_mint`) |
| `/fub/{id}/fun/{serial}` | F.U.N. page (v1 markup, `solfubFun`) — reads the Core asset in the browser |

Nav: `FUB` → `/builder/fub` in the v2 **Builder** submenu, only when `Chain::isSolana() && CrossChain::fubHere()`.

## Code

- Views: `resources/views/solfub/v1/{studio,show,fun}.blade.php` (+ `partials/head`), ported from `fub-v1/*`. No user data in
  the HTML: drafts, items and chain state load in the browser; user art only through `<img>`.
- JS (`resources/js/solfub/index.js`): `solfubFubStudio(draftId)` = `solfubStudio` (Solana chain/API logic, unchanged) +
  `machineMixin` (`machine.mjs`) composed with `mix()` (keeps getters); `solfubBuilder`, `solfubFun`.
- Vending machine: `machine.mjs` talks to Desiglicious only through `assistant/session.mjs` (`openConversation`, `request`
  with the `MACHINE_PATHS` allowlist, `transcribe`, `prepareRefill`/`approveRefill`). Token + draft grant never leave
  the session closure. Refill = FUB `refill_tank` burning Solana ĐUST; credited once finalized. See `docs/SOLFUB-ASSISTANT.md`.
- Sign-in: the site wallet (`window.FlovatarWallet`, SIWS). If the site session outlives the wallet connection (new tab), signing
  reopens the wallet picker and waits (`ensureSiteAdapter`).
- Voucher art: `SOLANA_CHAIN_ART_HOST` + `/api/image/template/{id}` (Flow-side art origin; empty = this site).

## Program notes found in QA

- `fun_mint` refuses a buyer who is the FUB's payout wallet (`payout_ata` = buyer ATA → Anchor 2040,
  ConstraintDuplicateMutableAccount). The builder now says so instead of failing in simulation.
- Chain item ids start at 0: the builder's "pick an item" check must not treat item 0 as empty.
- After Commit, items reach the chain through the operator sync (`bin/solfub-operator.mjs <draft> --apply`, `docs/FUB-OPERATOR.md`);
  Publish is enabled once the manifest rebuilt from the program's events matches the draft.

## Tests

`tests/Feature/SolFubBuilderTest.php` (routes, v1 markup, redirects, nav on Solana only, Flow nav bytes unchanged),
`SolFubTest`, `SolFubAssistantTest`, `tests/js/solfub-assistant.test.mjs` (machine path allowlist).
