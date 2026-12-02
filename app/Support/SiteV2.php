<?php

namespace App\Support;

use Illuminate\Http\Request;
use Throwable;

/**
 * Site v2 (refreshed design, docs/SITE-V2.md): SITE_V2_MODE = off | stealth | on, Stealth feature `site_v2`.
 *
 *  off      every page renders exactly as before (no `site-v2` body class, no v2.css link, old markup branches).
 *  stealth  only stealth requests (signed fl_s cookie / admin wallet session) get the v2 look; anonymous visitors,
 *           crawlers and static (headless) builds get the "off" output byte for byte.
 *  on       public, static shells are built with the v2 look.
 *
 * All v2 CSS (resources/scss/v2.scss → public/css/v2.css) is scoped under `body.site-v2`; markup that differs lives in
 * `@if(\App\Support\SiteV2::active()) … @else <old> @endif` branches, so the off path is untouched.
 */
class SiteV2
{
    public const FEATURE = 'site_v2';

    /** Class added to <body> by every layout while v2 is active for the request. */
    public const BODY_CLASS = 'site-v2';

    /** Is the v2 look rendered for this request? (Blade/controllers; marks a stealth render private.) */
    public static function active(?Request $request = null): bool
    {
        return Stealth::visible(self::FEATURE, $request);
    }

    /** off | stealth | on (config only, never request-based). */
    public static function mode(): string
    {
        return Stealth::mode(self::FEATURE);
    }

    /**
     * ' site-v2' (leading space) while active, '' otherwise: appended to the layout's body class attribute.
     * The homepage also gets 'v2-nav-flow' (before 'site-v2'): its hero starts below the navigation bar instead of under it.
     */
    public static function bodyClass(?Request $request = null): string
    {
        if (! self::active($request)) {
            return '';
        }
        $request ??= request();

        return ($request->routeIs('home') ? ' v2-nav-flow' : '').' '.self::BODY_CLASS;
    }

    /**
     * URL of the v2 stylesheet: mix('css/v2.css'). A manifest without the entry (deploy in progress, old build) must
     * not take the whole site down, so it falls back to the plain path.
     */
    public static function cssUrl(): string
    {
        try {
            return (string) mix('css/v2.css');
        } catch (Throwable) {
            return '/css/v2.css';
        }
    }
}
