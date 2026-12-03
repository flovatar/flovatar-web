# Site v2 (refreshed design)

The 2026 visual refresh of flovatar.com: one design system (type, colours, buttons, cards, section headers, spacing, nav,
footer) applied to every page **without changing page structure or behaviour**. Code: `App\Support\SiteV2`,
`resources/scss/v2.scss` + `resources/scss/v2/*`, `resources/views/partials/v2/*`, `resources/views/v2/*`.

## Flag

`SITE_V2_MODE = off | stealth | on` (unset = off; invalid = off). It is the Stealth feature `site_v2` (`docs/STEALTH.md`):

| Mode | Who sees v2 |
|---|---|
| `off` | nobody: every page is byte-identical to the pre-v2 site (no `site-v2` class, no `v2.css`, old markup branches) |
| `stealth` | stealth requests only (signed `fl_s` cookie from the unlock link, or an admin wallet session); their responses are `private, no-store`. Anonymous visitors, crawlers and static (headless) builds get the `off` output |
| `on` | everyone; static shells are built with the v2 look (rebuild them after the switch: `headless:build --shells --items --sitemap`) |

After changing the mode: `php artisan config:cache`, reload FPM, rebuild the static shells.

## How it is wired

- `SiteV2::active()` = `Stealth::visible('site_v2')`. The layouts (`layouts/guest.blade.php`, `login.blade.php`) add the body
  class `site-v2` (homepage: also `v2-nav-flow`, the hero starts below the navigation) and link `mix('css/v2.css')` right
  after `app.css` (`SiteV2::cssUrl()`).
- **Every rule of `v2.css` is scoped under `.site-v2`** (`SiteV2Test` parses the built file), so the stylesheet cannot
  affect the flag-off site even if it were loaded.
- Markup that differs sits behind `@if(\App\Support\SiteV2::active()) … @else <v1> @endif`:
  navigation (`partials/v2/navigation`), footer (`partials/v2/footer`, which also replaces the "powered by" band),
  Explore (`v2/explore`: retired tiles removed) and the ĐUST page (`v2/dust`: Đ spelling, shipped utilities only).
  Everything else is CSS only.
- `SiteV2::polish()` maps `Ð` (U+00D0), which the v1 views use for the token symbol, to `Đ` (U+0110) in the page slot.

## Stylesheet structure (`resources/scss/v2/`)

| Partial | Content |
|---|---|
| `_tokens` | CSS custom properties on `body.site-v2`: colours (`--v2-night`, `--v2-deep`, `--v2-line`, `--v2-pink`, `--v2-yellow`, …), fonts (`--v2-f-giant/head/label/body`), spacing scale `--v2-s1..s9`, `--v2-pad`, `--v2-sec`, `--v2-navh` |
| `_mixins` | `v2-label`, `v2-head`, `v2-giant`, `v2-surface`, `v2-well`, `v2-btn-face/hover/press`, `v2-focus` |
| `_legacy-map` | **generated** by `bin/site-v2-legacy-map.py`: v1 palette + radii of the page partials remapped to the tokens (panels → keyline surfaces, wells, muted labels, square corners). Re-run the tool after changing a mapped v1 partial (`--check` verifies it is current) |
| `_base`, `_type` | canvas, links, focus, Korolev caps headings, helpers `.v2-wrap`, `.v2-sec`, `.v2-giant`, `.v2-kicker`, `.v2-lede` |
| `_buttons` | one shape, three skins: primary (`.v2-btn`, legacy `.btn`), secondary (`.v2-btn--ghost`, legacy `.btn-lilac/.btn-gray/.btn-purple/.btn-outline`), ghost link (`.v2-lnk`); green/red/pink keep their meaning |
| `_tags`, `_section`, `_cards`, `_forms`, `_modal` | `.v2-tag`, numbered section header `.v2-sh`, `.v2-card`, fields, pagination, dialogs |
| `_nav`, `_footer` | the v2 chrome |
| `_pages` → `_page-content`, `_page-dust`, `_page-data`, `_page-builders` | per page group refinements (same markup) |
| `_home` | homepage (home-v2 view) |

Section headers of the data pages are numbered with a CSS counter on `.title-row` (no markup change).

The ĐUST ⇄ FLOW swap widget, the buy-ĐUST widget and the rate chip are styled on their own roots
(`.dust-swap-section`, `.bd-box`, `.dust-rate-chip`), so the partials look the same wherever they are embedded.

## Cascade order

