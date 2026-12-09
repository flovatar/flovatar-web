<?php

namespace App\Services\SolanaMarket;

use App\Services\SolanaIslands\Decoder;
use InvalidArgumentException;

/**
 * Byte decoders for the market (every input is untrusted chain data: lengths and discriminators are checked, a malformed
 * account yields null / an exception that callers skip):
 *  - Metaplex Core AssetV1 / CollectionV1 with the Royalties (type 0) and Attributes (type 6) plugins;
 *  - Tensor Marketplace ListState (compact Borsh options) and the TcompEvent of its noop CPI (Maker / Taker);
 *  - the TCMP instruction discriminators (list / edit / delist / buy).
 * Layouts: flovatar-solana packages/dust-market (src/core.ts, src/market.ts), mirrored in resources/js/sol-market/tcmp.mjs.
 */
class MarketDecoder
{
    public const TCMP = 'TCMPhJdwDryooaGtiocG1u3xcYbRpiJzb283XfCZsDp';
    public const MPL_CORE = 'CoREENxT6tW1HoK8ypY1SxRMZTcVPm7R94rH4PZNhX7d';
    public const LIST_STATE = "\x4e\xf2\x59\x8a\xa1\xdd\xb0\x4b";
    public const NOOP = "\x6a\xa2\x0a\xe2\x84\x44\xdf\x15";
    public const IX = [
        "\xad\x4c\xa7\x7d\x76\x47\x01\x99" => 'list',
        "\x0f\xb7\x21\x56\x57\x1c\x97\x91" => 'edit',
        "\x38\x18\xe7\x02\xe3\x13\x0e\x44" => 'delist',
        "\xa9\xe3\x57\xff\x4c\x56\xff\x19" => 'buy',
        "\xea\x1c\x25\x7a\x72\xef\xe9\xd0" => 'buy',
    ];

    private static function r(string $d, int $o = 0): object
    {
        return new class($d, $o)
        {
            public function __construct(public string $d, public int $o) {}

            public function need(int $n): void
            {
                if ($this->o + $n > strlen($this->d)) {
                    throw new InvalidArgumentException('truncated');
                }
            }

            public function u8(): int { $this->need(1); return ord($this->d[$this->o++]); }

            public function u16(): int { $this->need(2); $v = unpack('v', $this->d, $this->o)[1]; $this->o += 2; return $v; }

            public function u32(): int { $this->need(4); $v = unpack('V', $this->d, $this->o)[1]; $this->o += 4; return $v; }

            public function u64(): string { $this->need(8); $v = unpack('P', $this->d, $this->o)[1]; $this->o += 8; return sprintf('%u', $v); }

            public function i64(): int { $this->need(8); $v = unpack('q', $this->d, $this->o)[1]; $this->o += 8; return $v; }

            public function key(): string { $this->need(32); $k = substr($this->d, $this->o, 32); $this->o += 32; return Decoder::b58encode($k); }

            public function optKey(): ?string { return $this->u8() === 1 ? $this->key() : null; }

            public function str(int $max = 4096): string { $n = $this->u32(); if ($n > $max) { throw new InvalidArgumentException('string too long'); } $this->need($n); $s = substr($this->d, $this->o, $n); $this->o += $n; return $s; }
        };
    }

    /** Royalties + Attributes from the plugin registry that starts at the reader's offset (if any). */
    private static function plugins(string $d, object $r): array
    {
        $out = ['royalties' => null, 'attributes' => []];
        if ($r->o >= strlen($d) || ord($d[$r->o]) !== 3) {
            return $out;
        }
        $r->u8();
        $reg = self::r($d, (int) $r->u64());
        if ($reg->u8() !== 4) {
            return $out;
        }
        $count = $reg->u32();
        for ($i = 0; $i < min($count, 32); $i++) {
            $type = $reg->u8();
            if ($reg->u8() === 3) {
                $reg->key();
            }
            $p = self::r($d, (int) $reg->u64());
            $tag = $p->u8();
            if ($type === 0 && $tag === 0) {
                $bps = $p->u16();
                $n = $p->u32();
                $creators = [];
                for ($j = 0; $j < min($n, 5); $j++) {
                    $creators[] = ['address' => $p->key(), 'percentage' => $p->u8()];
                }
                $rs = $p->u8();
                $out['royalties'] = ['basisPoints' => $bps, 'creators' => $creators, 'ruleSet' => $rs === 1 ? 'allow' : ($rs === 2 ? 'deny' : 'none')];
            } elseif ($type === 6 && $tag === 6) {
                $n = $p->u32();
                for ($j = 0; $j < min($n, 64); $j++) {
                    $k = $p->str(256);
                    $out['attributes'][$k] = $p->str(512);
                }
            }
        }

        return $out;
    }

