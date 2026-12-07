<?php

namespace App\Http\Controllers\Solana;

use App\Chain\Solana\SolSite;
use App\Http\Controllers\BuilderController as FlowFlovatarBuilder;
use App\Http\Controllers\Controller;
use App\Http\Controllers\DustBuilderController as FlowDustBuilder;
use App\Http\Controllers\DustSeriesBuilderController as FlowDustSeriesBuilder;
use App\Http\Controllers\FlobotBuilderController as FlowFlobotBuilder;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

/**
 * Builders on the Solana host (SOLANA_BUILDERS, config/solana_builders.php, docs/SOLANA-SITE.md §F6). The Flow builder
 * controllers still prepare the data (templates script, Likee series) and the Flow views render as they are; the page
 * adds the Solana assets (window.SOL_SITE.builders + js/sol-site.js, which installs the chain mixins before app.js starts
 * Alpine) and a Solana strip (wallet, ĐUST balance, Get ĐUST). Routes named sol.* so they win over the Flow-only list.
 */
class BuilderController extends Controller
{
    public function flovatar()
    {
        return $this->wrap(app(FlowFlovatarBuilder::class)(), 'flovatar');
    }

    public function flobot()
    {
        return $this->wrap(app(FlowFlobotBuilder::class)(), 'flobot');
    }

    public function likee(Request $request, ?string $series = null)
    {
        $flow = $series === null ? app(FlowDustBuilder::class)() : app(FlowDustSeriesBuilder::class)();

        return $this->wrap($flow, 'likee');
    }

    /** /dust/claim: ĐUST balance, drip of each Flovatar, Get ĐUST. */
    public function dust()
    {
        return response()->view('sol-builders.dust', ['client' => SolSite::clientConfig(), 'getDust' => self::getDustUrl()]);
    }

    public static function getDustUrl(): string
    {
        $url = (string) config('solana_builders.get_dust_url');

        return $url !== '' ? $url : (config('solana_market.enabled') ? '/get-dust' : 'https://jup.ag');
    }

    private function wrap($flow, string $kind)
    {
        if (! $flow instanceof View) {
            return $flow; // a redirect / 404 of the Flow controller stays as it is
        }

        return response()->view('sol-builders.page', [
            'flowView' => $flow->name(),
            'flowData' => $flow->getData(),
            'kind' => $kind,
            'client' => SolSite::clientConfig(),
            'getDust' => self::getDustUrl(),
        ]);
    }
}