The feature stylesheets (`/fx/*.css`: passkey, swap, market, quests, TerraKit check, islands, FUB, Pack Rewind) are linked
**after** `v2.css`. A v2 rule for one of those components must therefore outrank the v1 rule by specificity (the generated
legacy map always does: same selector + `.site-v2`); an equally specific hand-written rule loses. When trying CSS on a live
page, put the stylesheet where `v2.css` sits, not at the end of `<head>`.

## Transaction loader ("The Transtator")

In v2 the two v1 loaders (the full-screen bouncing ball while the wallet is open, and `.loader-widget`) are not rendered;
`partials/v2/tx-loader.blade.php` mounts `<div id="tx-loader">` + `js/tx-loader.js` instead (own bundle,
`resources/js/tx-loader/`, styles `resources/scss/v2/_tx-loader.scss`). The module builds its own markup client-side, so
it works the same in server-rendered pages and headless shells.

- **Minimized by default** (Luca, 2 Dec 2026): every wait is a toast in the bottom corner that never blocks the page: a
  tiny live Transtator (a Flovatar dissolving into its own pixels), the state line, four real status steps and the tx chip
  (Flowscan, testnet.flowscan.io on testnet). Click / Enter / Space opens the full overlay (modal, focus trapped);
  "Minimize" or Esc goes back. Full screen only when needed (Luca, 3 Dec 2026): while a wallet / passkey prompt is
  open the overlay guards the page (Minimize/Esc locked until the 25 s "no popup?" hint) and minimizes by itself once the
  transaction is sent; plain work (`kind: 'work'`) never takes the screen. Nothing is remembered between transactions.
  Sealed: short celebration, closes after 4 s. Failed / cancelled: stays until closed. After 20 s lore lines rotate.
- **API**: `window.txLoader.start({kind: 'wallet'|'passkey'|'work', label, retry, flovatar})`, `.status(n | fclStatus, txId)`
  (1 pending · 2 finalized · 3 executed · 4 sealed · 5 expired; pass the FCL status object so a sealed transaction that
  carries an error becomes a failure), `.success(msg)`, `.error(msg, {retry, declined})`, `.declined()`, `.done()`
  (close quietly), `.expand()`, `.minimize()`, `.state`. "Try again" only shows when a `retry` callback was given.
- **No edits needed in the bundles**: `adapter.mjs` maps the site events (`loading-start`, `waiting-seal`,
  `executing-transaction`, `loading-completed`, `transaction-error`; a start that never submits a transaction closes
  quietly), and `resources/js/flow/fcl-tx.js` (`mutate()`, used by every transaction file) reports the prompt and the
  real Flow statuses of each transaction when `window.txLoader` exists. Without it (v1) `mutate()` is unchanged. A new
  flow that calls `fcl.mutate` directly should call `txLoader.status(transaction, txId)` in its subscribe callback
  (see `runTx` in `resources/js/app/evm.js`). `loading-start` may carry `{kind: 'work', label}` for waits with nothing to sign.
- **Errors**: `appData.handleTransactionErrorMessage` keeps the v1 error modal closed while `window.txLoader` exists; the
  loader shows the message (short readable reason in the toast, raw text under "Technical details" in the overlay).
  A `transaction-error` with nothing running (e.g. "The swap could not be quoted") is a plain notice.
- **Which Flovatar**: the one named by the caller → the Flovatar picture next to the pressed control → the Flovatar of the
  item page → the visitor's first Flovatar (remembered when a page read their collection) → a community pick from the
  homepage list (`SiteV2::loaderPicks()`, `config/site_v2.php`), a different one each transaction. One SVG request
  (`/api/image/nobg/{id}`, same origin), nothing else during a transaction.
- QA handle: `window.txLoader._` = `{ctl, view}` (`view.freeze(ms)`, `ctl.cfg` timers). Tests: `tests/js/tx-loader.test.mjs`.

## Checks

- `php artisan test --filter=SiteV2Test`: off / unset / anonymous-stealth byte parity, stealth + on output, v2 chrome,
  Explore and ĐUST page content, swap widget presence, scoping of the built stylesheet.
- `bin/stealth-parity.py check <host> --features site_v2 --expect site_v2 --stealth-url-file <file>`: no trace for
  anonymous visitors, visible and private with the unlock cookie.
- Flag-off parity against the previous release: build the static shells of both commits with `headless:build --shells
  --out=<dir>` and `diff -r` them (only the mix `?id=` hashes may differ).
