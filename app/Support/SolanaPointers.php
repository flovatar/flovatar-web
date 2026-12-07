<?php

namespace App\Support;

use Illuminate\Http\Request;

/**
 * Pointers from the Flow site to the Solana side (config/solana_pointers.php, SOLANA_POINTERS; off by default):
 *
 *  - the chain pill in the navigation, v2 and legacy (partials/v2/chain-pill: "Go to the Solana side" + "Visit the Portal");
 *  - /islands and /fub pages (and their sub-pages) render a "now lives on the other side" panel instead of the Flow page
 *    (App\Http\Middleware\SolanaPointerPage), only for requests that can see the feature: the stealth gating is unchanged;
 *  - a notice bar on the builders (partials/solana-builder-notice), the builders stay usable.
 *
 * Flow host only (App\Support\Chain): the Solana host never shows them.
 */
class SolanaPointers
{
    /** Builder pages that get the notice bar (route names). */
    public const BUILDER_ROUTES = ['builder', 'builder.*', 'flobot.builder', 'builder-psyche'];

    public static function enabled(?Request $request = null): bool
    {
        return (bool) config('solana_pointers.enabled', false) && Chain::isFlow($request);
    }

    /** A path on the Solana site, e.g. url('/islands'). */
    public static function url(string $path = '/'): string
    {
        return Chain::solanaUrl().'/'.ltrim($path, '/');
    }

    public static function portalUrl(): string
    {
        return Chain::portalUrl();
    }

    /**
     * "Visit the Portal" links on Flow-host pages (home hero + Portal card, /dust): the Flow host's own /portal page once
     * it exists and is switched on (config portal_page.mode not 'off', route portal.page), else the Solana site's Portal.
     */
    public static function portalHref(): string
    {
        $mode = config('portal_page.mode');
        if (is_string($mode) && $mode !== '' && $mode !== 'off' && \Illuminate\Support\Facades\Route::has('portal.page')) {
            return route('portal.page');
        }

        return self::portalUrl();
    }

    /**
     * Sign-up / passkey entry points of the Flow site (nav "Sign up", home card, /passkey): with the pointers on they go
     * to the Solana site's account (email + Face ID / passkey, no wallet needed). `?signup=1` opens its sign-in panel.
     */
    public static function signupUrl(): string
    {
        return self::url('/').'?signup=1';
    }

    /** GET /passkey answers with a redirect to signupUrl() (no stealth 404 for it). */
    public static function passkeyRedirect(Request $request): bool
    {
        return $request->isMethod('GET') && $request->is('passkey') && self::enabled($request);
    }

    /** Chain pill in the navigation: the Solana site's own rule (Chain::showPill) or the pointers. */
    public static function showPill(?Request $request = null): bool
    {
        return Chain::showPill($request) || self::enabled($request);
    }

    /** Notice bar on top of the builders. */
    public static function builderNotice(?Request $request = null): bool
    {
        $request ??= request();

        return self::enabled($request) && $request->routeIs(...self::BUILDER_ROUTES);
    }
}
