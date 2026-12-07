<?php

namespace App\Support;

use Illuminate\Http\Request;

/**
 * Announce-later sections of the ĐUST page (config/dust_page.php, resources/views/partials/v2/dust-spend-*.blade.php).
 *
 *  desiglicious()   "Design with Desiglicious" row: Stealth feature dust_desig (DUST_PAGE_DESIGLICIOUS_MODE).
 *  solanaMarket()   "The ĐUST marketplace" row: Stealth feature dust_sol_market (DUST_PAGE_SOLANA_MARKET_MODE); on the
 *                   Flow host only with the Solana pointers (nothing on Flow names Solana without them), on the Solana
 *                   host only while its market (/market, SOLANA_MARKET) runs there.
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
        $here = Chain::isSolana($request) ? CrossChain::marketHere($request) : SolanaPointers::enabled($request);
        if (! Stealth::active(self::SOLANA_MARKET) || ! $here) {
            return false;
        }

        return Stealth::visible(self::SOLANA_MARKET, $request);
    }

    /**
     * Where the Desiglicious CTA goes: the FUB studio (Desiglicious lives inside it): the Solana site's with the pointers
     * on the Flow host, else this site's (the Solana host's own /fub).
     */
    public static function desigliciousUrl(): string
    {
        $url = (string) config('dust_page.desiglicious_url', '');
        if ($url !== '') {
            return $url;
        }

        return SolanaPointers::enabled() ? SolanaPointers::url('/fub') : url('/fub');
    }

    /** Where the market CTA goes: the Solana site's ĐUST + SOL market (our front on Tensor's marketplace program). */
    public static function solanaMarketUrl(): string
    {
        $url = (string) config('dust_page.solana_market_url', '');

        if ($url !== '') {
            return $url;
        }

        return Chain::isSolana() ? url('/market') : SolanaPointers::url('/market');
    }
}
