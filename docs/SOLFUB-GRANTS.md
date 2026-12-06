# Solana FUB: Desiglicious draft grants

The design assistant (Desiglicious) can edit **one** Solana FUB draft for its owner. It is the Solana twin of the Flow
`api/fub-tools` API and speaks the same protocol as Desiglicious `App\Services\Fub\WebDraftClient`, so a Desiglicious
instance only needs a different `FUB_TOOL_URL`.

Files: `routes/solfub-tools.php` (required by the last line of `routes/solfub.php`), `app/Support/SolFubTools.php`,
`app/Http/Controllers/SolFub/SolFubToolGrantController.php`, `app/Http/Controllers/SolFub/SolFubToolController.php`,
`app/Models/SolFubToolGrant.php`, `database/migrations/2026_12_06_120000_create_sol_fub_tool_grants_table.php`,
`resources/views/solfub/partials/tool-grant.blade.php`, `tests/Feature/SolFubToolTest.php`.

## When it exists

All of these must hold, otherwise none of the routes are registered (and the controllers check again per request):

| Condition | Source |
|---|---|
| Solana FUB active (`SOLANA_FUB=true`, host, program id) | `App\Support\SolFub::active()` |
| Cluster is exactly `devnet` (localnet and mainnet: no tool API) | `SOLANA_FUB_CLUSTER` |
| Request host is `SOLANA_FUB_HOST` | `Route::domain()` + `SolFub::onHost()` |
| `FUB_TOOL_TOKEN` is set, at least 32 chars, and **not** equal to `SOLANA_FUB_OPERATOR_TOKEN` | `config('fub.tool_token')` |

`FUB_TOOL_TOKEN` is the same server-to-server secret the Flow tool API uses (`config/fub.php`); it lives only in the two
servers' environments, never in a browser.

## Security model

- **Two credentials on every tool route**: `Authorization: Bearer <FUB_TOOL_TOKEN>` (else 401) **and**
  `X-Fub-Grant: <grant>` (else 403). The browser session is never consulted: a signed-in wallet without both headers
  gets 401.
- **Grant** = `sfg1_` + 43 base64url chars (32 random bytes). Only its sha256 is stored (`sol_fub_tool_grants.token_hash`);
  the secret appears once, in the owner's create/refresh response (`Cache-Control: no-store, private`,
  `Referrer-Policy: no-referrer`).
- **Scope**: one draft, bound to the exact base58 wallet that minted it (case-sensitive `hash_equals`). Dead when it
  expires (12 h, `SolFubTools::GRANT_TTL`), is revoked, is replaced by a newer grant (one live grant per draft), the draft is
  abandoned, or the draft's owner is not exactly the minting wallet.
- **Rules**: every write goes through `SolDraftEditor` (the studio's validation, the program's limits), called with the
  minting wallet. No extra validation layer; field names are the studio's (`royalty_bps`, `curve_bps`, ...).
- **Off chain only**: writes are accepted only while the draft is a `sketch` (409 otherwise: a committed draft's edit would
  make the operator write to the chain). Reads (`grant`, `draft`, `items/{id}/svg`, `validate-svg`) work in any status.
  There is no route for operator, commit, sync, publish, additions, mint, payments or other drafts, and the draft
  snapshot omits `operatorDoc` and the operator log.
- Destructive calls (`DELETE items/{id}`, `DELETE layers/{key}` with items) need `?confirm=1`, which Desiglicious sends only
  after the user clicked Confirm.

## Owner API (browser, signed-in wallet session + CSRF)

Base: `https://<SOLANA_FUB_HOST>/api/solfub/tool-grant`, throttle 30/min. The draft must belong to the signed-in wallet
(else 404); not signed in: 401.

| Method | Path | Result |
|---|---|---|
| GET | `/{draftId}` | `{draftId, active, expires, lastUsed}` (no secret, no hash) |
| POST | `/{draftId}` | 201 `{grant, expires, draftId, address, toolUrl, ttl}`; any earlier grant of the draft dies |
| POST | `/{draftId}/refresh` | 200, same body: new secret + new expiry for an existing (maybe expired) non-revoked grant; old secret dies. 404 if there is none |
| DELETE | `/{draftId}` | `{draftId, revoked, active: false, expires: null, lastUsed: null}` |

## Tool API (Desiglicious server)

Base (`FUB_TOOL_URL` in Desiglicious): `https://<SOLANA_FUB_HOST>/api/solfub-tools`, throttle 240/min, no CSRF.
Headers on every call: `Authorization: Bearer <FUB_TOOL_TOKEN>`, `X-Fub-Grant: <grant>`, `Accept: application/json`.
Responses: `Cache-Control: no-store, private`. Validation errors: 422 `{message, errors}`.

