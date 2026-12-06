<?php

namespace App\Services\SolFub;

use App\Models\SolFubDraft;
use App\Models\SolFubDraftItem;
use App\Models\SolFubDraftLayer;
use App\Services\Fub\SvgSanitizer;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * FUB on Solana: the one domain layer for drafts (docs/SOLANA-FUB.md). Every write is authorised against the draft
 * owner (exact base58 wallet), validated with the FUB program's own rules (programs/fub state.rs), SVG goes through
 * the shared SvgSanitizer and its sha256 + size are what the operator later writes on chain.
 *
 * Nothing here signs, commits, publishes or spends: those are wallet signatures in the browser.
 */
class SolDraftEditor
{
    public const RARITIES = ['common', 'rare', 'epic', 'legendary'];

    public const LICENSES = ['holder-commercial', 'personal', 'cc0'];

    /** program constants (state.rs) */
    public const SLOTS_PER_VOUCHER = [25, 125, 625];

    public const MAX_LAYERS = [8, 12, 16];

    public const LARGE_ITEMS = [3, 10, 30];

    public const COMPOSED_CAP = [120000, 200000, 300000];

    public const WRAPPER_BASE = 97;

    public const WRAPPER_PER_LAYER = 48;

    public const TIERS = ['common', 'epic', 'legendary'];

    public function __construct(protected SvgSanitizer $sanitizer) {}

    // ------------------------------------------------------------------------------------------------- guards

    public function authorize(?string $wallet, SolFubDraft $d): void
    {
        if (! $d->isOwnedBy($wallet)) {
            throw new AuthorizationException('This draft belongs to another wallet');
        }
    }

    private function editable(SolFubDraft $d, bool $structure = true): void
    {
        if ($d->status === 'abandoned') {
            throw ValidationException::withMessages(['draft' => 'This draft was deleted']);
        }
        if ($structure && $d->status === 'published') {
            throw ValidationException::withMessages(['draft' => 'Published FUBs are frozen: you can only add new items to free slots in existing layers']);
        }
    }

    private function notLive(SolFubDraftItem $it): void
    {
        if ($it->live) {
            throw ValidationException::withMessages(['item' => 'Published items can never change']);
        }
    }

    private function touch(SolFubDraft $d): void
    {
        $d->revision++;
        if ($d->committed() && $d->status !== 'abandoned') {
            $d->sync_state = 'pending';
        }
        $d->save();
    }

    /**
     * Program text rule (check_text): UTF-8 byte length <= $max, no < > & or control characters.
     *
     * @return list<mixed>
     */
    public static function textRule(int $max, bool $required = true): array
    {
        return [$required ? 'required' : 'nullable', 'string', 'not_regex:/[<>&\x00-\x1F\x7F]/u',
            function (string $attr, mixed $value, \Closure $fail) use ($max) {
                if (is_string($value) && strlen($value) > $max) {
                    $fail('Up to '.$max.' bytes.');
                }
            }];
    }

    // ------------------------------------------------------------------------------------------------- drafts

    /** @param array<string, mixed> $in */
    public function createDraft(string $wallet, array $in): SolFubDraft
    {
        $v = Validator::make($in, ['name' => self::textRule(40), 'description' => self::textRule(500, false)])->validate();
        if (SolFubDraft::where('owner', $wallet)->whereIn('status', ['sketch', 'committed'])->count() >= (int) config('solfub.max_open_drafts', 20)) {
            throw ValidationException::withMessages(['draft' => 'Too many open drafts']);
        }

        return SolFubDraft::create(['owner' => $wallet, 'name' => $v['name'], 'description' => (string) ($v['description'] ?? ''),
            'settings' => ['royalty_bps' => 0, 'unique' => true, 'max_supply' => 0, 'license' => 'holder-commercial']]);
    }

