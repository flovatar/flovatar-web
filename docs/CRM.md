# Email CRM (admin panel)

Newsletter contacts, lists/segments and campaigns, sent through the [Resend](https://resend.com) API. Admin UI is a
Filament panel at `/admin`. Code: `app/Models/Crm`, `app/Services/Crm`, `app/Jobs/Crm`, `app/Filament`,
`config/crm.php`, `routes/crm.php`, tests `tests/Feature/Crm*Test.php`.

## Access

- `/admin` answers only to an **admin wallet session**: an account-proof login (Flow Wallet / Dapper) of an address in
  `STEALTH_ADMIN_ADDRESSES` (default `ADMIN_ADDRESSES`), via `App\Support\Stealth::adminWalletSession()`. Passkey
  sessions never count. Everyone else gets a plain 404 (no login page). Responses are `private, no-store` + noindex.
- Log in on the site with the admin wallet, then open `/admin`. On the headless site the Worker already proxies
  `/admin`, `/livewire*` (non-GET) and `/js|css/filament` to the origin; other unmirrored assets fall back to the origin.
- Connecting a wallet (FCL) alone does NOT create the server session: that is the free signature login
  (`window.walletLogin`). The account menu therefore has an **Admin panel** entry (`<li data-admin-entry>` +
  `/fx/a.js`, `resources/js/standalone/admin-entry.js`): click → if `/login/nonce` reports a session of the connected
  address → `/admin`; otherwise the intent is kept in sessionStorage, the signature login runs (account-proof or signed
  message, Flow Wallet / Dapper) and the reload after it opens `/admin`. The entry and its script are rendered only for
  requests that may see stealth features (`Stealth::adminEntry()`: valid `fl_s` cookie or an admin wallet session,
  CRM enabled) — anonymous/static pages are byte-identical, no admin address is ever sent to the browser, and a page
  with the entry is `private, no-store`.
- `CRM_ENABLED=false` (default) hides the panel, stops the scheduler tick and keeps the newsletter form on Sender.

## Data

| Table | What |
|---|---|
| `crm_contacts` | email (unique, lowercase), names, `status` subscribed / pending / unsubscribed / bounced / complained, `source`, `consent_at`, unsubscribe token, confirm token, last event |
| `crm_tags`, `crm_contact_tag` | labels (e.g. the imported groups) |
| `crm_lists`, `crm_contact_list` | static lists (members) and segments (`filters`: tags any/none, sources, created after) |
| `crm_campaigns` | subject, preheader, from/reply-to, HTML, text, audience, status draft / scheduled / sending / paused / sent / cancelled, schedule, pacing, breaker |
| `crm_sends` | one row per campaign × contact (dedupe), Resend email id, status + delivered/bounced/complained/opened/clicked times |
| `crm_events` | webhook events (deduped by `svix-id`), unsubscribes, confirmations |

Only `subscribed` contacts are ever mailed. Suppressions are sticky: imports and the form never resubscribe an
unsubscribed/bounced/complained address; only the person's own double opt-in confirmation can (never after a bounce or
complaint).

## Sending

- `php artisan crm:tick` runs every minute from the scheduler (when `CRM_ENABLED`): starts due scheduled campaigns,
  runs the safety breaker, and claims at most one batch per pacing interval per sending campaign:
  batch = min(100, rate/60), interval = batch × 3600 / rate s (default `CRM_RATE_PER_HOUR=600` → 10 emails/minute,
  6,000 contacts in ~10 h).
- `SendCampaignBatch` (queue `CRM_QUEUE`, default `default`) posts to `POST /emails/batch` with
  `Idempotency-Key: crm-c{campaign}-{batch}` (same key on every retry → never sent twice). 429/5xx/timeouts: released
  with `Retry-After` or 30 s … 15 min backoff (10 tries, then the campaign pauses and the rows go back to pending).
  Other API errors fail the batch and pause the campaign with the reason. Batches stuck in `queued` > 30 min are
  re-dispatched with the same key. All state is in the database (deploys / worker restarts are safe).
- Each email: personalised placeholders, hidden preheader (unless already in the HTML), `List-Unsubscribe:
  <https://…/api/crm/unsubscribe/{token}?c={id}>` + `List-Unsubscribe-Post: List-Unsubscribe=One-Click` (RFC 8058),
  a visible unsubscribe footer when the HTML has no `{{unsubscribe_link}}`, tags `crm_campaign`, `crm_send`,
  `crm_site` (other environments sharing the Resend account are ignored by the webhook).
