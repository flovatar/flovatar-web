<?php

/*
 * flovatar.com/portal on the Flow host (App\Support\PortalPage, App\Http\Controllers\PortalPageController,
 * docs/PORTAL-PAGE.md). The page wraps the Portal (the crossing UI on the Solana site) in the site's style.
 *
 *   PORTAL_PAGE_MODE           off (default) | tease | announced | live | paused
 *                              off     /portal and /portal/notify answer 404, no nav item: every page renders as before
 *                              tease   story + "Get notified" form + "Try the test run" + FAQ + scam box
 *                              announced  the Portal is announced (S11, 16 Dec 2026): crossing opens with the Solana
 *                                      mainnet launch (PORTAL_PAGE_OPENS), notify form + "Explore the test run" + FAQ
 *                              live    story + "Start crossing" (link to the Portal) + steps + FAQ + scam box
 *                              paused  live layout + "closed for a moment" banner, start disabled, notify form shown
 *   PORTAL_PAGE_STEALTH_MODE   optional: the mode stealth-unlocked requests (fl_s cookie / admin wallet) see instead,
 *                              e.g. `live` while the public sees `tease`. Empty = same as PORTAL_PAGE_MODE.
 *   PORTAL_PAGE_TEST_RUN_URL   "Try the test run" (default https://solana.flovatar.com).
 *   PORTAL_PAGE_CROSSING_URL   "Start crossing". Empty = the Portal URL of config/solana_pointers.php
 *                              (SOLANA_PORTAL_URL / App\Support\Chain::portalUrl()).
 *   PORTAL_PAGE_CARD_FUNDING   true = step 2 says "Add SOL with card or Apple Pay" (only once Privy funding is on mainnet).
 *   PORTAL_PAGE_OPENS          target window of the crossing in tease/announced copy, read as "targeted for <words>"
 *                              (default "January–February 2027"). Never a countdown.
 *   PORTAL_PAGE_REVEAL_FUB_AT / PORTAL_PAGE_REVEAL_DESIGLICIOUS_AT
 *                              ISO times (campaign beats S12 / S13): before them the tease/announced copy names neither
 *                              (only the Portal, the other side, the Islands/TerraKits). Unset (default) = not named.
 *                              Stealth testers preview another moment with /portal?pp_at=<ISO time>.
 *   PORTAL_PAGE_OG_TEASE / PORTAL_PAGE_OG_ANNOUNCED (empty = the tease still) / PORTAL_PAGE_OG_LIVE
 *                              absolute og:image URLs (1600x900 campaign stills, hosted outside this public repo).
 *                              Empty = the site's share.png.
 *   PORTAL_PAGE_REDIRECT       absolute URL: while the mode is `off`, GET /portal answers 302 there instead of 404 (Flow
 *                              staging host during the devnet rehearsal: testnet.flovatar.com/portal ->
 *                              https://solana.flovatar.com/portal, plan D-R11). Empty (default) = 404 as before.
 *
 * The flip is env + `php artisan config:cache` (routes are always registered; no deploy, no route cache change).
 */

return [
    'mode' => strtolower(trim((string) env('PORTAL_PAGE_MODE', 'off'))),
    'redirect' => trim((string) env('PORTAL_PAGE_REDIRECT', '')),
    'stealth_mode' => strtolower(trim((string) env('PORTAL_PAGE_STEALTH_MODE', ''))),
    'test_run_url' => trim((string) (env('PORTAL_PAGE_TEST_RUN_URL') ?: 'https://solana.flovatar.com')),
    'crossing_url' => trim((string) env('PORTAL_PAGE_CROSSING_URL', '')),
    'card_funding' => (bool) env('PORTAL_PAGE_CARD_FUNDING', false),
    'og_tease' => trim((string) env('PORTAL_PAGE_OG_TEASE', '')),
    'og_announced' => trim((string) env('PORTAL_PAGE_OG_ANNOUNCED', '')),
    'og_live' => trim((string) env('PORTAL_PAGE_OG_LIVE', '')),
    'opens_when' => trim((string) env('PORTAL_PAGE_OPENS', 'January–February 2027')),

    // Campaign reveals for the not-yet-open modes (tease, announced): from this ISO time on (e.g. 2026-12-18T17:00:00Z)
    // the page names the product; unset/unreadable = never named. live/paused always name everything.
    'reveals' => [
        'fub' => trim((string) env('PORTAL_PAGE_REVEAL_FUB_AT', '')),
        'desiglicious' => trim((string) env('PORTAL_PAGE_REVEAL_DESIGLICIOUS_AT', '')),
    ],

    // Notify-me form → CRM (App\Services\Crm\NewsletterSignup double opt-in): contacts join this static list and get
    // this tag; new contacts get the source "portal-<mode>".
    'crm_list' => 'portal-notify',
    'crm_tag' => 'portal',

    // per-IP limits of POST /portal/notify (+ one real attempt per address per hour, answered like a success)
    'limits' => [
        'per_minute' => 5,
        'per_hour' => 30,
        'per_email_hour' => 1,
    ],
];