    /** @param array<string, mixed> $in */
    public function updateDraft(string $wallet, SolFubDraft $d, array $in): SolFubDraft
    {
        $this->authorize($wallet, $d);
        $this->editable($d);
        $v = Validator::make($in, [
            'name' => self::textRule(40, false), 'description' => self::textRule(500, false),
            'royalty_bps' => ['nullable', 'integer', 'min:0', 'max:1000'], 'unique' => ['nullable', 'boolean'],
            'max_supply' => ['nullable', 'integer', 'min:0', 'max:4294967295'], 'license' => ['nullable', 'in:'.implode(',', self::LICENSES)],
        ])->validate();
        foreach (['name', 'description'] as $k) {
            if (array_key_exists($k, $v) && $v[$k] !== null) {
                $d->$k = $v[$k];
            }
        }
        $s = $d->settings ?? [];
        foreach (['royalty_bps', 'unique', 'max_supply', 'license'] as $k) {
            if (array_key_exists($k, $v) && $v[$k] !== null) {
                $s[$k] = $k === 'unique' ? (bool) $v[$k] : ($k === 'license' ? $v[$k] : (int) $v[$k]);
            }
        }
        if (isset($s['max_supply'], $s['mint_cap']) && $s['max_supply'] > $s['mint_cap']) {
            throw ValidationException::withMessages(['max_supply' => 'Up to your mint cap ('.$s['mint_cap'].')']);
        }
        $d->settings = $s;
        $this->touch($d);

        return $d;
    }

    public function abandon(string $wallet, SolFubDraft $d, bool $confirmed): void
    {
        $this->authorize($wallet, $d);
        if ($d->committed()) {
            throw ValidationException::withMessages(['draft' => 'A committed FUB lives on chain; its draft can not be deleted']);
        }
        if (! $confirmed) {
            throw ValidationException::withMessages(['confirm' => 'Deleting a draft needs confirmation']);
        }
        $d->items()->delete();
        $d->layers()->delete();
        $d->update(['status' => 'abandoned']);
    }

    // ------------------------------------------------------------------------------------------------- layers

    /** @param array<string, mixed> $in */
    public function addLayer(string $wallet, SolFubDraft $d, array $in): SolFubDraftLayer
    {
        $this->authorize($wallet, $d);
        $this->editable($d);
        $v = Validator::make($in, ['name' => self::textRule(32), 'required' => ['nullable', 'boolean'], 'key' => ['nullable', 'regex:/^[a-z0-9_-]{1,16}$/']])->validate();
        if ($d->layers()->count() >= self::MAX_LAYERS[2]) {
            throw ValidationException::withMessages(['layers' => 'Up to 16 layers']);
        }
        $key = $v['key'] ?? self::keyFrom($v['name']);
        $base = $key;
        for ($n = 2; $d->layers()->where('key', $key)->exists(); $n++) {
            $key = substr($base, 0, 16 - strlen((string) $n) - 1).'-'.$n;
        }
        $l = $d->layers()->create(['key' => $key, 'name' => $v['name'], 'required' => (bool) ($v['required'] ?? true), 'position' => $d->layers()->count()]);
        $this->touch($d);

        return $l;
    }