| WebDraftClient | Method + path | Body | Response |
|---|---|---|---|
| `grant()` | GET `/grant` | | `{address, draftId, expires (unix), status, chain: "solana", cluster: "devnet"}` |
| `draft()` | GET `/draft` | | `{draft}` (studio snapshot: layers back to front, items, settings, budget) |
| `validateSvg($svg, $large)` | POST `/validate-svg` | `{svg, large}` | `{ok, size, large, errors, removed, dangerous, warnings, version, sha256}` |
| `updateDraft($in)` | PATCH `/draft` | `name, description, royalty_bps, unique, max_supply, license` | `{draft}` |
| `addLayer($in)` | POST `/layers` | `name, required, key?` | `{layer, draft}` |
| `updateLayer($key, $in)` | PATCH `/layers/{key}` | `name, required` | `{draft}` |
| `reorderLayers($keys)` | POST `/layers/reorder` | `{keys: [every key, back to front]}` | `{draft}` |
| `moveLayer($key, $pos)` | POST `/layers/reorder` | `{key, position}` (0 = back, clamped) | `{draft}` |
| `deleteLayer($key)` | DELETE `/layers/{key}?confirm=1` | | `{draft}` |
| `addItem($in)` | POST `/items` | `layer, name, description, rarity, price, max_mint, curve_bps, price_cap, large, svg` | `{item, report, draft}` |
| `itemSvg($id)` | GET `/items/{id}/svg` | | `{id, svg}` (sanitised bytes) |
| `updateItem($id, $in)` | PATCH `/items/{id}` | `layer, name, description, rarity, price, max_mint, curve_bps, price_cap` | `{draft}` |
| `replaceSvg($id, $svg, $large)` | PUT `/items/{id}/svg` | `{svg, large?}` | `{report, draft}` |
| `deleteItem($id)` | DELETE `/items/{id}?confirm=1` | | `{draft}` |

`price` is whole ĐUST, integer 1 to 10,000,000 (Desiglicious' float `5.0` is accepted, `1.5` is 422). Errors: 401 bad token,
403 grant missing/expired/revoked/other wallet, 404 unknown item/layer (or item of another draft), 409 draft on chain.

## Exact usage

1. Web (this site) `.env`, next to the Solana FUB settings: `SOLANA_FUB_CLUSTER=devnet` and
   `FUB_TOOL_TOKEN=<random, >= 32 chars, different from SOLANA_FUB_OPERATOR_TOKEN>` (e.g. `openssl rand -hex 32`).
   Run `php artisan migrate` (creates `sol_fub_tool_grants`).
2. Desiglicious `.env`: `SOLANA_FUB_TOOL_URL=https://<SOLANA_FUB_HOST>/api/solfub-tools` and `SOLANA_FUB_TOOL_TOKEN` equal to this web host's `FUB_TOOL_TOKEN`. Preserve the existing Flow `FUB_TOOL_URL` and `FUB_TOOL_TOKEN`; the authenticated user's chain selects the endpoint.
3. The creator signs in at `https://<SOLANA_FUB_HOST>/fub/studio`, opens a sketch draft, clicks **Design assistant access**
   then **Allow access**, and copies the grant (or clicks **Open in Desiglicious**).
4. In Desiglicious (signed in with the same Solana wallet) they paste the draft id and grant; Desiglicious calls
   `GET /grant`, checks `address === user address` (exact) and `draftId`, and stores the grant with `expires`.
5. When it expires: **New grant** (refresh) in the studio, paste again. **Revoke** stops it at once.

Smoke test from a shell (devnet host):

```bash
TOOL=https://$SOLANA_FUB_HOST/api/solfub-tools
curl -sS -H "Authorization: Bearer $FUB_TOOL_TOKEN" -H "X-Fub-Grant: $GRANT" -H 'Accept: application/json' "$TOOL/grant"
curl -sS -H "Authorization: Bearer $FUB_TOOL_TOKEN" -H "X-Fub-Grant: $GRANT" -H 'Accept: application/json' "$TOOL/draft"
```

(Pass the grant via a variable, not typed into shared shell history or logs.)

## Browser handoff (studio)

`resources/views/solfub/partials/tool-grant.blade.php` is self-contained (its own Alpine component and fetch calls; no
change to the studio's JS). It is **not** included yet: the studio view belongs to the studio work. To enable it, add one
line inside the studio's Alpine scope where the open draft `d` is in scope:

```blade
@include('solfub.partials.tool-grant', ['draftExpr' => 'd && d.id', 'desigliciousUrl' => 'https://<desiglicious host>/<solana studio page>'])
```

- `desigliciousUrl` must be a plain `https://` URL without `?` or `#`; anything else is dropped and only Copy is offered.
- The grant is fetched with a same-origin POST (CSRF from `/csrf-token`, `referrerPolicy: no-referrer`), kept only in
  component memory and a read-only field until **Done**, never logged, never in a query string.
- **Open in Desiglicious** calls `window.open(url + '#fub_chain=solana&fub_draft=<id>&fub_grant=<grant>', '_blank',
  'noopener,noreferrer')`. A fragment is not sent to any server or in `Referer`. A receiving Desiglicious page should read
  `location.hash`, then immediately `history.replaceState(null, '', location.pathname + location.search)`, and post the
  values to its own `POST /conversations` (`draft_id`, `grant`). Desiglicious' current Solana studio page takes the two
  values pasted into its draft-id/grant fields; reading the fragment is the receiving side's change.

## Tests

```bash
vendor/bin/phpunit tests/Feature/SolFubToolTest.php
```

The test aliases `throttle` to Laravel's cache throttle so it runs without Redis (the app's `ThrottleRequestsPerRoute`
is Redis-backed).
