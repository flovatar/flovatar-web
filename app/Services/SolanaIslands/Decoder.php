<?php

namespace App\Services\SolanaIslands;

use InvalidArgumentException;

/**
 * Byte decoders for the islands program accounts and Metaplex Core assets (layouts: flovatar-solana
 * docs/ISLANDS-SOLANA.md §2–§4, clients/islands decoders) + base58. Pure functions; every input is untrusted chain data:
 * lengths and discriminators are checked and a malformed account yields an exception (callers skip it).
 */
class Decoder
{
    public const RARITIES = ['common', 'epic', 'legendary'];
    public const LAYERS = ['sky', 'base', 'structure', 'fub', 'foreground', 'fx', 'display', 'reserved'];
    public const CAPACITY = [5, 25, 125];
    public const DISC_CONFIG = [54, 127, 167, 176, 29, 124, 74, 112];
    public const DISC_STATE = [39, 108, 78, 71, 169, 234, 32, 250];
    public const DISC_TEMPLATE = [134, 245, 214, 184, 50, 227, 89, 86];
    public const MPL_CORE = 'CoREENxT6tW1HoK8ypY1SxRMZTcVPm7R94rH4PZNhX7d';
    public const STATUS = ['valid', 'island-owner-changed', 'slot-invalid', 'type-not-allowed', 'not-owned', 'account-mismatch'];
    public const SLOT_KIND = ['P', 'S', 'caretaker'];

    private const B58 = '123456789ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz';

    // ------------------------------------------------------------------------------------------------ base58

    public static function b58encode(string $bin): string
    {
        $zeros = strspn($bin, "\0");
        $n = gmp_import($bin === '' ? "\0" : $bin, 1, GMP_MSW_FIRST | GMP_BIG_ENDIAN);
        $out = '';
        while (gmp_cmp($n, 0) > 0) {
            [$n, $r] = gmp_div_qr($n, 58);
            $out = self::B58[gmp_intval($r)].$out;
        }

        return str_repeat('1', $zeros).$out;
    }

    public static function b58decode(string $s): string
    {
        if ($s === '' || strspn($s, self::B58) !== strlen($s)) {
            throw new InvalidArgumentException('not base58');
        }
        $n = gmp_init(0);
        for ($i = 0; $i < strlen($s); $i++) {
            $n = gmp_add(gmp_mul($n, 58), strpos(self::B58, $s[$i]));
        }
        $bin = gmp_cmp($n, 0) > 0 ? gmp_export($n, 1, GMP_MSW_FIRST | GMP_BIG_ENDIAN) : '';

        return str_repeat("\0", strspn($s, '1')).$bin;
    }

    /** A Solana address = base58 of exactly 32 bytes. */
    public static function isAddress(?string $s): bool
    {
        if (! is_string($s) || ! preg_match('/^[1-9A-HJ-NP-Za-km-z]{32,44}$/', $s)) {
            return false;
        }
        try {
            return strlen(self::b58decode($s)) === 32;
        } catch (InvalidArgumentException) {
            return false;
        }
    }

    // ------------------------------------------------------------------------------------------------ reader

    private static function reader(string $d, int $o = 0): object
    {
        return new class($d, $o)
        {
            public function __construct(public string $d, public int $o) {}

            private function need(int $n): void
            {
                if ($this->o + $n > strlen($this->d)) {
                    throw new InvalidArgumentException('truncated account');
                }
            }

            public function u8(): int { $this->need(1); return ord($this->d[$this->o++]); }

            public function u16(): int { $this->need(2); $v = unpack('v', $this->d, $this->o)[1]; $this->o += 2; return $v; }

            public function u32(): int { $this->need(4); $v = unpack('V', $this->d, $this->o)[1]; $this->o += 4; return $v; }

            public function u64(): string { $this->need(8); $v = unpack('P', $this->d, $this->o)[1]; $this->o += 8; return sprintf('%u', $v); }

            public function key(): string { $this->need(32); $k = substr($this->d, $this->o, 32); $this->o += 32; return Decoder::b58encode($k); }

            public function bytes(int $n): string { $this->need($n); $b = substr($this->d, $this->o, $n); $this->o += $n; return $b; }

            public function str(int $max = 4096): string { $n = $this->u32(); if ($n > $max) { throw new InvalidArgumentException('string too long'); } return $this->bytes($n); }
        };
    }

    private static function disc(string $d, array $want): void
    {
        if (strlen($d) < 8 || array_values(unpack('C8', substr($d, 0, 8))) !== $want) {
            throw new InvalidArgumentException('wrong account type');
        }
    }

    /** Rarity bitmask -> ['common', ...] */
    public static function rarities(int $mask): array
    {
        return array_values(array_filter(self::RARITIES, fn ($r, $i) => $mask & (1 << $i), ARRAY_FILTER_USE_BOTH));
    }

