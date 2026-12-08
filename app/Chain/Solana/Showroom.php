<?php

namespace App\Chain\Solana;

use App\Chain\FlowCatalog;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Showroom of the Solana host (Luca Q4 a: the WHOLE collection, each card with its chain): the Flow tables
 * (flovatars / flobots / dust_collectibles) LEFT JOIN sol_assets on (kind, flow_id), plus the Solana-only items (minted
 * on Solana after the switch, ids continuing the Flow sequence) that have no Flow row. Chain filter all | solana | flow.
 */
class Showroom
{
    public const KINDS = [
        'flovatar' => ['table' => 'flovatars', 'label' => 'Flovatars', 'path' => 'showroom', 'item' => 'flovatars'],
        'flobot' => ['table' => 'flobots', 'label' => 'Flobots', 'path' => 'showroom/flobot', 'item' => 'flobots'],
        'collectible' => ['table' => 'dust_collectibles', 'label' => 'Stardust Collectibles', 'path' => 'showroom/dust-collectible', 'item' => 'collectibles'],
    ];

    public const SORTS = ['newest', 'oldest', 'rarity'];

    /**
     * @return array{items: array, total: int, page: int, pages: int, counts: array{all: int, solana: int, flow: int}}
     */
    public static function query(string $kind, string $chain = 'all', string $q = '', string $sort = 'newest', int $page = 1, ?int $perPage = null): array
    {
        $def = self::KINDS[$kind] ?? self::KINDS['flovatar'];
        $perPage ??= (int) config('solana_chain.showroom_page_size', 24);
        $page = max(1, $page);
        $chain = in_array($chain, ['all', 'solana', 'flow'], true) ? $chain : 'all';
        $sort = in_array($sort, self::SORTS, true) ? $sort : 'newest';
        $table = $def['table'];
        $hasRarity = $kind !== 'flobot';

        $flowRows = DB::table(FlowCatalog::table($table).' as f')
            ->leftJoin('sol_assets as s', function ($j) use ($kind) {
                $j->on('s.flow_id', '=', 'f.flow_id')->where('s.kind', '=', $kind)->where('s.burnt', '=', false);
                if ($extra = array_keys(Addresses::extraCollections())) {
                    $j->whereNotIn('s.collection', $extra); // an extra instance's #N is not the Flow #N (builders devnet)
                }
            })
            ->whereNotNull('f.flow_id')
            ->select([
                'f.flow_id', 'f.name', 'f.flow_address',
                DB::raw($hasRarity ? 'f.rare_count as rare' : '0 as rare'),
                DB::raw($hasRarity ? 'f.epic_count as epic' : '0 as epic'),
                DB::raw($hasRarity ? 'f.legendary_count as legendary' : '0 as legendary'),
                's.address as sol_address', 's.owner as sol_owner', 's.holder as sol_holder', 's.image as sol_image', 's.collection as sol_collection',
                DB::raw('1 as has_flow'),
            ]);
        $solOnly = DB::table('sol_assets as s2')
            ->where('s2.kind', $kind)->where('s2.burnt', false)
            ->where(function ($w) use ($table) {
                $w->whereNotExists(fn ($x) => $x->select(DB::raw(1))->from(FlowCatalog::table($table).' as f2')->whereColumn('f2.flow_id', 's2.flow_id'));
                if ($extra = array_keys(Addresses::extraCollections())) {
                    $w->orWhereIn('s2.collection', $extra);
                }
            })
            ->select([
                's2.flow_id', 's2.name', DB::raw('NULL as flow_address'),
                DB::raw('0 as rare'), DB::raw('0 as epic'), DB::raw('0 as legendary'),
                's2.address as sol_address', 's2.owner as sol_owner', 's2.holder as sol_holder', 's2.image as sol_image', 's2.collection as sol_collection',
                DB::raw('0 as has_flow'),
            ]);

        $base = DB::query()->fromSub($flowRows->unionAll($solOnly), 'u');
        $q = trim($q);
        if ($q !== '') {
            $qq = ltrim($q, '#');
            $base->where(function ($w) use ($qq) {
                if (ctype_digit($qq)) {
                    $w->where('u.flow_id', (int) $qq);
                }
                $w->orWhere('u.name', 'like', '%'.str_replace(['%', '_'], ['\%', '\_'], $qq).'%');
            });
        }
        $counts = ['all' => 0, 'solana' => 0, 'flow' => 0];
        try {
            $c = (clone $base)->selectRaw('count(*) as n, sum(case when u.sol_address is null then 0 else 1 end) as sol')->first();
            $counts = ['all' => (int) $c->n, 'solana' => (int) $c->sol, 'flow' => (int) $c->n - (int) $c->sol];
        } catch (Throwable) {
        }
        if ($chain === 'solana') {
            $base->whereNotNull('u.sol_address');
        } elseif ($chain === 'flow') {
            $base->whereNull('u.sol_address');
        }
        $total = $counts[$chain];
        match ($sort) {
            'oldest' => $base->orderBy('u.flow_id'),
            'rarity' => $base->orderByDesc('u.legendary')->orderByDesc('u.epic')->orderByDesc('u.rare')->orderBy('u.flow_id'),
            default => $base->orderByDesc('u.flow_id'),
        };
        $rows = $base->offset(($page - 1) * $perPage)->limit($perPage)->get();
        $items = [];
        foreach ($rows as $r) {
            $onSol = $r->sol_address !== null;
            $items[] = [
                'kind' => $kind,
                'flow_id' => (string) $r->flow_id,
                'name' => (string) ($r->name ?? ''),
                'chain' => $onSol ? 'solana' : 'flow',
                'sol_address' => $r->sol_address,
                'owner' => $onSol ? $r->sol_owner : $r->flow_address,
                'listed' => $r->sol_holder === 'listing',
                'rarity' => (int) $r->legendary > 0 ? 'legendary' : ((int) $r->epic > 0 ? 'epic' : ((int) $r->rare > 0 ? 'rare' : 'common')),
                'image' => Art::itemImage($kind, (string) $r->flow_id, $onSol, (bool) $r->has_flow, $r->sol_image, Addresses::programOf($r->sol_collection)),
                'url' => '/'.$def['item'].'/'.$r->flow_id,
            ];
        }

        return ['items' => $items, 'total' => $total, 'page' => $page, 'pages' => max(1, (int) ceil($total / $perPage)), 'counts' => $counts];
    }
}
