<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Items that crossed through the Portal (Flow → Solana). The Portal moves the Flow NFT into a locked Flow account whose
 * keys are revoked (testnet LOCK 0x3faaefee0a8ab9b0 + LOCK2 0xdbcd56331b70b96f, mainnet LOCK2 0x0e9a3299e5ab890d) and
 * mints it on Solana with the same id. On the Flow host such an item is "crossed": its page shows a panel with the link
 * to the Solana item page instead of owner actions and the Flow ĐUST drip, the lock's collection page explains the lock,
 * cards carry an "On Solana" badge and the item is never listed for sale on Flow.
 *
 * Behind SOLANA_POINTERS (App\Support\SolanaPointers, Flow host only): off = every page renders as before.
 * Lock list: PORTAL_LOCK_ADDRESSES (comma separated) or the default of the Flow network (config/solana_pointers.php).
 * Lookups read the DB owner column (flow_address, kept by the indexer), never the chain.
 */
class PortalLocks
{
    /** kind => Flow DB table */
    public const TABLES = [
        'flovatar' => 'flovatars',
        'flobit' => 'flovatar_components',
        'flobot' => 'flobots',
        'collectible' => 'dust_collectibles',
        'pack' => 'packs',
    ];

    /** kind => item path on the Solana site (routes/solana-site.php on feature/solana-site: /flovatars/{id} …). Packs have no page there. */
    public const SOLANA_PATHS = [
        'flovatar' => 'flovatars',
        'flobit' => 'components',
        'flobot' => 'flobots',
        'collectible' => 'collectibles',
    ];

    /** model class (sale_offers.item_type) => kind */
    public const MODELS = [
        \App\Models\Flovatar::class => 'flovatar',
        \App\Models\FlovatarComponent::class => 'flobit',
        \App\Models\Flobot::class => 'flobot',
        \App\Models\DustCollectible::class => 'collectible',
        \App\Models\Pack::class => 'pack',
    ];

    public static function enabled(?Request $request = null): bool
    {
        return SolanaPointers::enabled($request) && self::addresses() !== [];
    }

    /** @return list<string> lower-case 0x… lock addresses of this network */
    public static function addresses(): array
    {
        $list = config('solana_pointers.lock_addresses');
        if ($list === null || $list === '') {
            $defaults = (array) config('solana_pointers.lock_defaults', []);
            $list = $defaults[(string) config('services.flow.network')] ?? [];
        }
        if (is_string($list)) {
            $list = explode(',', $list);
        }
        $out = [];
        foreach ((array) $list as $a) {
            $a = strtolower(trim((string) $a));
            if (preg_match('/^0x[0-9a-f]{16}$/', $a) && ! in_array($a, $out, true)) {
                $out[] = $a;
            }
        }

        return $out;
    }

    public static function isLock(?string $address, ?Request $request = null): bool
    {
        return $address !== null && self::enabled($request) && in_array(strtolower(trim($address)), self::addresses(), true);
    }

    /**
     * The item crossed (its DB owner is a lock): ['lock' => 0x…, 'url' => Solana item URL|null, 'label' => 'Flovatar'…].
     * Null when the feature is off or the item is not lock-owned. One indexed query, cached 60 s.
     */
    public static function crossed(string $kind, int|string|null $flowId, ?Request $request = null): ?array
    {
        $flowId = (string) $flowId;
        if (! isset(self::TABLES[$kind]) || ! preg_match('/^\d{1,20}$/', $flowId) || ! self::enabled($request)) {
            return null;
        }
        $owner = Cache::remember('portal-locks:owner:'.$kind.':'.$flowId, 60, function () use ($kind, $flowId) {
            try {
                return (string) DB::table(self::TABLES[$kind])->where('flow_id', $flowId)->value('flow_address');
            } catch (Throwable) {
                return '';
            }
        });
        $owner = strtolower((string) $owner);
        if (! in_array($owner, self::addresses(), true)) {
            return null;
        }

        return ['lock' => $owner, 'url' => self::solanaUrl($kind, $flowId), 'label' => self::label($kind, $flowId)];
    }

    /**
     * Item pages: wrap the Alpine component of a crossed item so that isOwned() is always false (no sell/gift/claim/equip
     * UI, whoever is signed in). Empty strings for normal items, so their markup does not change.
     */
    public static function xdataOpen(?array $crossed): string
    {
        return $crossed ? 'Object.assign(' : '';
    }

    public static function xdataClose(?array $crossed): string
    {
        return $crossed ? ', {isOwned() { return false; } })' : '';
    }

    /** Item page on the Solana site (same id), null for kinds without a page there. */
    public static function solanaUrl(string $kind, int|string $flowId): ?string
    {
        return isset(self::SOLANA_PATHS[$kind]) ? SolanaPointers::url(self::SOLANA_PATHS[$kind].'/'.$flowId) : null;
    }

    /** Human name of the item kind ("Flovatar", "Flobit", "TerraKit"…). */
    public static function label(string $kind, int|string|null $flowId = null): string
    {
        if ($kind === 'flobit' && $flowId !== null) {
            try {
                $category = DB::table('flovatar_components as c')
                    ->join('flovatar_templates as t', 't.id', '=', 'c.flovatar_template_id')
                    ->where('c.flow_id', (string) $flowId)->value('t.category');
            } catch (Throwable) {
                $category = null;
            }

            return match ((string) $category) {
                'land', 'fub' => 'TerraKit',
                'flobotkit' => 'Flobot Kit',
                'spark' => 'Spark',
                'boost' => 'Booster',
                default => 'Flobit',
            };
        }

        return ['flovatar' => 'Flovatar', 'flobit' => 'Flobit', 'flobot' => 'Flobot', 'collectible' => 'Psyche Likee', 'pack' => 'Pack'][$kind] ?? 'item';
    }

    /**
     * Items held by one lock, per kind (collection page header). Cached 5 min.
     *
     * @return array<string, int> kind => count (only kinds with items)
     */
    public static function counts(string $lock): array
    {
        $lock = strtolower(trim($lock));

        return Cache::remember('portal-locks:counts:'.$lock, 300, function () use ($lock) {
            $out = [];
            foreach (self::TABLES as $kind => $table) {
                try {
                    $n = (int) DB::table($table)->where('flow_address', $lock)->count();
                } catch (Throwable) {
                    $n = 0;
                }
                if ($n > 0) {
                    $out[$kind] = $n;
                }
            }

            return $out;
        });
    }

    /** Sale offers of crossed items never show as for sale on Flow (marketplace lists, search). */
    public static function excludeCrossedSales($query, string $table = 'sale_offers')
    {
        if (! self::enabled()) {
            return $query;
        }
        $locks = self::addresses();
        $query->whereNotIn($table.'.flow_address', $locks);
        foreach (self::MODELS as $class => $kind) {
            $query->whereNot(function ($q) use ($table, $class, $kind, $locks) {
                $q->where($table.'.item_type', $class)
                    ->whereIn($table.'.item_id', DB::table(self::TABLES[$kind])->select('id')->whereIn('flow_address', $locks));
            });
        }

        return $query;
    }
}