    public static function layerNames(int $mask): array
    {
        return array_values(array_filter(self::LAYERS, fn ($l, $i) => $mask & (1 << $i), ARRAY_FILTER_USE_BOTH));
    }

    // ------------------------------------------------------------------------------------------------ program accounts

    public static function config(string $d): array
    {
        self::disc($d, self::DISC_CONFIG);
        $r = self::reader($d, 8);
        $c = ['version' => $r->u8()];
        $r->bytes(3); // bump, authority_bump, collection_bump
        $c['admin'] = $r->key();
        $c['paused'] = $r->u16();
        $c['vouchersLocked'] = (bool) $r->u8();
        $c['voucherCollection'] = $r->key();
        $c['flovatarProgram'] = $r->key();
        $c['deedTemplates'] = [(int) $r->u64(), (int) $r->u64(), (int) $r->u64()];
        $c['islandCollection'] = $r->key();
        $c['fubAuthority'] = $r->key();
        $c['fubBuilding'] = [$r->u32(), $r->u32(), $r->u32()];
        $c['totalSupply'] = $r->u32();
        $c['minted'] = [$r->u32(), $r->u32(), $r->u32()];
        $c['premiumSlots'] = [$r->u8(), $r->u8(), $r->u8()];
        $c['policies'] = [$r->u8(), $r->u8(), $r->u8()];
        $c['layerRequired'] = array_map(fn () => $r->u8(), range(0, 7));
        $c['layerAllowed'] = array_map(fn () => $r->u8(), range(0, 7));
        $c['sharedLayers'] = $r->u8();
        $c['mutableLayers'] = $r->u8();
        $c['tintRarities'] = $r->u8();
        $c['sceneBudget'] = [$r->u32(), $r->u32(), $r->u32()];
        $c['nameMax'] = $r->u8();
        $c['descriptionMax'] = $r->u16();
        $c['designationPrefix'] = $r->str(16);
        $c['uriBase'] = $r->str(200);
        $count = $r->u8();
        $rules = [];
        for ($i = 0; $i < 16; $i++) {
            $rule = ['list' => $r->u8(), 'allowed' => (bool) $r->u8(), 'collection' => $r->key()];
            if ($i < $count) {
                $rules[] = $rule;
            }
        }
        $c['rules'] = $rules;

        return $c;
    }

    public static function template(string $d): array
    {
        self::disc($d, self::DISC_TEMPLATE);
        if (strlen($d) < 89) {
            throw new InvalidArgumentException('truncated template');
        }
        $r = self::reader($d, 10);

        return [
            'id' => $r->u32(), 'layer' => self::LAYERS[$r->u8()] ?? 'reserved', 'rarity' => [...self::RARITIES, 'any'][$r->u8()] ?? 'any',
            'enabled' => (bool) $r->u8(), 'size' => $r->u32(), 'sha256' => bin2hex($r->bytes(32)), 'metaSha256' => bin2hex($r->bytes(32)),
            'usage' => $r->u32(),
        ];
    }

    /** IslandState, stable layout v1 (header 332 B + 37-byte resident records). */
    public static function islandState(string $d): array
    {
        self::disc($d, self::DISC_STATE);
        if (strlen($d) < 332) {
            throw new InvalidArgumentException('truncated island state');
        }
        $r = self::reader($d, 8);
        $s = ['version' => $r->u8(), 'asset' => $r->key()];
        $r->u8(); // bump
        $s['serial'] = $r->u32();
        $s['rarity'] = self::RARITIES[$r->u8()] ?? 'common';
        $s['deedRarity'] = self::RARITIES[$r->u8()] ?? 'common';
        $s['deedCount'] = $r->u8();
        $tintSet = (bool) $r->u8();
        $tint = $r->bytes(3);
        $s['tint'] = $tintSet ? '#'.bin2hex($tint) : null;
        $nameLen = min(32, $r->u8());
        $s['name'] = substr($r->bytes(32), 0, $nameLen);
        $layers = [];
        foreach (self::LAYERS as $name) {
            $id = $r->u32();
            if ($id && $name !== 'reserved') {
                $layers[$name] = $id;
            }
        }
        $s['layers'] = $layers;
        $r->bytes(32); // layer_sizes
        $ids = array_map(fn () => $r->u64(), range(0, 4));
        $s['deedIds'] = array_slice($ids, 0, max(0, min(5, $s['deedCount'])));
        $fub = $r->key();
        $s['fub'] = $fub === '11111111111111111111111111111111' ? null : $fub;
        $s['terraformedAt'] = (int) unpack('q', $r->bytes(8))[1];
        $s['descriptionHash'] = bin2hex($r->bytes(32));
        $s['residentsOwner'] = $r->key();
        $s['epoch'] = $r->u16();
        $r->bytes(32);
        $n = $r->u32();
        if (strlen($d) < 332 + 37 * $n) {
            throw new InvalidArgumentException('truncated residents');
        }
        $res = [];
        for ($i = 0; $i < $n; $i++) {
            $kind = $r->u8();
            $index = $r->u8();
            $res[] = ['slotKind' => $kind, 'slotIndex' => $index, 'slot' => ($kind === 2 ? 'caretaker' : (self::SLOT_KIND[$kind] ?? '?').$index),
                'assetKind' => $r->u8(), 'epoch' => $r->u16(), 'asset' => $r->key()];
        }
        $s['residents'] = $res;

        return $s;
    }

