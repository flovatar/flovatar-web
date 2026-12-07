<?php

namespace App\Support;

use App\Chain\Solana\Addresses;
use App\Chain\Solana\SolanaRpc;
use App\Services\SolanaIslands\Decoder;
use App\Services\SolanaIslands\Pda;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Packs on the Solana host (config/solana_packs.php, docs/SOLANA-SITE.md §Packs):
 *  - owned(address): the sealed packs a wallet holds (read model, kind `pack`);
 *  - openData(id): salt + contents for `open_pack`, from the Portal service, checked against the pack's on-chain
 *    `contents` commitment before the page builds a transaction with it;
 *  - sales(): the builders program's pack sales (PDA ["psale", id u32 LE]: price in SOL or ĐUST, paused, reservation
 *    key, sold) and the packs each one holds (Core assets owned by the sale PDA, read with getProgramAccounts).
 */
class SolanaPacks
{
    public const SALE_DISCRIMINATOR = [108, 50, 207, 252, 223, 186, 86, 249];

    public const MPL_CORE = 'CoREENxT6tW1HoK8ypY1SxRMZTcVPm7R94rH4PZNhX7d';

    public static function enabled(): bool
    {
        return (bool) config('solana_packs.enabled') && class_exists(\App\Chain\Solana\SolSite::class) && \App\Chain\Solana\SolSite::enabled();
    }

    public static function image(string $type, string $name = ''): string
    {
        $s = strtolower($type.' '.$name);
        $img = (array) config('solana_packs.images');
        foreach (['deluxe', 'terrakit', 'dust', 'flobit', 'standard'] as $k) {
            if (str_contains($s, $k)) {
                return $img[$k];
            }
        }

        return $img['standard'];
    }

    /** @return list<array{flow_id: string, address: string, name: string, type: string, series: string, items: int, contents: string, image: string}> */
    public static function owned(string $address): array
    {
        try {
            $rows = DB::table('sol_assets')->where('kind', 'pack')->where('owner', $address)->where('burnt', false)
                ->orderBy('flow_id')->limit(500)->get(['address', 'flow_id', 'name', 'attrs']);
        } catch (Throwable) {
            return [];
        }
        $out = [];
        foreach ($rows as $r) {
            $a = is_array($r->attrs) ? $r->attrs : (json_decode((string) $r->attrs, true) ?: []);
            $type = (string) ($a['type'] ?? '');
            $out[] = ['flow_id' => (string) $r->flow_id, 'address' => (string) $r->address, 'name' => (string) ($r->name ?: 'Pack #'.$r->flow_id),
                'type' => $type, 'series' => (string) ($a['series'] ?? ''), 'items' => (int) ($a['items'] ?? 0),
                'contents' => strtolower((string) ($a['contents'] ?? '')), 'image' => self::image($type, (string) $r->name)];
        }

        return $out;
    }

    /** sha256(salt[32] · n u8 · (flow_id u64 LE · template_id u64 LE) × n), hex */
    public static function commitment(string $saltHex, array $items): string
    {
        $buf = hex2bin($saltHex).chr(count($items));
        foreach ($items as $i) {
            $buf .= Addresses::u64($i['flow_id']).Addresses::u64($i['template_id']);
        }

        return hash('sha256', $buf);
    }

    /**
     * Salt + contents of a pack for open_pack. Errors: not_found (no such live pack on Solana), unavailable (Portal
     * service), unknown (the service has no contents for it), mismatch (contents do not match the on-chain commitment).
     *
     * @return array{ok: bool, error?: string, pack_id?: string, salt?: string, items?: list<array{flow_id: string, template_id: string}>, owner?: string}
     */
    public static function openData(string $id): array
    {
        $row = DB::table('sol_assets')->where('kind', 'pack')->where('flow_id', $id)->where('burnt', false)->first(['owner', 'attrs']);
        if (! $row) {
            return ['ok' => false, 'error' => 'not_found'];
        }
        $attrs = is_array($row->attrs) ? $row->attrs : (json_decode((string) $row->attrs, true) ?: []);
        $want = strtolower((string) ($attrs['contents'] ?? ''));
        $api = (string) config('solana_packs.portal_api');
        $data = Cache::remember('sol-pack-open:'.$id, 600, function () use ($api, $id) {
            try {
                $res = Http::timeout(8)->connectTimeout(4)->acceptJson()->get($api.'/pack/'.$id);
            } catch (Throwable) {
                return null;
            }
            if ($res->status() === 404) {
                return ['unknown' => true];
            }

            return $res->successful() && is_array($res->json()) ? $res->json() : null;
        });
        if ($data === null) {
            Cache::forget('sol-pack-open:'.$id);

            return ['ok' => false, 'error' => 'unavailable'];
        }
        if (! empty($data['unknown'])) {
            Cache::forget('sol-pack-open:'.$id);

            return ['ok' => false, 'error' => 'unknown'];
        }
        $salt = strtolower((string) ($data['salt'] ?? ''));
        $items = [];
        foreach ((array) ($data['items'] ?? []) as $i) {
            $f = (string) ($i['flowId'] ?? ($i['flow_id'] ?? ''));
            $t = (string) ($i['templateId'] ?? ($i['template_id'] ?? ''));
            if (! preg_match('/^\d{1,20}$/', $f) || ! preg_match('/^\d{1,20}$/', $t)) {
                return ['ok' => false, 'error' => 'unknown'];
            }
            $items[] = ['flow_id' => $f, 'template_id' => $t];
        }
        if (! preg_match('/^[0-9a-f]{64}$/', $salt) || ! $items || count($items) > 10) {
            return ['ok' => false, 'error' => 'unknown'];
        }
        if ($want === '' || ! hash_equals($want, self::commitment($salt, $items))) {
            return ['ok' => false, 'error' => 'mismatch'];
        }

        return ['ok' => true, 'pack_id' => $id, 'salt' => $salt, 'items' => $items, 'owner' => (string) $row->owner];
    }

