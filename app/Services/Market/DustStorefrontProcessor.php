<?php

namespace App\Services\Market;

use App\Models\SaleOffer;
use App\Services\Flow\FlowEventTypes;
use App\Support\DustMarket;

/**
 * NFTStorefrontV2 events the legacy branches of ProcessGraffleEvents must not see: listings paid in
 * FlovatarDustToken.Vault, plus Listing.ResourceDestroyed of ANY currency (Cadence 1.0 cancels/cleanups emit only that).
 *
 * The Flow ĐUST marketplace was removed from the site (2026-12-07, Luca: the ĐUST market lives on Solana): ĐUST
 * listings are acknowledged without writing anything, so they never show up as FLOW/Dapper listings. A destroyed
 * listing of any other currency still removes its offer row.
 */
class DustStorefrontProcessor
{
    public static function suffix(string $type): ?string
    {
        if (! FlowEventTypes::isStorefront($type)) {
            return null;
        }
        foreach (['ListingAvailable', 'ListingCompleted', 'Listing.ResourceDestroyed'] as $s) {
            if (str_ends_with($type, '.NFTStorefrontV2.'.$s)) {
                return $s;
            }
        }

        return null;
    }

    /** True when this processor owns the event (the legacy branches must not see it). */
    public function handles($event): bool
    {
        $s = self::suffix((string) $event->type);
        if ($s === null) {
            return false;
        }
        if ($s === 'Listing.ResourceDestroyed') {
            return true;
        }

        return DustMarket::isDustVault($event->flow_metadata['salePaymentVaultType'] ?? null);
    }

    /** Returns true when the event is fully applied (mark synced). */
    public function process($event): bool
    {
        $meta = $event->flow_metadata;
        $meta = is_object($meta) && method_exists($meta, 'toArray') ? $meta->toArray() : (array) $meta;
        $s = self::suffix((string) $event->type);

        if ($s === 'Listing.ResourceDestroyed' && ! empty($meta['listingResourceID'])
            && ! DustMarket::isDustVault($meta['salePaymentVaultType'] ?? null)) {
            // cancel / cleanup of a FLOW/Dapper listing: the offer row goes, matched by the global listing uuid
            SaleOffer::where('listing_id', $meta['listingResourceID'])->delete();
        }

        return true;
    }
}