    // ------------------------------------------------------------------------------------------------ Metaplex Core

    /**
     * Core AssetV1: key 1 | owner | update authority (0 none, 1 address, 2 collection) [+32] | name | uri | Option<u64> seq;
     * then the plugin header/registry; the Attributes plugin (type 6) is read into ['key' => 'value'].
     * Returns null for anything that is not an AssetV1 (e.g. a burned 1-byte tombstone).
     */
    public static function coreAsset(string $d): ?array
    {
        if (strlen($d) < 34 || ord($d[0]) !== 1) {
            return null;
        }
        try {
            $r = self::reader($d, 1);
            $owner = $r->key();
            $tag = $r->u8();
            $group = $tag === 1 || $tag === 2 ? $r->key() : null;
            $name = $r->str(512);
            $uri = $r->str(1024);
            if ($r->u8() === 1) {
                $r->u64();
            }
            $attrs = [];
            if ($r->o < strlen($d) && ord($d[$r->o]) === 3) { // PluginHeaderV1
                $r->u8();
                $regOff = (int) $r->u64();
                $reg = self::reader($d, $regOff);
                if ($reg->u8() === 4) {
                    $count = $reg->u32();
                    for ($i = 0; $i < min($count, 32); $i++) {
                        $type = $reg->u8();
                        $auth = $reg->u8();
                        if ($auth === 3) {
                            $reg->bytes(32);
                        }
                        $off = (int) $reg->u64();
                        if ($type === 6) {
                            $p = self::reader($d, $off);
                            if ($p->u8() === 6) {
                                $n = $p->u32();
                                for ($j = 0; $j < min($n, 64); $j++) {
                                    $k = $p->str(256);
                                    $attrs[$k] = $p->str(512);
                                }
                            }
                        }
                    }
                }
            }
        } catch (InvalidArgumentException) {
            return null;
        }

        return ['owner' => $owner, 'group' => $group, 'groupKind' => $tag === 2 ? 'collection' : ($tag === 1 ? 'address' : null),
            'name' => $name, 'uri' => $uri, 'attributes' => $attrs];
    }

    // ------------------------------------------------------------------------------------------------ residents

    public static function slotValid(array $cfg, string $rarity, int $kind, int $index): bool
    {
        $r = array_search($rarity, self::RARITIES, true);
        $cap = self::CAPACITY[$r === false ? 0 : $r];
        $n = min((int) ($cfg['premiumSlots'][$r === false ? 0 : $r] ?? 0), $cap);

        return match ($kind) {
            0 => $index >= 1 && $index <= $n,
            1 => $index >= 1 && $index <= $cap - $n,
            2 => $index === 1,
            default => false,
        };
    }

    public static function typeAllowed(array $cfg, int $list, ?string $group): bool
    {
        if ($group) {
            foreach ($cfg['rules'] as $rule) {
                if ($rule['list'] === $list && $rule['collection'] === $group) {
                    return $rule['allowed'];
                }
            }
        }

        return ($cfg['policies'][$list] ?? 0) === 1;
    }

    /**
     * Port of the program's resident_status (= Flow checkResidents order). $info = decoded Core asset of the resident
     * (null = missing / burned); returns one of STATUS.
     */
    public static function residentStatus(array $cfg, array $state, string $islandOwner, array $res, ?array $info): string
    {
        if ($state['residentsOwner'] !== $islandOwner || $res['epoch'] !== $state['epoch']) {
            return 'island-owner-changed';
        }
        if (! self::slotValid($cfg, $state['rarity'], $res['slotKind'], $res['slotIndex'])) {
            return 'slot-invalid';
        }
        $list = $res['slotKind'] === 0 ? 0 : ($res['slotKind'] === 2 ? 2 : 1);
        if (! $info) {
            return 'not-owned';
        }
        if (! self::typeAllowed($cfg, $list, $info['groupKind'] === 'collection' ? $info['group'] : ($info['group'] ?? null))) {
            return 'type-not-allowed';
        }

        return $info['owner'] === $islandOwner ? 'valid' : 'not-owned';
    }
}
