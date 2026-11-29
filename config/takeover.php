<?php

/*
 * Site takeover layer + avatar overlay tool + hidden code page (App\Support\Takeover, docs/TAKEOVER.md).
 *
 * Modes live in config/stealth.php (TAKEOVER_MODE, PFP_TOOL_MODE, PUZZLE_MODE = off | stealth | on). Everything that is
 * content (texts, phases, countdown targets, images) is NOT in this repository: it is read at runtime from a JSON file
 * and an asset folder on the server (outside public/), so it can change without a deploy and never ships while a mode
 * is off.
 */
return [
    // JSON runtime config (phases, texts, countdown targets). Missing/invalid file = layer inactive.
    'config_path' => env('TAKEOVER_CONFIG_PATH', storage_path('app/takeover/config.json')),

    // Images referenced by the JSON (glyph, overlay). Served by /api/v2/takeover/asset/{file} only while a mode is visible.
    'assets_dir' => env('TAKEOVER_ASSETS_DIR', storage_path('app/takeover/assets')),

    // URL the overlay script reads its runtime config from (same origin by default; edge-cacheable).
    'config_url' => env('TAKEOVER_CONFIG_URL', '/api/v2/takeover'),

    // Public path of the avatar overlay tool page (single segment).
    'tool_path' => trim((string) env('PFP_TOOL_PATH', 'pfp'), '/') ?: 'pfp',

    // Hidden code page: {tool_path}/{code}. The code lives only in the server .env (never in the repo or in any bundle);
    // the page exists only while PUZZLE_MODE is visible and the code is set (>= 8 chars, [A-Za-z0-9-]).
    'puzzle_code' => env('PUZZLE_CODE'),

    // Quest (ĐUST Quests, verify type "code") the hidden page offers. Created in /quests/admin with the same code.
    'puzzle_quest' => env('PUZZLE_QUEST_KEY', 'code_reward'),

    // Edge cache of the public runtime config (seconds).
    'config_ttl' => (int) env('TAKEOVER_CONFIG_TTL', 60),
];
