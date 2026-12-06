<?php

namespace App\Services\SolFub;

use App\Models\SolFubDraft;
use App\Models\SolFubDraftItem;

/**
 * The operator draft document (docs/SOLANA-FUB.md §Operator): everything the operator CLI writes to the FUB program,
 * in chain units, with the EXACT off-chain JSON texts whose sha256 the manifest signs (item meta, layer names, FUB
 * description). resources/js/solfub/plan.mjs consumes it; the creator's page re-checks the same hashes before signing.
 */
class OperatorDoc
{
    public const JSON = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

    public static function json(array $v): string
    {
        return (string) json_encode($v, self::JSON);
    }

    public static function infoJson(SolFubDraft $d): string
    {
        return self::json(['v' => 1, 'description' => (string) $d->description]);
    }

    public static function namesJson(SolFubDraft $d): string
    {
        return self::json(['v' => 1, 'layers' => $d->layers()->get()->map(fn ($l) => ['key' => $l->key, 'name' => $l->name])->values()->all()]);
    }

    public static function metaJson(SolFubDraftItem $it): string
    {
        return self::json(['v' => 1, 'name' => $it->name, 'description' => (string) $it->description, 'rarity' => $it->rarity]);
    }

    public static function metaHash(SolFubDraftItem $it): string
    {
        return hash('sha256', self::metaJson($it));
    }

    /** whole ĐUST -> base units (string, u64) */
    public static function units(int $dust): string
    {
        return bcmul((string) $dust, bcpow('10', (string) (int) config('solfub.dust_decimals', 8)));
    }

    /** @return array<string, mixed> */
    public static function build(SolFubDraft $d): array
    {
        $s = $d->settings ?? [];
        $names = self::namesJson($d);
        $info = self::infoJson($d);

        return [
            'v' => 1, 'draftId' => $d->id, 'revision' => $d->revision, 'programId' => (string) config('solfub.program_id'),
            'cluster' => (string) config('solfub.cluster'), 'decimals' => (int) config('solfub.dust_decimals', 8),
            'fub' => $d->fub_address, 'creator' => $d->owner, 'status' => $d->status,
            'info' => ['name' => $d->name, 'json' => $info, 'hash' => hash('sha256', $info)],
            'layers' => $d->layers()->get()->map(fn ($l) => ['key' => $l->key, 'required' => (bool) $l->required])->values()->all(),
            'namesJson' => $names, 'namesHash' => hash('sha256', $names),
            'options' => ['royaltyBps' => (int) ($s['royalty_bps'] ?? 0), 'unique' => (bool) ($s['unique'] ?? true), 'maxSupply' => (int) ($s['max_supply'] ?? 0),
                'license' => (string) ($s['license'] ?? 'holder-commercial')],
            'items' => $d->items()->get()->map(fn (SolFubDraftItem $it) => [
                'draftId' => $it->id, 'layer' => $it->layer_key, 'name' => $it->name, 'size' => (int) $it->size, 'sha256' => $it->sha256,
                'price' => self::units((int) $it->price), 'ceiling' => self::units($it->curve_bps > 0 ? (int) $it->price_cap : (int) $it->price),
                'curveBps' => (int) $it->curve_bps, 'cap' => (int) $it->max_mint, 'large' => (bool) $it->large, 'aiAssisted' => (bool) $it->ai_assisted,
                'metaJson' => self::metaJson($it), 'metaHash' => self::metaHash($it), 'chainItemId' => $it->chain_item_id, 'syncedMetaHash' => $it->synced_meta_hash,
                'live' => (bool) $it->live, 'svgUrl' => '/fub-content/sol/item/'.$it->sha256.'.svg',
            ])->values()->all(),
            'synced' => ['namesHash' => $d->synced_names_hash],
        ];
    }
}