    // ------------------------------------------------------------------ pack sales (builders program)

    public static function salePda(int $saleId, ?string $program = null): string
    {
        $program ??= (string) config('solana_packs.builders_program');

        return Cache::rememberForever('sol-pda:psale:'.$program.':'.$saleId, fn () => Pda::find(['psale', pack('V', $saleId)], $program)[0]);
    }

    /** PackSale account bytes → fields (null when not a PackSale). `epoch` = null for the v1 layout (66 B, no epoch). */
    public static function parseSale(string $d): ?array
    {
        if (strlen($d) < 66 || array_values(unpack('C8', substr($d, 0, 8))) !== self::SALE_DISCRIMINATOR) {
            return null;
        }
        $u64 = fn (int $o) => gmp_strval(gmp_import(strrev(substr($d, $o, 8)), 1, GMP_MSW_FIRST | GMP_BIG_ENDIAN));
        $signer = substr($d, 30, 32);
        $reserved = $signer !== str_repeat("\0", 32);

        return ['sale_id' => unpack('V', substr($d, 8, 4))[1], 'paused' => ord($d[13]) === 1, 'price_lamports' => $u64(14), 'price_dust' => $u64(22),
            'reservation' => $reserved, 'signer' => $reserved ? Decoder::b58encode($signer) : null, 'sold' => unpack('V', substr($d, 62, 4))[1],
            // spec v1.2 (review L-5): sale epoch u32 after `sold`, part of the reservation message
            'epoch' => strlen($d) >= 70 ? unpack('V', substr($d, 66, 4))[1] : null];
    }

    /**
     * Sales of the builders program with their packs (cached 20 s). Empty when the program is not on the cluster.
     *
     * @return array{sales: list<array>, treasury: ?string, dust_mint: ?string, program: string}
     */
    public static function sales(): array
    {
        $program = (string) config('solana_packs.builders_program');
        $ids = (array) config('solana_packs.sales');

        return Cache::remember('sol-pack-sales:'.$program.':'.implode(',', $ids), 20, function () use ($program, $ids) {
            $out = ['sales' => [], 'treasury' => null, 'dust_mint' => null, 'program' => $program];
            if (! $ids || ! Addresses::isAddress($program)) {
                return $out;
            }
            try {
                $rpc = SolanaRpc::make();
                $config = Pda::find(['config'], $program)[0];
                $pdas = array_map(fn ($id) => self::salePda((int) $id, $program), $ids);
                $acc = $rpc->accounts(array_merge([$config], $pdas));
                $cfg = $acc[$config]['data'] ?? '';
                if (strlen($cfg) >= 136) {
                    $out['treasury'] = Decoder::b58encode(substr($cfg, 72, 32));
                    $out['dust_mint'] = Decoder::b58encode(substr($cfg, 104, 32));
                }
                foreach ($ids as $i => $id) {
                    $a = $acc[$pdas[$i]] ?? null;
                    $sale = $a && $a['owner'] === $program ? self::parseSale($a['data']) : null;
                    if (! $sale) {
                        continue;
                    }
                    $out['sales'][] = $sale + ['address' => $pdas[$i], 'packs' => self::packsHeldBy($rpc, $pdas[$i], $program),
                        // a reserved sale can be bought here only when this site holds its reservation key
                        'reservable' => $sale['reservation'] && PackReservation::publicKey() === $sale['signer']];
                }
            } catch (Throwable) {
                // RPC down / program absent: no sale shown
            }

            return $out;
        });
    }

    /** Core assets owned by $holder (AssetV1: key 1, owner at byte 1) that are pack PDAs ["asset", 5, id] of $program. */
    public static function packsHeldBy(SolanaRpc $rpc, string $holder, string $program): array
    {
        $packs = [];
        foreach ($rpc->programAccounts(self::MPL_CORE, [['memcmp' => ['offset' => 0, 'bytes' => '2']], ['memcmp' => ['offset' => 1, 'bytes' => $holder]]]) as $address => $data) {
            $core = Decoder::coreAsset($data);
            if (! $core) {
                continue;
            }
            $id = (string) ($core['attributes']['flow_id'] ?? '');
            if (! preg_match('/^\d{1,20}$/', $id) && preg_match('/#(\d{1,20})/', (string) $core['name'], $m)) {
                $id = $m[1];
            }
            if (! preg_match('/^\d{1,20}$/', $id) || Pda::find(['asset', chr(5), Addresses::u64($id)], $program)[0] !== $address) {
                continue;
            }
            $type = (string) ($core['attributes']['type'] ?? '');
            $packs[] = ['flow_id' => $id, 'address' => $address, 'name' => (string) $core['name'], 'type' => $type,
                'items' => (int) ($core['attributes']['items'] ?? 0), 'image' => self::image($type, (string) $core['name'])];
        }
        usort($packs, fn ($a, $b) => strcmp(str_pad($a['flow_id'], 20, '0', STR_PAD_LEFT), str_pad($b['flow_id'], 20, '0', STR_PAD_LEFT)));

        return array_slice($packs, 0, 200);
    }
}
