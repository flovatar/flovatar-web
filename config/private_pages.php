<?php

/*
 * Private pages (App\Support\PrivatePages, docs/PRIVATE-PAGES.md): pre-built static folders kept OUTSIDE public/ and
 * served only to stealth requests (the same gate as the stealth features: signed fl_s cookie or an admin wallet
 * session). Mode = PRIVATE_PAGES_MODE in config/stealth.php ('pages'); unset/off = no route at all.
 *
 *   GET /{path}/{slug}/{file?}  →  {root}/{slug}/{file}   (directories serve index.html)
 */
return [
    // URL prefix (one path segment, [a-z0-9-]).
    'path' => env('PRIVATE_PAGES_PATH', 'hq'),

    // Server directory holding one sub-directory per page set (never inside public/, never mirrored to R2).
    'root' => env('PRIVATE_PAGES_ROOT', storage_path('app/private-pages')),

    // Largest slice returned for an open-ended media Range request ("bytes=N-"): the player asks for the next slice
    // itself, so one PHP worker is never tied up streaming a whole video to a slow client.
    'range_chunk_bytes' => (int) env('PRIVATE_PAGES_RANGE_CHUNK', 4 * 1024 * 1024),

    // Append-only JSON lines written by POST /{path}/answers (App\Http\Controllers\PrivatePageAnswerController).
    'answers_file' => env('PRIVATE_PAGES_ANSWERS_FILE', storage_path('app/hq/answers.jsonl')),

    'legacy_enabled' => false, // never set: PRIVATE_PAGES_MODE only
];
