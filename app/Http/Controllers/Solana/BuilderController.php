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
 * Alpine) and a Solana strip (wallet, ĐUST balance, Get ĐUST, link to the drip on /dust). Routes named sol.* so they win over the Flow-only list.
 */
class BuilderController extends Controller
{
    /** The Flow route name of each Solana builder route: the shared layout / nav check them (header, active tab, footer). */
    private const FLOW_NAMES = ['sol.builder' => 'builder', 'sol.builder.flobot' => 'builder.flobot', 'sol.flobot.builder' => 'flobot.builder',
        'sol.builder.dust' => 'builder.dust', 'sol.builder.dust.series' => 'builder.dust.series'];

    public function flovatar()
    {
        $this->asFlowRoute();

        return $this->wrap(app(FlowFlovatarBuilder::class)(), 'flovatar');
    }

    public function flobot()
    {
        $this->asFlowRoute();

        return $this->wrap(app(FlowFlobotBuilder::class)(), 'flobot');
    }

    public function likee(Request $request, ?string $series = null)
    {
        $this->asFlowRoute();
        $flow = $series === null ? app(FlowDustBuilder::class)() : app(FlowDustSeriesBuilder::class)();

        return $this->wrap($flow, 'likee');
    }

    public static function getDustUrl(): string
    {
        $url = (string) config('solana_builders.get_dust_url');

        return $url !== '' ? $url : (config('solana_market.enabled') ? '/get-dust' : 'https://jup.ag');
    }

    /**
     * From here on this request's route answers to the Flow builder's name, so the page renders exactly like testnet's
     * (layouts/guest: header-transparent + no footer on /builder; nav: Builder active). Only this matched route object
     * of this request changes: the name lookup (route('sol.builder')) and every other route stay as registered.
     */
    private function asFlowRoute(): void
    {
        $route = request()->route();
        $flow = $route ? (self::FLOW_NAMES[(string) $route->getName()] ?? null) : null;
        if ($flow) {
            $route->setAction(array_merge($route->getAction(), ['as' => $flow]));
        }
    }

    private function wrap($flow, string $kind)
    {
        if (! $flow instanceof View) {
            return $flow; // a redirect / 404 of the Flow controller stays as it is
        }

        $data = $flow->getData();
        if (\App\Chain\Solana\RemoteTemplates::origin() !== '') {
            // the builders program's template ids are another site's (SOLANA_BUILDERS_TEMPLATES_ORIGIN): its template sets
            // and Likee series, never this DB's (App\Chain\Solana\RemoteTemplates)
            if (isset($data['templatesScript'])) {
                $data['templatesScript'] = \App\Chain\Solana\RemoteTemplates::script((string) $data['templatesScript']);
            }
            if ($kind === 'likee' && array_key_exists('series', $data)) {
                $data['series'] = \App\Chain\Solana\RemoteTemplates::likeeSeries('/'.request()->path()) ?? $data['series'];
            }
        }

        return response()->view('sol-builders.page', [
            'flowView' => $flow->name(),
            'flowData' => $data,
            'kind' => $kind,
            'client' => SolSite::clientConfig(),
            'getDust' => self::getDustUrl(),
        ]);
    }
}
