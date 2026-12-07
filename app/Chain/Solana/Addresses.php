<?php

namespace App\Chain\Solana;

use App\Services\SolanaIslands\Pda;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;

/**
 * Addresses of the flovatar program (docs/EQUIP-SLOTS.md, PORTAL-V2.md): every crossed or minted item is the Core asset
 * at PDA ["asset", kind u8, flow_id u64 LE], so the Flow id alone gives the Solana address (no lookup needed); a worn
 * Flobit is owned by the host's equip PDA ["equip", host asset]; the typed-slot category map is ["catmap"].
 */
class Addresses
{
    public static function program(): string
    {
        return (string) config('solana_chain.flovatar_program');
    }

    public static function kindId(string $kind): int
    {
        $id = (int) (config('solana_chain.kind_ids')[$kind] ?? 0);
        if ($id < 1) {
            throw new InvalidArgumentException('unknown kind '.$kind);
        }

        return $id;
    }

    public static function kindName(int $id): ?string
    {
        $k = array_search($id, (array) config('solana_chain.kind_ids'), true);

        return $k === false ? null : (string) $k;
    }

    public static function u64(int|string $v): string
    {
        $n = (string) $v;
        if (! preg_match('/^\d{1,20}$/', $n)) {
            throw new InvalidArgumentException('bad u64');
        }

        return strrev(str_pad(gmp_export(gmp_init($n, 10), 1, GMP_MSW_FIRST | GMP_BIG_ENDIAN), 8, "\0", STR_PAD_LEFT));
    }

    /** Core asset address of (kind, flow id). */
    public static function asset(string $kind, int|string $flowId): string
    {
        $program = self::program();
        $kid = self::kindId($kind);

        return Cache::rememberForever('sol-pda:asset:'.$program.':'.$kid.':'.$flowId, fn () => Pda::find(['asset', chr($kid), self::u64($flowId)], $program)[0]);
    }

    /** Equip PDA of a host asset (owner of the Flobits it wears). */
    public static function equip(string $hostAsset): string
    {
        $program = self::program();

        return Cache::rememberForever('sol-pda:equip:'.$program.':'.$hostAsset, fn () => Pda::find(['equip', \App\Services\SolanaIslands\Decoder::b58decode($hostAsset)], $program)[0]);
    }

    public static function catmap(): string
    {
        $program = self::program();

        return Cache::rememberForever('sol-pda:catmap:'.$program, fn () => Pda::find(['catmap'], $program)[0]);
    }

    /** collection address => kind */
    public static function collections(): array
    {
        return (array) config('solana_chain.collections');
    }

    public static function kindOfCollection(?string $collection): ?string
    {
        return $collection !== null ? (self::collections()[$collection] ?? null) : null;
    }

    public static function collectionOf(string $kind): ?string
    {
        $c = array_search($kind, self::collections(), true);

        return $c === false ? null : (string) $c;
    }

    public static function isAddress(?string $s): bool
    {
        return is_string($s) && preg_match('/^[1-9A-HJ-NP-Za-km-z]{32,44}$/', $s) === 1;
    }
}
