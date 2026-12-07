<?php

namespace App\Support;

use Illuminate\Http\Request;

/**
 * Announce-later sections of the ĐUST page (config/dust_page.php, resources/views/partials/v2/dust-spend-*.blade.php).
 *
 *  desiglicious()   "Spend ĐUST at Desiglicious" row: Stealth feature dust_desig (DUST_PAGE_DESIGLICIOUS_MODE).
 *  solanaMarket()   "ĐUST marketplace on Solana" row: Stealth feature dust_sol_market (DUST_PAGE_SOLANA_MARKET_MODE)
 *                   + the Solana pointers on the Flow host (nothing on Flow names Solana without them).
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
        if (! Stealth::active(self::SOLANA_MARKET) || ! SolanaPointers::enabled($request)) {
            return false;
        }

        return Stealth::visible(self::SOLANA_MARKET, $request);
    }

    /** Where the Desiglicious CTA goes: the FUB studio (Desiglicious lives inside it). */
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

        return $url !== '' ? $url : SolanaPointers::url('/market');
    }
}