    public static function keyFrom(string $name): string
    {
        $k = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($name)), '-');

        return substr($k !== '' ? $k : 'layer', 0, 16);
    }

    /** @param array<string, mixed> $in */
    public function updateLayer(string $wallet, SolFubDraft $d, string $key, array $in): SolFubDraftLayer
    {
        $this->authorize($wallet, $d);
        $this->editable($d);
        $l = $d->layers()->where('key', $key)->firstOrFail();
        $v = Validator::make($in, ['name' => self::textRule(32, false), 'required' => ['nullable', 'boolean']])->validate();
        if (($v['name'] ?? null) !== null) {
            $l->name = $v['name'];
        }
        if (($v['required'] ?? null) !== null) {
            $l->required = (bool) $v['required'];
        }
        $l->save();
        $this->touch($d);

        return $l;
    }

    /** @param list<string> $keys z order, first = back */
    public function reorderLayers(string $wallet, SolFubDraft $d, array $keys): void
    {
        $this->authorize($wallet, $d);
        $this->editable($d);
        $have = $d->layers()->pluck('key')->all();
        if (count($keys) !== count($have) || array_diff($have, $keys) !== [] || count(array_unique($keys)) !== count($keys)) {
            throw ValidationException::withMessages(['keys' => 'Send every layer key exactly once']);
        }
        DB::transaction(function () use ($d, $keys) {
            foreach (array_values($keys) as $i => $k) {
                $d->layers()->where('key', $k)->update(['position' => $i]);
            }
        });
        $this->touch($d);
    }

    public function deleteLayer(string $wallet, SolFubDraft $d, string $key, bool $confirmed): void
    {
        $this->authorize($wallet, $d);
        $this->editable($d);
        $l = $d->layers()->where('key', $key)->firstOrFail();
        $n = $d->items()->where('layer_key', $key)->count();
        if ($n > 0 && ! $confirmed) {
            throw ValidationException::withMessages(['confirm' => 'This layer has '.$n.' item(s): deleting it deletes them too']);
        }
        DB::transaction(function () use ($d, $l, $key) {
            $d->items()->where('layer_key', $key)->delete();
            $l->delete();
            foreach ($d->layers()->get()->values() as $i => $x) {
                $x->update(['position' => $i]);
            }
        });
        $this->touch($d);
    }

    // ------------------------------------------------------------------------------------------------- items

    /** @return array<string, list<mixed>> */
    private function itemRules(bool $partial): array
    {
        $req = $partial ? 'sometimes' : 'required';

        return [
            'layer' => [$req, 'string', 'max:16'], 'name' => $partial ? self::textRule(40, false) : self::textRule(40),
            'description' => self::textRule(200, false), 'rarity' => ['nullable', 'in:'.implode(',', self::RARITIES)],
            'price' => [$req, 'integer', 'min:1', 'max:10000000'], 'max_mint' => ['nullable', 'integer', 'min:0', 'max:4294967295'],
            'curve_bps' => ['nullable', 'integer', 'min:0', 'max:1000'], 'price_cap' => ['nullable', 'integer', 'min:0', 'max:100000000'],
            'large' => ['nullable', 'boolean'],
        ];
    }

    /** @param array<string, mixed> $v */
    private function checkCurve(array $v, ?SolFubDraftItem $it = null): void
    {
        $curve = (int) ($v['curve_bps'] ?? $it?->curve_bps ?? 0);
        $price = (int) ($v['price'] ?? $it?->price ?? 1);
        $cap = (int) ($v['price_cap'] ?? $it?->price_cap ?? 0);
        if ($curve > 0 && ($cap < $price || $cap > 100000000)) {
            throw ValidationException::withMessages(['price_cap' => 'A price curve needs a ceiling between the price and Đ100,000,000']);
        }
    }

    private function checkLarge(SolFubDraft $d, bool $large, ?SolFubDraftItem $except): void
    {
        if (! $large) {
            return;
        }
        $n = $d->items()->where('large', true)->when($except, fn ($q) => $q->where('id', '!=', $except->id))->count();
        if ($n >= self::LARGE_ITEMS[$this->tierIndex($d)]) {
            throw ValidationException::withMessages(['svg' => 'No large-item allowance left for this FUB tier']);
        }
    }

    private function checkLayer(SolFubDraft $d, string $key): void
    {
        if (! $d->layers()->where('key', $key)->exists()) {
            throw ValidationException::withMessages(['layer' => 'Unknown layer']);
        }
    }

    /**
     * @param  array<string, mixed>  $in
     * @return array{item: SolFubDraftItem, report: array<string, mixed>}
     */
    public function createItem(string $wallet, SolFubDraft $d, array $in): array
    {
        $this->authorize($wallet, $d);
        $this->editable($d, false);
        $v = Validator::make($in, $this->itemRules(false) + ['svg' => ['required', 'string', 'max:'.SvgSanitizer::MAX_INPUT]])->validate();
        $this->checkCurve($v);
        $this->checkLayer($d, $v['layer']);
        $count = $d->items()->count();
        if ($count >= $this->slots($d)) {
            throw ValidationException::withMessages(['items' => 'No free item slots left in this FUB']);
        }

        return DB::transaction(function () use ($d, $v, $count) {
            $it = $d->items()->create([
                'layer_key' => $v['layer'], 'name' => $v['name'], 'description' => (string) ($v['description'] ?? ''), 'rarity' => $v['rarity'] ?? 'common',
                'price' => (int) $v['price'], 'max_mint' => (int) ($v['max_mint'] ?? 0), 'curve_bps' => (int) ($v['curve_bps'] ?? 0),
                'price_cap' => (int) ($v['price_cap'] ?? 0), 'large' => (bool) ($v['large'] ?? false), 'svg' => '', 'sha256' => '', 'size' => 0, 'position' => $count,
            ]);
            $r = $this->sanitize($v['svg'], $it, (bool) ($v['large'] ?? false));
            $this->checkLarge($d, $it->large, $it);
            $it->update(['svg_original' => $v['svg']]);
            $this->touch($d);

            return ['item' => $it->fresh(), 'report' => $r];
        });
    }

    /** @return array<string, mixed> */
    private function sanitize(string $svg, SolFubDraftItem $it, bool $large): array
    {
        $r = $this->sanitizer->sanitize($svg, $it->ns(), $large);
        if (! $r['ok']) {
            throw ValidationException::withMessages(['svg' => $r['errors']]);
        }
        $it->fill(['svg' => $r['svg'], 'sha256' => hash('sha256', $r['svg']), 'size' => strlen($r['svg']), 'large' => $r['large'] || $large,
            'report' => self::report($r)]);
        $it->save();

        return self::report($r);
    }

    /** @param array<string, mixed> $in */
    public function updateItem(string $wallet, SolFubDraft $d, SolFubDraftItem $it, array $in): SolFubDraftItem
    {
        $this->authorize($wallet, $d);
        $this->belongs($d, $it);
        $this->editable($d, false);
        $this->notLive($it);
        $v = Validator::make($in, $this->itemRules(true))->validate();
        $this->checkCurve($v, $it);
        if (isset($v['layer'])) {
            $this->checkLayer($d, $v['layer']);
        }
        $map = ['layer' => 'layer_key', 'name' => 'name', 'description' => 'description', 'rarity' => 'rarity', 'price' => 'price',
            'max_mint' => 'max_mint', 'curve_bps' => 'curve_bps', 'price_cap' => 'price_cap'];
        foreach ($map as $k => $col) {
            if (array_key_exists($k, $v) && $v[$k] !== null) {
                $it->$col = $v[$k];
            }
        }
        $it->save();
        $this->touch($d);

        return $it;
    }

    /** @return array{item: SolFubDraftItem, report: array<string, mixed>} */
    public function replaceItemSvg(string $wallet, SolFubDraft $d, SolFubDraftItem $it, string $svg, ?bool $large = null): array
    {
        $this->authorize($wallet, $d);
        $this->belongs($d, $it);
        $this->editable($d, false);
        $this->notLive($it);
        if (strlen($svg) > SvgSanitizer::MAX_INPUT) {
            throw ValidationException::withMessages(['svg' => 'The file is larger than 512 KB']);
        }
        $r = $this->sanitize($svg, $it, (bool) ($large ?? $it->large));
        $this->checkLarge($d, $it->large, $it);
        $it->update(['svg_original' => $svg]);
        $this->touch($d);

        return ['item' => $it->fresh(), 'report' => $r];
    }

    public function deleteItem(string $wallet, SolFubDraft $d, SolFubDraftItem $it, bool $confirmed): void
    {
        $this->authorize($wallet, $d);
        $this->belongs($d, $it);
        $this->editable($d, false);
        $this->notLive($it);
        if (! $confirmed) {
            throw ValidationException::withMessages(['confirm' => 'Deleting an item needs confirmation']);
        }
        // a synced item disappears from the draft: the operator's next sync removes its chain record (a tombstone)
        $it->delete();
        $this->touch($d);
    }

    private function belongs(SolFubDraft $d, SolFubDraftItem $it): void
    {
        if ((int) $it->sol_fub_draft_id !== (int) $d->id) {
            throw new AuthorizationException('Item not in this draft');
        }
    }

    /** @return array<string, mixed> */
    public function validateSvg(string $svg, bool $large = false): array
    {
        $r = $this->sanitizer->sanitize($svg, 's0', $large);

        return self::report($r) + ['sha256' => $r['ok'] ? hash('sha256', $r['svg']) : null];
    }

    /**
     * @param  array<string, mixed>  $r
     * @return array<string, mixed>
     */
    public static function report(array $r): array
    {
        return ['ok' => $r['ok'], 'size' => $r['size'], 'large' => $r['large'], 'errors' => array_values($r['errors']), 'removed' => array_values($r['removed']),
            'dangerous' => $r['dangerous'], 'warnings' => array_values($r['warnings']), 'version' => $r['version']];
    }

    // ------------------------------------------------------------------------------------------------- budget / snapshot

    public function tierIndex(SolFubDraft $d): int
    {
        $t = array_search((string) $d->setting('tier', 'common'), self::TIERS, true);

        return $t === false ? 0 : (int) $t;
    }

    /** Item slots: from the chain once committed, else one common voucher (25) as a sketch budget. */
    public function slots(SolFubDraft $d): int
    {
        return (int) $d->setting('slots', self::SLOTS_PER_VOUCHER[0]);
    }

    /** @return array<string, mixed> */
    public function budget(SolFubDraft $d): array
    {
        $items = $d->items()->get(['layer_key', 'size', 'large']);
        $layers = $d->layers()->get(['key']);
        $t = $this->tierIndex($d);
        $per = [];
        foreach ($layers as $l) {
            $per[$l->key] = (int) $items->where('layer_key', $l->key)->max('size');
        }

        return [
            'tier' => self::TIERS[$t], 'slots' => $this->slots($d), 'used' => $items->count(), 'layers' => $layers->count(), 'maxLayers' => self::MAX_LAYERS[$t],
            'largeItems' => $items->where('large', true)->count(), 'largeCap' => self::LARGE_ITEMS[$t],
            'heaviest' => array_sum($per) + self::WRAPPER_BASE + self::WRAPPER_PER_LAYER * $layers->count(), 'composedCap' => self::COMPOSED_CAP[$t],
            'itemMax' => SvgSanitizer::ITEM_MAX, 'largeItemMax' => SvgSanitizer::LARGE_MAX,
        ];
    }

    /** @return array<string, mixed> Full draft state for its owner (SVG bytes are fetched per item). */
    public function snapshot(SolFubDraft $d): array
    {
        return [
            'id' => $d->id, 'name' => $d->name, 'description' => $d->description, 'status' => $d->status, 'owner' => $d->owner,
            'fub' => $d->fub_address, 'island' => $d->island_address, 'chainId' => $d->chain_id, 'commitSignature' => $d->commit_signature,
            'publishSignature' => $d->publish_signature, 'syncState' => $d->sync_state, 'syncError' => $d->sync_error, 'revision' => $d->revision,
            'settings' => $d->settings ?? [],
            'layers' => $d->layers()->get()->map(fn ($l) => ['key' => $l->key, 'name' => $l->name, 'required' => (bool) $l->required])->all(),
            'items' => $d->items()->get()->map(fn ($i) => [
                'id' => $i->id, 'layer' => $i->layer_key, 'name' => $i->name, 'description' => $i->description, 'rarity' => $i->rarity,
                'price' => (int) $i->price, 'maxMint' => (int) $i->max_mint, 'curveBps' => (int) $i->curve_bps, 'priceCap' => (int) $i->price_cap,
                'large' => (bool) $i->large, 'size' => (int) $i->size, 'sha256' => $i->sha256, 'chainItemId' => $i->chain_item_id, 'live' => (bool) $i->live,
                'synced' => $i->chain_item_id !== null && $i->synced_meta_hash === OperatorDoc::metaHash($i), 'warnings' => $i->report['warnings'] ?? [],
            ])->all(),
            'log' => $d->logs()->limit(30)->get(['kind', 'item', 'label', 'ok', 'signature', 'error', 'created_at'])->all(),
            'budget' => $this->budget($d),
            'operatorDoc' => $d->committed() ? OperatorDoc::build($d) : null,
        ];
    }
}