    /** AssetV1 (key 1) or CollectionV1 (key 5); null otherwise (burned tombstone, other account). */
    public static function core(string $d): ?array
    {
        try {
            if (strlen($d) > 34 && ord($d[0]) === 1) {
                $r = self::r($d, 1);
                $owner = $r->key();
                $t = $r->u8();
                $ua = $t === 1 || $t === 2 ? $r->key() : null;
                $name = $r->str(512);
                $uri = $r->str(1024);
                if ($r->u8() === 1) {
                    $r->u64();
                }

                return ['kind' => 'asset', 'owner' => $owner, 'collection' => $t === 2 ? $ua : null, 'name' => $name, 'uri' => $uri] + self::plugins($d, $r);
            }
            if (strlen($d) > 33 && ord($d[0]) === 5) {
                $r = self::r($d, 1);
                $ua = $r->key();
                $name = $r->str(512);
                $uri = $r->str(1024);
                $r->u32();
                $r->u32();

                return ['kind' => 'collection', 'updateAuthority' => $ua, 'name' => $name, 'uri' => $uri] + self::plugins($d, $r);
            }
        } catch (InvalidArgumentException) {
            return null;
        }

        return null;
    }

    /** Tensor's rule: the asset's Royalties plugin, else the collection's. */
    public static function royalties(array $asset, ?array $collection): array
    {
        return $asset['royalties'] ?? ($collection['royalties'] ?? null) ?? ['basisPoints' => 0, 'creators' => [], 'ruleSet' => 'none'];
    }

    public static function listState(string $address, string $d): ?array
    {
        if (strlen($d) < 120 || substr($d, 0, 8) !== self::LIST_STATE) {
            return null;
        }
        try {
            $r = self::r($d, 8);
            $version = $r->u8();
            $r->u8();
            $owner = $r->key();
            $asset = $r->key();
            $amount = $r->u64();
            $currency = $r->optKey();
            $expiry = $r->i64();
            $privateTaker = $r->optKey();
            $makerBroker = $r->optKey();
            $rent = $r->key();
            $cosigner = $r->key();
        } catch (InvalidArgumentException) {
            return null;
        }
        $zero = '11111111111111111111111111111111';

        return ['listState' => $address, 'version' => $version, 'owner' => $owner, 'asset' => $asset, 'amount' => $amount, 'currency' => $currency,
            'expiry' => $expiry, 'privateTaker' => $privateTaker, 'makerBroker' => $makerBroker,
            'rentPayer' => $rent === $zero ? null : $rent, 'cosigner' => $cosigner === $zero ? null : $cosigner];
    }

    /** tcomp_noop instruction data -> ['type' => 'maker'|'taker', ...] or null. */
    public static function event(string $data): ?array
    {
        if (strlen($data) < 9 || substr($data, 0, 8) !== self::NOOP) {
            return null;
        }
        try {
            $r = self::r($data, 8);
            $tag = $r->u8();
            $who = $r->key();
            $r->optKey(); // bid id
            $r->u8(); // target
            $targetId = $r->key();
            if ($r->u8() === 1) {
                $r->u8(); // field
            }
            $r->optKey(); // field id
            $amount = $r->u64();
            $r->u32(); // quantity
            if ($tag === 1) {
                $fees = ['protocol' => $r->u64(), 'takerBroker' => $r->u64(), 'makerBroker' => $r->u64(), 'creator' => $r->u64()];
                $currency = $r->optKey();
                $asset = $r->optKey();

                return ['type' => 'taker', 'who' => $who, 'asset' => $asset ?? $targetId, 'amount' => $amount, 'currency' => $currency, 'fees' => $fees];
            }
            if ($tag === 0) {
                $currency = $r->optKey();
                $expiry = $r->i64();
                $r->optKey(); // private taker
                $asset = $r->optKey();

                return ['type' => 'maker', 'who' => $who, 'asset' => $asset ?? $targetId, 'amount' => $amount, 'currency' => $currency, 'expiry' => $expiry];
            }
        } catch (InvalidArgumentException) {
            return null;
        }

        return null;
    }
}
