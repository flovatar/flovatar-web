<?php

namespace App\Chain\Solana;

use App\Services\SolanaIslands\Pda;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;

/**
 * Addresses of the flovatar program (docs/EQUIP-SLOTS.md, PORTAL-V2.md): every crossed or minted item is the Core asset
 * at PDA ["asset", kind u8, flow_id u64 LE], so the Flow id alone gives the Solana address (no lookup needed); a worn
 * Flobit is owned by the host's equip PDA ["equip", host asset]; the typed-slot category map is ["catmap"].
 *
 * Instances (docs/SOLANA-SITE.md §Instances): the site can index more than one deployment of the program. The DEFAULT
 * instance = SOLANA_CHAIN_FLOVATAR_PROGRAM + SOLANA_CHAIN_COLLECTIONS; every EXTRA program (SOLANA_CHAIN_EXTRA_PROGRAMS,
 * plus the builders program while SOLANA_BUILDERS is on and it differs) brings its 5 collections, the PDAs
 * ["collection", kind u8] of that program. An item belongs to the instance of its collection: its asset / equip / catmap
 * PDAs and every tx on it use that program.
 */
class Addresses
{
    /** The default instance's program. */
    public static function program(): string
    {
        return (string) config('solana_chain.flovatar_program');
    }

    /** Extra instances' programs (default excluded, no duplicates). */
    public static function extraPrograms(): array
    {
        $list = (array) config('solana_chain.extra_programs');
        if (config('solana_builders.enabled') && (string) config('solana_builders.program') !== '') {
            $list[] = (string) config('solana_builders.program');
        }

        return array_values(array_filter(array_unique($list), fn ($p) => self::isAddress($p) && $p !== self::program()));
    }

    /** Every indexed program, default first. */
    public static function programs(): array
    {
        return array_values(array_unique(array_merge([self::program()], self::extraPrograms())));
    }

    /** @return array<string, array<string, string>> program => [collection => kind] */
    public static function instances(): array
    {
        static $memo = [];
        $extra = self::extraPrograms();
        $key = self::program().'|'.implode(',', $extra).'|'.md5(json_encode((array) config('solana_chain.collections')));
        if (isset($memo[$key])) {
            return $memo[$key];
        }
        $out = [self::program() => (array) config('solana_chain.collections')];
        foreach ($extra as $p) {
            $out[$p] = Cache::rememberForever('sol-pda:collections:'.$p, function () use ($p) {
                $c = [];
                foreach ((array) config('solana_chain.kind_ids') as $kind => $id) {
                    $c[Pda::find(['collection', chr((int) $id)], $p)[0]] = (string) $kind;
                }

                return $c;
            });
        }

        return $memo[$key] = $out;
    }

    /** Program (instance) of a collection; null = not one of ours. */
    public static function programOf(?string $collection): ?string
    {
        if ($collection === null) {
            return null;
        }
        foreach (self::instances() as $p => $cols) {
            if (isset($cols[$collection])) {
                return (string) $p;
            }
        }

        return null;
    }

    /** Collections of the extra instances only (collection => kind). */
    public static function extraCollections(): array
    {
        $out = [];
        foreach (self::instances() as $p => $cols) {
            if ($p !== self::program()) {
                $out += $cols;
            }
        }

        return $out;
    }

    /** Collections of one program (collection => kind). */
    public static function collectionsOf(string $program): array
    {
        return self::instances()[$program] ?? [];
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
    public static function asset(string $kind, int|string $flowId, ?string $program = null): string
    {
        $program = $program ?: self::program();
        $kid = self::kindId($kind);

        return Cache::rememberForever('sol-pda:asset:'.$program.':'.$kid.':'.$flowId, fn () => Pda::find(['asset', chr($kid), self::u64($flowId)], $program)[0]);
    }

    /** Equip PDA of a host asset (owner of the Flobits it wears). */
    public static function equip(string $hostAsset, ?string $program = null): string
    {
        $program = $program ?: self::program();

        return Cache::rememberForever('sol-pda:equip:'.$program.':'.$hostAsset, fn () => Pda::find(['equip', \App\Services\SolanaIslands\Decoder::b58decode($hostAsset)], $program)[0]);
    }

    public static function catmap(?string $program = null): string
    {
        $program = $program ?: self::program();

        return Cache::rememberForever('sol-pda:catmap:'.$program, fn () => Pda::find(['catmap'], $program)[0]);
    }

    /** collection address => kind, every instance (default first) */
    public static function collections(): array
    {
        $out = [];
        foreach (self::instances() as $cols) {
            $out += $cols;
        }

        return $out;
    }

    public static function kindOfCollection(?string $collection): ?string
    {
        return $collection !== null ? (self::collections()[$collection] ?? null) : null;
    }

    /** Collection of a kind in one instance (default instance when $program is null). */
    public static function collectionOf(string $kind, ?string $program = null): ?string
    {
        $c = array_search($kind, $program ? self::collectionsOf($program) : (array) config('solana_chain.collections'), true);

        return $c === false ? null : (string) $c;
    }

    public static function isAddress(?string $s): bool
    {
        return is_string($s) && preg_match('/^[1-9A-HJ-NP-Za-km-z]{32,44}$/', $s) === 1;
    }
}
