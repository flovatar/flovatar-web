# Takeover layer, avatar overlay tool, hidden code page

Code: `App\Support\Takeover`, `App\Http\Controllers\TakeoverController`, `config/takeover.php`, `routes/takeover.php`,
`resources/js/standalone/{takeover,pfp-tool}.js` (+ pure helpers `*-core.mjs`), views `resources/views/takeover/*`.
Tests: `php artisan test --filter=TakeoverTest`, `node --test tests/js/takeover.test.mjs`.

## Modes (stealth gate, `docs/STEALTH.md`)

| Variable | Feature | What exists while visible |
|---|---|---|
| `TAKEOVER_MODE` | overlay layer on every page | `window.TAKEOVER` + `<script src="/fx/k.js">` in the layout, `GET /api/v2/takeover` |
| `PFP_TOOL_MODE` | avatar overlay tool | page `/{PFP_TOOL_PATH}` (static shell), `/fx/j.js`, `tool` section of `/api/v2/takeover` |
| `PUZZLE_MODE` | hidden code page | page `/{PFP_TOOL_PATH}/{PUZZLE_CODE}` (static object only while on) |

`off` = nothing: no route, no markup, no script, no static object (byte-identical pages). `stealth` = only stealth
requests (fl_s cookie / admin wallet session); static builds, the edge cache and everyone else get the `off` output.
`on` = public. Unset = off. Other settings: `PFP_TOOL_PATH` (default `pfp`), `PUZZLE_CODE` (8–64 chars `[A-Za-z0-9-]`,
server `.env` only — the code never appears in the repository, a bundle or any other page), `PUZZLE_QUEST_KEY` (the
ĐUST quest the hidden page offers), `TAKEOVER_CONFIG_PATH`, `TAKEOVER_ASSETS_DIR`, `TAKEOVER_CONFIG_URL`,
`TAKEOVER_CONFIG_TTL` (edge cache of the runtime config, default 60 s).

A mode change needs `config:cache` + `route:cache` (deploy does both) and a static rebuild: overlay on/off changes every
page (`headless:build --shells --items`), tool / hidden page = `headless:build --shells`.

## Runtime config (no deploy needed)

All content lives on the server, outside the repository: `storage/app/takeover/config.json` + `storage/app/takeover/assets/`.
Edit the file and the site follows within the edge TTL. `GET /api/v2/takeover` only ever returns the phase whose
`from` has passed (future texts never leave the server), the next target time + label, and the tool settings while that
feature is visible. Assets are served only when declared in `assets`, published (`from`) and their feature is visible.

```json
{
  "until": "2030-01-31T00:00:00Z",
  "glyph": "glyph.svg",
  "signature": "short line shown under the text",
  "labels": {"next": "next", "dismiss": "hide", "calm": "calm", "open": "effects", "now": "now"},
  "glitch": {"min": 25, "max": 70, "intensity": 0.6},
  "assets": {"glyph.svg": {"for": ["takeover", "puzzle"], "from": "2030-01-01T17:00:00Z"},
             "overlay.svg": {"for": ["pfp"], "from": "2030-01-10T17:00:00Z"}},
  "phases": [
    {"id": "p1", "from": "2030-01-01T17:00:00Z", "style": "glitch", "title": "TITLE", "text": ["line", "line"],
     "link": {"url": "/somewhere", "label": "label"}, "next": {"at": "2030-01-04T17:00:00Z", "label": "label"},
     "glitch": {"min": 20, "max": 50}},
    {"id": "p2", "from": "2030-01-10T17:00:00Z", "style": "liberated", "title": "TITLE", "text": "line"}
  ],
  "tool": {"overlay": "overlay.svg", "tag": "example.com/path", "title": "…", "intro": "…",
           "labels": {"show": "…", "square": "…", "portrait": "…", "invalid": "…", "notfound": "…", "loading": "…"}},
  "puzzle": {"title": "…", "message": ["…"], "labels": {"claim_title": "…", "claim_text": "…", "claim": "…", "signin": "…",
             "signed_out": "…", "not_eligible": "…", "done": "…"}}
}
```

Styles: `glitch` (bursts + strip), `liberated` (calm strip, no bursts), `calm` (strip only). Links: same-site paths or
https only. Stealth testers can preview any moment with `GET /api/v2/takeover?at=<ISO time>`, or on any page with
`?tk_at=<ISO time>` (the scripts forward it; the server ignores it for everyone else).

Signature + Flovan time (since Dec 2026):
- `signature` per phase: a phase's own `"signature"` wins over the file's global one (`null` / `""` in the phase = no
  line for that phase). So a line that changes on a date is two phases, not an edit at the switch time.
