<?php

/*
 * Packs on the Solana site (W1 slice 5, docs/SOLANA-SITE.md §Packs). Only on the Solana host with W2's data pages on
 * (SOLANA_SITE_DATA); `/pack` there replaces the Flow pack pages' "lives on Flow" note.
 *
 *   SOLANA_SITE_PACKS          false = keep the Flow-only note on /pack even with the data pages on (default true).
 *   SOLANA_PACKS_PORTAL_API    the Portal service API that holds the salt + contents of every sealed pack that crossed
 *                              (GET <api>/pack/{id}; served only once the pack asset exists). Default: the devnet Portal.
 *   SOLANA_PACK_SALES          sale ids of the builders program shown under "Buy packs" (comma list, default "1"); only
 *                              with SOLANA_BUILDERS=true (buy_pack, P1 spec v1; SOLANA_BUILDERS_PROGRAM).
 *   SOLANA_PACK_RESERVATION_KEY_FILE  Solana keypair JSON (mode 0600, outside the repo) = the `signer` of the reserved
 *                              sales; with it, POST /sol/api/pack-reserve signs reservations (App\Support\PackReservation)
 *                              and the reserved sales' Buy button turns on. Empty = reserved sales stay off.
 *   SOLANA_PACK_RESERVATION_TTL  seconds a reservation stays valid (default 300; max 2 days − 60 s).
 *
 * Opening = `open_pack(pack_id, items, salt)` of the flovatar program (SOLANA_CHAIN_FLOVATAR_PROGRAM): the owner signs,
 * the pack is burned, its Flobits are minted to the owner. Contents commitment = sha256(salt · n · (flow_id, template)×n).
 */

$sales = array_values(array_filter(array_map('intval', explode(',', (string) env('SOLANA_PACK_SALES', '1'))), fn ($s) => $s > 0 && $s < 4294967296));

return [
    'enabled' => (bool) env('SOLANA_SITE_PACKS', true),
    'portal_api' => rtrim((string) env('SOLANA_PACKS_PORTAL_API', 'https://solana.flovatar.com/portal-api'), '/'),

    'buy' => (bool) env('SOLANA_BUILDERS', false),
    'builders_program' => trim((string) env('SOLANA_BUILDERS_PROGRAM', 'BuwUzZezhJSsbQaB1vvcCQiy5GBKW7To7SAnUae1SZkS')),
    'sales' => array_slice($sales, 0, 10),
    'reservation_key_file' => trim((string) env('SOLANA_PACK_RESERVATION_KEY_FILE', '')),
    'reservation_ttl' => (int) env('SOLANA_PACK_RESERVATION_TTL', 300),

    // pack art of the site per pack type (sealed packs have no per-pack image)
    'images' => [
        'deluxe' => '/images/pack-deluxe.png',
        'standard' => '/images/pack-standard.png',
        'terrakit' => '/images/pack-terrakit.svg',
        'dust' => '/images/pack-dust.svg',
        'flobit' => '/images/pack_flobits_loop_square.svg',
    ],
];
