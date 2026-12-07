<?php

namespace App\Support;

use Illuminate\Http\Request;

/**
 * Announce-later sections of the ĐUST page (config/dust_page.php, resources/views/partials/v2/dust-spend-*.blade.php).
 * Solana-site version (feature/solana-site): the same flags as develop, the sections and CTAs of this host.
 *
 *  desiglicious()   "Design with Desiglicious" row: Stealth feature dust_desig (DUST_PAGE_DESIGLICIOUS_MODE).
 *  solanaMarket()   "The ĐUST marketplace" row: Stealth feature dust_sol_market (DUST_PAGE_SOLANA_MARKET_MODE), only on the
 *                   Solana host while its market (/market, SOLANA_MARKET) runs here. (develop: on the Flow host with
 *                   SOLANA_POINTERS, linking to the Solana site.)
 *
 * Both go through Stealth::visible(), so a stealth render marks the response private (never edge-cached) and anonymous
 * visitors, crawlers and headless builds get the page exactly as with the flag off.
 */
class DustPage
{
    public const DESIGLICIOUS = 'dust_desig';

    public const SOLANA_MARKET = 'dust_sol_market';

    public static function desiglicious(?Request $request = null): bool
    {
        return Stealth::visible(self::DESIGLICIOUS, $request);
    }

    public static function solanaMarket(?Request $request = null): bool
    {
        $request ??= request();
        if (! Stealth::active(self::SOLANA_MARKET) || ! Chain::isSolana($request) || ! CrossChain::marketHere($request)) {
            return false;
        }

        return Stealth::visible(self::SOLANA_MARKET, $request);
    }

    /** Where the Desiglicious CTA goes: the FUB studio of this site (Desiglicious lives inside it). */
    public static function desigliciousUrl(): string
    {
        $url = (string) config('dust_page.desiglicious_url', '');

        return $url !== '' ? $url : url('/fub');
    }

    /** Where the market CTA goes: this host's ĐUST + SOL market (our front on Tensor's marketplace program). */
    public static function solanaMarketUrl(): string
    {
        $url = (string) config('dust_page.solana_market_url', '');

        return $url !== '' ? $url : url('/market');
    }
}