- `"ft": true|false` (file-wide, a phase may override): the "FT …" stamps in the strip — next to the signature, under
  the next-target label, and the live FT clock. **Default OFF** (key missing or not a boolean true). With FT off and no
  `next`, the right-hand clock block is not drawn at all.

Effect-only phases — "glitch only" (Dec 2026, Luca: "just keep the video effect, remove the banner and the text"):
- A phase with `"strip": false` (or the file-wide `"strip": false`), or simply without `title`, `text` and `link`, has
  NO strip: no text, no buttons, no signature, no FT, nothing in the layout (the spacer stays 0). The API then sends
  `strip:false`, `title:null`, `lines:[]`, `link:null`, `signature:null`, `labels:[]` (no words leave the server) and
  `next` without its label. Only the glitch bursts run (`style: glitch`, timing from `glitch`).
- Mask flash: the file's `glyph` asset (e.g. `mask-glyph-light.svg`) shows for a moment in a random free corner —
  `"mask": {"min": 40, "max": 90, "msMin": 150, "msMax": 300, "size": 40}` = defaults (key missing = defaults; `false`
  / `null` = no flashes; clamped to ≥ 20 s apart, 80–400 ms, 24–64 px). Opacity 0.6, `pointer-events:none`, below the
  site nav and above the env banner, never on a link/button/field/nav (9-point `elementsFromPoint` check; no free
  corner = skip this one). Not within 1.5 s of user input.
- Quiet pages: nothing at all (no bursts, no mask) on wallet / transaction / sign-in pages — any path segment in
  `QUIET_SEGMENTS` (`takeover-core.mjs`: builder, pack(s), collection, passkey, login, admin, checkout, sign, claim, swap,
  wallet, …) or in the file's `"quiet": ["segment", …]`; and while a dialog / wallet popup / tx loader (`.txl`) is open.
- `prefers-reduced-motion: reduce` = no bursts and no mask. The strip's Calm/× preferences don't apply (no strip).
- Older servers (prod before the site-v2 release) don't send `strip`/`mask`: the script derives effect-only from the
  empty title/text/link and uses the mask defaults, so the same `k.js` + config work on both.

```json
{"until": "2026-12-24T00:00:00Z", "glyph": "mask-glyph-light.svg",
 "assets": {"mask-glyph-light.svg": {"for": ["takeover"]}},
 "glitch": {"min": 25, "max": 70, "intensity": 0.6},
 "phases": [{"id": "g01", "from": "2026-12-10T15:00:00Z", "style": "glitch", "strip": false,
             "mask": {"min": 40, "max": 90, "msMin": 150, "msMax": 300, "size": 40}}]}
```

## Overlay guarantees

- No wallet interaction: the script never calls FCL, login/nonce or signing code; its UI is in a closed shadow root, so
  the site's login-intent prefetch never fires on it (unit test greps the source).
- Never covers the page's controls: the strip reserves its height at the end of `<body>`, hides while any dialog,
  wallet popup (FCL/WalletConnect iframes) or the transaction toaster is visible, sits below site modals; the glitch
  layer is `pointer-events: none`.
- Accessibility (WCAG 2.3.1): every burst frame stays ≥ 340 ms (≤ 3 changes per second), bursts shift hue rather than
  brightness, no burst within 2 s of user input, `prefers-reduced-motion` = no bursts / no typing effect, "calm" turns
  bursts off, × hides the strip until the next phase.
- Cost when off: zero bytes. When on: `k.js` (~15 KB) + one edge-cached JSON per page view.

## Avatar overlay tool

Client-side only: `/api/image/{id}` (same origin, edge-cached) → blob `<img>` (no canvas taint, SVG sandboxed) →
canvas with the overlay image (or a clearly marked placeholder while the config has none) → PNG 1080×1080 and
1080×1350 with a small tag. The connected wallet's Flovatars are listed only from FCL's stored session
(`currentUser().snapshot()`) — never a wallet prompt.

## Hidden code page + code quest

The page exists only at the exact code path while `PUZZLE_MODE` is visible (`StaticSiteBuilder::configuredShells()`
builds/removes the object; never in the sitemap). No claim box since 2026-12-07: the ĐUST Quests pages and endpoints
were removed from the Flow site (they needed Flow passkey accounts, which are on hold). The `quests:create-code` CLI and
the quest tables stay.

## Checks

`bin/stealth-parity.py` knows the features `takeover`, `pfp`, `puzzle` (markers + routes) for `snapshot`/`diff`/`check`.
