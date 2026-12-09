<?php

namespace App\Support;

/**
 * ĐUST listing currency helpers. The Flow ĐUST marketplace was removed from the site (2026-12-07, Luca: the ĐUST
 * market lives on Solana): no ĐUST UI, the indexer ignores ĐUST storefront listings (DustStorefrontProcessor) and every
 * public query excludes rows in currency DUST (Sale/SaleOffer::scopeNotDust), so rows written while it was on
 * (testnet) never show up as FLOW listings. The DB columns stay.
 */
class DustMarket
{
    public const CURRENCY = 'DUST';

    /** A.<flovatar>.FlovatarDustToken.Vault on this network (exact contract address, never a substring match). */
    public static function vaultTypeId(): string
    {
        return 'A.'.self::contractHex().'.FlovatarDustToken.Vault';
    }

    public static function contractHex(): string
    {
        return strtolower(str_replace('0x', '', (string) (config('services.flow.address') ?: config('flovatar.contractAddress'))));
    }

    /** Listing/sale currency from an event's salePaymentVaultType (Type object or String in ResourceDestroyed). */
    public static function currencyFromVault($vault): string
    {
        $id = is_array($vault) ? (string) ($vault['typeID'] ?? '') : (string) $vault;
        if ($id === self::vaultTypeId()) {
            return self::CURRENCY;
        }
        if (str_ends_with($id, '.FlowUtilityToken.Vault') || str_ends_with($id, '.DapperUtilityCoin.Vault')) {
            return 'DUC';
        }

        return 'FLOW';
    }

    public static function isDustVault($vault): bool
    {
        return self::currencyFromVault($vault) === self::CURRENCY;
    }

    /** Model currency with the legacy fallback for rows written before the column existed. */
    public static function currencyOf($row): string
    {
        $c = is_array($row) ? ($row['currency'] ?? null) : ($row->currency ?? null);
        if ($c) {
            return (string) $c;
        }
        $dapper = is_array($row) ? ($row['is_dapper'] ?? false) : ($row->is_dapper ?? false);

        return $dapper ? 'DUC' : 'FLOW';
    }
}
