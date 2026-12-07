<?php

namespace App\Http\Controllers\Solana;

use App\Chain\Solana\Showroom;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;

/**
 * Showroom of the Solana host (docs/SOLANA-SITE.md §F2): the whole collection, every card with its chain badge, chain
 * filter all | solana | flow. Server-rendered (same HTML for every visitor of a URL: cacheable), JSON at /sol/api/showroom.
 */
class ShowroomController extends Controller
{
    public function flovatars(Request $r)
    {
        return $this->page($r, 'flovatar');
    }

    public function flobots(Request $r)
    {
        return $this->page($r, 'flobot');
    }

    public function collectibles(Request $r)
    {
        return $this->page($r, 'collectible');
    }

    public function api(Request $r)
    {
        $kind = (string) $r->query('kind', 'flovatar');

        return response()->json(self::params($r, isset(Showroom::KINDS[$kind]) ? $kind : 'flovatar'));
    }

    private static function params(Request $r, string $kind): array
    {
        $chain = (string) $r->query('chain', 'all');
        $q = mb_substr(trim((string) $r->query('q', '')), 0, 64);
        $sort = (string) $r->query('sort', 'newest');
        $page = max(1, min(10000, (int) $r->query('page', 1)));
        $res = Showroom::query($kind, $chain, $q, $sort, $page);

        return $res + ['kind' => $kind, 'chain' => in_array($chain, ['all', 'solana', 'flow'], true) ? $chain : 'all', 'q' => $q,
            'sort' => in_array($sort, Showroom::SORTS, true) ? $sort : 'newest'];
    }

    private function page(Request $r, string $kind)
    {
        $data = self::params($r, $kind);

        return response()->view('sol-site.showroom', $data + ['kinds' => Showroom::KINDS, 'path' => '/'.Showroom::KINDS[$kind]['path']]);
    }
}
