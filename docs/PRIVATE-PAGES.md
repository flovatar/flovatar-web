# Private pages

Pre-built static folders served from the server's storage to stealth requests only (the gate in `docs/STEALTH.md`:
signed `fl_s` cookie from `/__stealth/<secret>`, or an account-proof wallet session of `STEALTH_ADMIN_ADDRESSES`).
Use it for internal reference pages (docs, previews, review videos) that must never be public, cached or indexed.

## Config (`.env`)

| Variable | Default | Meaning |
|---|---|---|
| `PRIVATE_PAGES_MODE` | unset = `off` | `off` (no route) / `stealth` (gate only) / `on` (anyone; rarely wanted) |
| `PRIVATE_PAGES_PATH` | `hq` | URL prefix (one segment) |
| `PRIVATE_PAGES_ROOT` | `storage/app/private-pages` | directory with one sub-directory per page set |
| `PRIVATE_PAGES_RANGE_CHUNK` | 4 MiB | largest slice for an open-ended media `Range` request |

After changing the mode run `php artisan config:cache && php artisan route:cache` (the route is registered from config).

## Serving

- `GET /<path>/<slug>/` → `<root>/<slug>/index.html`; `GET /<path>/<slug>/<file>` → that file; a directory without the
  trailing slash redirects (relative `Location`) to the slash form; `GET /<path>` lists the page sets.
- Allowed extensions only (`App\Support\PrivatePages::TYPES`: html, css, js, json, txt, srt/vtt, png, jpg, gif, webp,
  svg, pdf, mp4/webm/mov, mp3/m4a/wav, fonts, zip); everything else is a 404. No dot segments, hidden files,
  backslashes, control bytes or symlinks out of the slug directory.
- Video/audio support HTTP `Range` (seeking); open-ended ranges (`bytes=N-`) are answered in slices.
- Every answer: `Cache-Control: private, no-store`, `X-Robots-Tag: noindex, nofollow, noarchive`, `nosniff`.
- Anonymous requests (no `fl_s`, no session) get the plain 404 from `StealthRoutes` before any session starts (no
  `Set-Cookie`). Nothing is under `public/`, in the static (R2) build or in the sitemap.
- Headless Worker: `fl_s` requests for paths without a file extension go to the origin; paths with an extension miss
  R2 and fall back to the origin. Without the cookie the Worker answers its own 404.

## Publishing

Upload the folder to `<root>/<slug>/` (rsync). No deploy needed.

## Checks

`php artisan test --filter=PrivatePagesTest`; `bin/stealth-parity.py check <base>` probes the default path anonymously.
