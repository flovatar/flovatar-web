<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Throwable;

/**
 * flovatar.com/portal on the Flow host (config/portal_page.php, PORTAL_PAGE_MODE, docs/PORTAL-PAGE.md).
 *
 *  mode()      off | tease | announced | live | paused for this request (stealth-unlocked requests may see PORTAL_PAGE_STEALTH_MODE)
 *  enabled()   mode != off: the page answers, the nav item "The Portal" shows, entry points link to route('portal.page')
 *  url()       where site entry points ("The Portal" nav item, home Portal card, "Visit the Portal") should go: the page
 *              while it is on, else the Portal on the Solana site (App\Support\Chain::portalUrl())
 *
 * Off (the default) changes nothing anywhere: every helper falls back to the pre-page behaviour.
 */
class PortalPage
{
    public const MODES = ['off', 'tease', 'announced', 'live', 'paused'];

    /** Mode for this request. The Solana host never shows this page (it hosts the Portal itself). */
    public static function mode(?Request $request = null): string
    {
        $request ??= request();
        if ($request && Chain::isSolana($request)) {
            return 'off';
        }
        $public = self::normalize(config('portal_page.mode'));
        $stealth = (string) config('portal_page.stealth_mode', '');
        if ($stealth !== '' && $request && in_array($stealth, self::MODES, true) && $stealth !== $public && Stealth::gated($request)) {
            $request->attributes->set('portal_page.stealth', true);

            return $stealth;
        }

        return $public;
    }

    /** Did this request see the stealth preview mode? (Its response must never be shared.) */
    public static function sawStealth(?Request $request = null): bool
    {
        $request ??= request();

        return (bool) ($request?->attributes->get('portal_page.stealth', false));
    }

    public static function enabled(?Request $request = null): bool
    {
        return self::mode($request) !== 'off';
    }

    /** Notify-me form shown and accepted (tease, announced, paused). */
    public static function acceptsNotify(?Request $request = null): bool
    {
        return in_array(self::mode($request), ['tease', 'announced', 'paused'], true);
    }

    /** When the crossing opens, as words for the not-yet-open modes (PORTAL_PAGE_OPENS; never a date by default). */
    public static function opensWhen(): string
    {
        $w = trim((string) config('portal_page.opens_when', ''));

        return $w !== '' ? $w : 'January–February 2027';
    }

    /**
     * Campaign reveals (PORTAL_PAGE_REVEAL_FUB_AT / PORTAL_PAGE_REVEAL_DESIGLICIOUS_AT): may the not-yet-open page
     * (tease, announced) name this product yet? Unset or unreadable = not named (default), an ISO time = named from
     * then on. live/paused (mainnet) always name everything. Stealth testers can preview another moment with
     * ?pp_at=<ISO time> (that response is never shared).
     */
    public static function revealed(string $what, ?string $mode = null, ?Request $request = null): bool
    {
        $request ??= request();
        $mode ??= self::mode($request);
        if (! in_array($mode, ['tease', 'announced'], true)) {
            return true;
        }
        $at = self::parseTime((string) (config('portal_page.reveals', [])[$what] ?? ''));

        return $at !== null && self::now($request)->greaterThanOrEqualTo($at);
    }

    /** "Builds next" list of the story / FAQ, growing with the reveals (S11 Islands → S12 + FUB → S13 the full line). */
    public static function nextChapter(array $reveal, string $islands = 'the Islands'): string
    {
        $fub = (bool) ($reveal['fub'] ?? false);
        $desig = (bool) ($reveal['desiglicious'] ?? false);

        return match (true) {
            $fub && $desig => $islands.', the FUB, Desiglicious and the ĐUST economy',
            $fub => $islands.', the FUB and more on the way',
            $desig => $islands.', Desiglicious and more on the way',
            default => $islands.', where every TerraKit becomes an island, and more on the way',
        };
    }

    /** Now, or the stealth-only preview moment ?pp_at=<ISO time>. */
    private static function now(?Request $request): CarbonImmutable
    {
        $at = $request ? trim((string) $request->query('pp_at', '')) : '';
        if ($at !== '' && Stealth::gated($request) && ($t = self::parseTime($at)) !== null) {
            $request->attributes->set('portal_page.stealth', true);

            return $t;
        }

        return CarbonImmutable::now('UTC');
    }

    private static function parseTime(string $s): ?CarbonImmutable
    {
        $s = trim($s);
        if ($s === '' || ! preg_match('/^\d{4}-\d{2}-\d{2}/', $s)) {
            return null;
        }
        try {
            return CarbonImmutable::parse($s, 'UTC');
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * PORTAL_PAGE_REDIRECT: where GET /portal sends visitors while the page is off ('' = 404 as before). Flow host only,
     * absolute http(s) URLs only.
     */
    public static function redirect(?Request $request = null): string
    {
        $request ??= request();
        if ($request && Chain::isSolana($request)) {
            return '';
        }
        $url = (string) config('portal_page.redirect', '');

        return preg_match('#^https?://[^\s]+$#i', $url) ? $url : '';
    }

    /** Entry point for site links to the Portal: this page while it is on, else the Portal on the Solana site. */
    public static function url(?Request $request = null): string
    {
        return self::enabled($request) ? route('portal.page') : Chain::portalUrl($request);
    }

    /** "Start crossing": the crossing UI (the Portal on the Solana site). */
    public static function crossingUrl(): string
    {
        $url = (string) config('portal_page.crossing_url', '');

        return $url !== '' ? $url : Chain::portalUrl();
    }

    /** "Try the test run" / "Open the test run". */
    public static function testRunUrl(): string
    {
        return (string) config('portal_page.test_run_url') ?: 'https://solana.flovatar.com';
    }

    /** mix() URL of the page's own bundle; a manifest without the entry (deploy in progress) must not 500 the page. */
    public static function asset(string $path): string
    {
        try {
            return (string) mix($path);
        } catch (Throwable) {
            return '/'.ltrim($path, '/');
        }
    }

    private static function normalize(mixed $mode): string
    {
        $mode = strtolower(trim((string) $mode));

        return in_array($mode, self::MODES, true) ? $mode : 'off';
    }
}