- Placeholders: `{{unsubscribe_link}}` (Sender.net compatible), `{{unsubscribe_url}}`, `{{first_name}}`,
  `{{last_name}}`, `{{name}}`, `{{email}}`, with fallbacks `{{first_name|friend}}`. Unknown placeholders and unfinished
  `[[…]]` markers block scheduling/sending.
- Safety breaker (per campaign, on by default): after `CRM_BREAKER_MIN_SENDS` (100) accepted emails, pause when
  bounces > `CRM_BREAKER_BOUNCE_RATE` (0.04) or complaints > `CRM_BREAKER_COMPLAINT_RATE` (0.001). Checked every tick
  and on every bounce/complaint webhook. Resume can switch it off for that campaign.
- Test send: any address, `[TEST]` subject, sample names, inert unsubscribe link, nothing recorded.

## Public endpoints (`/api/crm/*`, api group: no session/CSRF, never edge-cached)

| | |
|---|---|
| `GET /api/crm/unsubscribe/{token}` | confirm page (link scanners never unsubscribe) |
| `POST /api/crm/unsubscribe/{token}` | unsubscribe; also the RFC 8058 one-click target. Idempotent |
| `GET/POST /api/crm/confirm/{token}` | double opt-in page / confirm |
| `POST /api/crm/webhooks/resend` | Resend events, svix signature (`RESEND_WEBHOOK_SECRET`, 5-min tolerance), 1200/min |

Webhook events: `delivered`, `delivery_delayed`, `bounced` (Permanent → contact bounced; Transient → delay only),
`complained` (contact complained), `suppressed` (contact bounced), `failed`, `opened`, `clicked`. Send status only moves
up (sent < delivered < failed < bounced = suppressed < complained). A bounce/complaint of a non-campaign email
(e.g. a confirmation) still suppresses a known contact.

## Newsletter form

`POST /subscribe` with `CRM_NEWSLETTER=crm` (default when `CRM_ENABLED`): pending contact + confirmation email (at most
one per address per `CRM_CONFIRM_RESEND_MINUTES`); the confirmation makes it subscribed with `consent_at`.
`CRM_NEWSLETTER=sender` keeps the legacy Sender.net job.

## Commands

- `crm:import-contacts [path|-] [--source=sender-2021] [--dry-run]`: Sender.net CSV export (Email, Groups, Email
  status, Created, First name, Last name). active → subscribed (consent = Created), unsubscribed / bounced /
  spam_reported → unsubscribed / bounced / complained, anything else → pending; groups → tags. Reads STDIN, prints
  counts only (never an address, also not on errors). Idempotent.
- `crm:import-campaign [path|-] [--update]`: JSON `{name, subject, html, preheader?, text?, from_name?,
  from_address?, reply_to?, list?}` → DRAFT campaign (or update an unsent one with the same name).
- `crm:tick`: see Sending.

## Environment

| Key | Default | |
|---|---|---|
| `CRM_ENABLED` | false | panel, tick, CRM newsletter |
| `RESEND_API_KEY` | Resend SMTP password when `MAIL_HOST=smtp.resend.com` | a sending-only key is enough |
| `RESEND_WEBHOOK_SECRET` | – | `whsec_…` from the Resend webhook; without it every webhook is refused |
| `CRM_FROM_ADDRESS` / `CRM_FROM_NAME` / `CRM_REPLY_TO` | `MAIL_FROM_*` | from must be on a domain verified in Resend |
| `CRM_PUBLIC_URL` | `HEADLESS_FRONTEND_URL` / `APP_URL` | base of unsubscribe/confirm links |
| `CRM_RATE_PER_HOUR` | 600 | default pacing |
| `CRM_QUEUE` | default | queue of the batch jobs |
| `CRM_BREAKER_MIN_SENDS` / `_BOUNCE_RATE` / `_COMPLAINT_RATE` | 100 / 0.04 / 0.001 | |
| `CRM_NEWSLETTER` | crm if enabled, else sender | |
| `CRM_UNSUBSCRIBE_MAILTO` | – | optional mailto in List-Unsubscribe |

## Deploy notes

- `composer install` runs `filament:assets` (post-autoload-dump) → `public/js|css|fonts/filament` (gitignored). The
  headless asset sync skips them (`headless.asset_exclude`), and static builds strip/reject Livewire assets.
- Migration `2026_11_29_300001_create_crm_tables` is additive.
- The scheduler must run (`schedule:run` every minute) and a queue worker must serve `CRM_QUEUE`.
