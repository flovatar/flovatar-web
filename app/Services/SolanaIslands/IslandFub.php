<?php

namespace App\Services\SolanaIslands;

use App\Models\SolFubDraft;
use App\Services\SolFub\SolChain;
use App\Support\SolFub;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * The FUB standing on a Solana island (island page /islands/{serial} of the Solana site host, docs/SOLANA-ISLANDS.md
 * §Island page). One FUB per island: the FUB account is the PDA ["fub", island asset] of the FUB program, and the
 * islands program records it in the island state (`fub`, set by the commit's attach CPI).
 *
 * Everything public comes from the chain: FubState (status, counters, creator, layers in z order, name) and the item
 * chunks ["fubitems", fub, u16 chunk] (price + art hash of every item). The creator's draft (sol_fub_drafts) only adds
 * the description and the studio draft id; the preview art is served by /fub-content/sol/compose.svg, which knows only
 * items of drafts on this server (no preview otherwise). Short cache like the belt manifest (15 s).
 */
class IslandFub
{
    public const TTL = 15;

    public const ITEMS_PER_CHUNK = 128;

    public const ITEMS_HEADER_LEN = 44;

    public const ITEM_RECORD_LEN = 68;

    public function __construct(private Rpc $rpc) {}

    /** @return array<string, mixed>|null public summary of the island's FUB (null = none, or FUB on Solana is off) */
    public function forIsland(array $island): ?array
    {
        if (! SolFub::active() || empty($island['asset'])) {
            return null;
        }
        $program = (string) config('solfub.program_id');
        if (! SolFub::isAddress($program)) {
            return null;
        }

        // wrapped: "no FUB here" (null) is cached too
        return Cache::remember('sol-islands:fub:'.$program.':'.$island['asset'].':'.($island['fub'] ?? '-'), self::TTL, fn () => ['v' => $this->read($island, $program)])['v'];
    }

    private function read(array $island, string $program): ?array
    {
        $address = ($island['fub'] ?? null) ?: self::fubAddress((string) $island['asset'], $program);
        $acc = $this->rpc->accounts([$address])[$address] ?? null;
        if (! $acc || ($acc['owner'] ?? '') !== $program) {
            return null;
        }
        try {
            $st = SolChain::decodeFub((string) $acc['data']) + self::decodeTail((string) $acc['data']);
        } catch (Throwable) {
            return null;
        }
        if ($st['island'] !== $island['asset'] || $st['suspended']) {
            return null;
        }
        $records = [];
        $chunks = (int) ceil(((int) $st['nextItem'] + 1) / self::ITEMS_PER_CHUNK);
        if ($chunks > 0) {
            $keys = array_map(fn ($c) => self::chunkAddress($address, $c, $program), range(0, min($chunks, 8) - 1));
            $accs = $this->rpc->accounts($keys);
            foreach ($keys as $k) {
                $a = $accs[$k] ?? null;
                if (! $a || ($a['owner'] ?? '') !== $program) {
                    break;
                }
                array_push($records, ...self::decodeChunk((string) $a['data']));
            }
        }

        return self::summary($address, $st, $records, self::draft($address));
    }

    /** FUB account of an island: PDA ["fub", island asset] of the FUB program (resources/js/solfub/client.mjs fubPda). */
    public static function fubAddress(string $islandAsset, string $program): string
    {
        return Pda::find(['fub', Decoder::b58decode($islandAsset)], $program)[0];
    }

    /** Item chunk c of a FUB: PDA ["fubitems", fub, u16 c] (client.mjs chunkPda). */
    public static function chunkAddress(string $fub, int $chunk, string $program): string
    {
        return Pda::find(['fubitems', Decoder::b58decode($fub), pack('v', $chunk)], $program)[0];
    }

    /**
     * FubState after the fixed header SolChain::decodeFub reads (client.mjs decodeFub): 16 layer slots of 25 bytes at
     * 306 (key[16], keyLen, kind 0 = unused / 1 = required / 2 = optional, z, count u16, maxSize u32), then name + license
     * (u32 length + UTF-8).
     *
     * @return array{layerList: list<array{slot: int, key: string, z: int, required: bool}>, chainName: string}
     */
    public static function decodeTail(string $d): array
    {
        $layers = [];
        $o = 306;
        if (strlen($d) < $o + 16 * 25 + 4) {
            return ['layerList' => [], 'chainName' => ''];
        }
        for ($slot = 0; $slot < 16; $slot++, $o += 25) {
            $kind = ord($d[$o + 17]);
            if ($kind !== 0) {
                $layers[] = ['slot' => $slot, 'key' => substr($d, $o, min(16, ord($d[$o + 16]))), 'z' => ord($d[$o + 18]), 'required' => $kind === 1];
            }
        }
        usort($layers, fn ($a, $b) => $a['z'] <=> $b['z']);
        $len = unpack('V', $d, $o)[1];
        $name = $len > 0 && $len <= 64 && strlen($d) >= $o + 4 + $len ? substr($d, $o + 4, $len) : '';

        return ['layerList' => $layers, 'chainName' => mb_check_encoding($name, 'UTF-8') ? $name : ''];
    }

    /** @return list<array{layer: int, state: int, sha256: string, price: int}> item records of one chunk account */
    public static function decodeChunk(string $d): array
    {
        if (strlen($d) < self::ITEMS_HEADER_LEN) {
            return [];
        }
        $n = unpack('v', $d, 42)[1];
        $out = [];
        for ($s = 0; $s < $n; $s++) {
            $o = self::ITEMS_HEADER_LEN + $s * self::ITEM_RECORD_LEN;
            if (strlen($d) < $o + self::ITEM_RECORD_LEN) {
                break;
            }
            $out[] = ['layer' => ord($d[$o]), 'state' => ord($d[$o + 1]), 'sha256' => bin2hex(substr($d, $o + 8, 32)), 'price' => unpack('P', $d, $o + 40)[1]];
        }

        return $out;
    }

    private static function draft(string $address): ?SolFubDraft
    {
        try {
            return SolFubDraft::where('fub_address', $address)->where('status', '!=', 'abandoned')->first();
        } catch (Throwable) {
            return null; // no FUB tables on this database: chain data only
        }
    }

    /**
     * @param  array<string, mixed>  $st  decoded FubState (SolChain::decodeFub + decodeTail)
     * @param  list<array{layer: int, state: int, sha256: string, price: int}>  $records
     * @return array<string, mixed>
     */
    public static function summary(string $address, array $st, array $records, ?SolFubDraft $draft): array
    {
        $published = in_array($st['status'], ['open', 'paused', 'closed'], true);
        // live items (client.mjs isLive): state 1, or state 0 once the FUB is published; removed items never count
        $live = array_values(array_filter($records, fn ($r) => $r['state'] === 1 || ($r['state'] === 0 && $st['status'] !== 'building')));
        $written = array_values(array_filter($records, fn ($r) => $r['state'] <= 1));
        $unit = 10 ** (int) config('solfub.dust_decimals', 8);
        $prices = array_map(fn ($r) => $r['price'] / $unit, $published ? $live : $written);
        // preview = the first item of every layer in z order, like a F.U.N.'s first combination
        $hashes = [];
        foreach ($st['layerList'] ?? [] as $l) {
            foreach ($written as $r) {
                if ($r['layer'] === $l['slot']) {
                    $hashes[] = $r['sha256'];
                    break;
                }
            }
        }
        $minted = (int) $st['minted'];
        $id = (int) $st['id'];
        $name = trim((string) ($st['chainName'] ?? '')) ?: ($draft ? (string) $draft->name : '') ?: 'FUB #'.$id;
        $fmt = fn ($p) => $p == floor($p) ? (int) $p : round($p, 2);

        return [
            'address' => $address, 'id' => $id, 'url' => '/fub/'.$id, 'name' => $name,
            'description' => $draft ? (string) $draft->description : '', 'status' => (string) $st['status'],
            'published' => $published, 'building' => $st['status'] === 'building', 'tier' => (string) $st['tier'],
            'minted' => $minted, 'maxSupply' => (int) $st['maxSupply'], 'creator' => (string) $st['creator'],
            'items' => count($written), 'layers' => (int) $st['layerCount'],
            'image' => $hashes && $draft ? '/fub-content/sol/compose.svg?h='.implode(',', array_slice($hashes, 0, 16)) : null,
            'priceFrom' => $prices ? $fmt(min($prices)) : null, 'priceTo' => $prices ? $fmt(max($prices)) : null,
            // the creator's draft (studio /builder/fub/{draft} is owner-only; the id alone opens nothing)
            'draftId' => $draft ? (int) $draft->id : null,
            // newest F.U.N.s first (serials are 1..minted)
            'funs' => $published && $minted > 0 ? array_map(fn ($n) => ['serial' => $n, 'url' => '/fub/'.$id.'/fun/'.$n], range($minted, max(1, $minted - 11))) : [],
        ];
    }
}
