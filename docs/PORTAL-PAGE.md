# flovatar.com/portal (Flow host)

The Portal page on the Flow site: it tells the story, says plainly that the other side is Solana, and links to the
crossing UI (the Portal on the Solana site). Copy source: the campaign spec `web/PORTAL-PAGE-COPY.md` (Flow = home, no
deadline, no price, "Solana" said plainly here).

| Piece | Where |
|---|---|
| Flag + URLs | `config/portal_page.php` (`PORTAL_PAGE_*`) |
| Helper | `App\Support\PortalPage` (`mode()`, `enabled()`, `url()`, `crossingUrl()`, `testRunUrl()`) |
| Controller | `App\Http\Controllers\PortalPageController` (`show`, `notify`) |
| Routes | `GET /portal` → `portal.page`, `POST /portal/notify` → `portal.notify` (always registered) |
| View | `resources/views/portal-page.blade.php`, `partials/portal-page/notify.blade.php` |
| Assets | `resources/scss/portal-page.scss` → `css/portal-page.css`, `resources/js/portal-page.js` → `js/portal-page.js` (bundles `resources/js/portal/porthole.js`, the WebGL porthole of the Solana Portal page, same file) |
| Tests | `tests/Feature/PortalPageTest.php` |

## Modes (`PORTAL_PAGE_MODE`)

| Mode | Page | Nav item "The Portal" | Notify form |
|---|---|---|---|
| `off` (default) | 404 (`/portal` and `/portal/notify`) | no | no |
| `tease` | story hero (CONTACT RESTORED) + Get notified + Try the test run + story/cards + test run box + FAQ 1–8 + scam box | yes | yes |
| `announced` | S11 (16 Dec 2026): hero CONTACT CONFIRMED + "**Crossing not open yet.** Targeted for `PORTAL_PAGE_OPENS`, with the Solana mainnet launch." + Get notified + Explore the test site + story/cards + test run box (devnet: nothing permanent) + FAQ (9, no crossing steps) + scam box | yes | yes |
| `live` | hero "The Portal is open" + **Start crossing** (link to the crossing UI) + How it works (4 steps) + Before you cross + story/cards + FAQ 1–10 + scam box | yes | no |
| `paused` | live layout + yellow banner "closed for a moment", Start crossing disabled, notify form under the hero, H1 "The Portal", FAQ without "When does the Portal open?" | yes | yes |

Off changes nothing: every other page renders byte for byte as before (proved with a render probe of 15 paths × 5 flag
variants × with/without the stealth cookie; the only difference is `/portal` itself, whose 404 is now edge-cacheable
like other public 404s). The page has its own stylesheet scoped under `.pp`, so it looks the same inside the v1 nav
(anonymous visitors while `SITE_V2_MODE` is stealth/off) and inside the v2 nav.

Other keys:
- `PORTAL_PAGE_STEALTH_MODE`: what stealth-unlocked requests (fl_s cookie / admin wallet session) see instead, e.g.
  `live` while the public sees `tease` (stage the live page before the GO). Those responses are `private, no-store`.
- `PORTAL_PAGE_CROSSING_URL`: "Start crossing". Empty = `SOLANA_PORTAL_URL` (`App\Support\Chain::portalUrl()`).
- `PORTAL_PAGE_TEST_RUN_URL`: "Try the test run" (default `https://solana.flovatar.com`).
- `PORTAL_PAGE_CARD_FUNDING=true`: step 2 says "Add SOL with card or Apple Pay" (only once Privy funding is on mainnet).
- `PORTAL_PAGE_OPENS`: target window of the crossing in the tease/announced copy, read as "targeted for …" (default
  `January–February 2027`). Never a countdown.
- `PORTAL_PAGE_REVEAL_FUB_AT` / `PORTAL_PAGE_REVEAL_DESIGLICIOUS_AT`: ISO times of the campaign beats that reveal them
  (S12 / S13, e.g. `2026-12-18T17:00:00Z` / `2026-12-20T17:00:00Z`). Before them the tease/announced copy names neither:
  story + FAQ say "the Islands, where every TerraKit becomes an island, and more on the way", the test-site box lists
  "the Islands, the builders and the market", the last FAQ is "What about the Islands and TerraKits?". From the FUB time:
  "the Islands, the FUB and more on the way" + the FUB FAQ; from both: the full line (+ Desiglicious, ĐUST economy).
  Unset/unreadable (default) = never named; `live`/`paused` always name everything. The switch is time-based (no flip,
  no deploy; the edge copy follows within its TTL). Stealth testers preview another moment with `/portal?pp_at=<ISO>`
  (response `private, no-store`).
- `PORTAL_PAGE_OG_TEASE` / `PORTAL_PAGE_OG_ANNOUNCED` (empty = the tease still) / `PORTAL_PAGE_OG_LIVE`: absolute og:image URLs of the 1600×900 campaign stills. They are not in
  this repo (public before the campaign posts them); empty = `share.png`.

Entry points follow the page: while the mode is not `off`, `PortalPage::url()` (and so `SolanaPointers::portalUrl()`, the
chain pill's "Visit the Portal", the builder notice, the /islands + /fub panel) is `route('portal.page')`; while off it
is the Portal on the Solana site, as before. Use `PortalPage::url()` for any new "Portal" link (home card, CTAs).

## Notify form

`POST /portal/notify {email, consent, hp}` (JSON, CSRF through `/csrf-token` like every POST of the edge-cached site).
- Honeypot `hp` filled → `{ok, state: done}`, nothing stored.
- Limits per IP: 5/min, 30/h (→ 429 `busy`). Per address: one real attempt per hour; repeats get the same answer and
  send nothing. The CRM's own rule also keeps one confirmation email per address per 10 minutes.
- Valid → `App\Services\Crm\NewsletterSignup::subscribe()` (double opt-in confirmation through Resend, `/api/crm/confirm`)
  with source `portal-<mode>` for NEW contacts, then the contact joins the static CRM list **`portal-notify`** (created on
  first use) and gets the tag **`portal`**; `meta.portal_consent_at` = when the box was ticked. Already-subscribed
  contacts join the list without a second opt-in (`state: already`, "You're already on the list"). Bounced/complained
  contacts get the generic answer and are not added.
- Answers: `done` / `already` (200), `invalid` / `consent` (422), `busy` (429/503). The page shows the spec copy from the
  form's `data-msg-*` attributes.
- Only confirmed (`subscribed`) contacts are ever mailed by a campaign. Send the GO email to the `portal-notify` list.

## Flipping it (prod: flovatar.com, Forge 3514579)

The flip is env + config cache; no deploy, no route cache change:

```
cd /home/forge/flovatar.com && cp .env ~/env-backups/.env.pre-portal-$(date -u +%Y%m%dT%H%M%SZ)
# set PORTAL_PAGE_MODE=tease (14 Dec 16:45 UTC) / live (16 Dec GO) / paused (rollback) / off
php artisan config:cache
```

Behind the headless Worker (prod): the Worker must proxy `/portal` to the origin (`headless/worker/worker.js` PROXY +
EDGE_CACHEABLE have `/portal`; deploy the Worker once before the first flip). Static shells (home, marketplace, …) carry
the nav: rebuild them after a flip (`php artisan headless:build --shells`, or wait for the hourly build) so the nav item
appears there too. The page itself is edge-cached for 60 s (+ stale-while-revalidate): a flip shows within a few minutes.
