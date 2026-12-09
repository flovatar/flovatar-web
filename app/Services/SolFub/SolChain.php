<?php

namespace App\Services\SolFub;

use App\Support\SolFub;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Server-side reads of the FUB program (JSON-RPC, read only): verifies what the browser reports after a wallet signed
 * (commit, publish, additions). Never signs or sends. Uses SOLANA_FUB_SERVER_RPC when set (never sent to the browser).
 */
class SolChain
{
    public const DEVNET_GENESIS = 'EtWTRABZaYq6iMfeYKouRu166VU2xqa1wcaWoxPkrZBG';

    public const MAINNET_GENESIS = '5eykt4UsFv8P8NJdTREpY1vzqKqZKvdpKuc147dw2N9d';

    public const STATUS = ['building', 'open', 'paused', 'closed'];

    public const TIERS = ['common', 'epic', 'legendary'];

    protected function url(): string
    {
        $u = (string) config('solfub.server_rpc');
        if ($u !== '') {
            return $u;
        }
        $u = (string) config('solfub.rpc');

        // SOLANA_FUB_RPC may be the browser proxy path (/sol/rpc): the server then uses the site's own RPC
        return preg_match('#^https?://#i', $u) ? $u : \App\Chain\Solana\SolanaRpc::resolveUrl();
    }

    /** @return mixed the JSON-RPC result */
    public function call(string $method, array $params = []): mixed
    {
        $r = Http::timeout(15)->acceptJson()->post($this->url(), ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params]);
        if (! $r->successful()) {
            throw new RuntimeException('Solana RPC unavailable ('.$r->status().')');
        }
        if ($r->json('error')) {
            throw new RuntimeException('Solana RPC error: '.substr((string) $r->json('error.message'), 0, 200));
        }

        return $r->json('result');
    }

    /** Refuses mainnet always, and anything but devnet on the devnet cluster. */
    public function assertCluster(): void
    {
        $g = Cache::remember('solfub.genesis.'.md5($this->url()), 3600, fn () => (string) $this->call('getGenesisHash'));
        if ($g === self::MAINNET_GENESIS) {
            throw new RuntimeException('Refusing to read mainnet');
        }
        if (config('solfub.cluster') === 'devnet' && $g !== self::DEVNET_GENESIS) {
            throw new RuntimeException('The configured RPC is not Solana devnet');
        }
    }

    /** @return array{owner: string, data: string}|null raw account (data = binary) */
    public function account(string $address): ?array
    {
        $this->assertCluster();
        $v = $this->call('getAccountInfo', [$address, ['encoding' => 'base64', 'commitment' => 'confirmed']]);
        $value = is_array($v) ? ($v['value'] ?? null) : null;
        if (! $value) {
            return null;
        }

        return ['owner' => (string) $value['owner'], 'data' => (string) base64_decode((string) ($value['data'][0] ?? ''))];
    }

    /** Anchor discriminator */
    public static function disc(string $account): string
    {
        return substr(hash('sha256', 'account:'.$account, true), 0, 8);
    }

    /**
     * FubState fixed header + counters (programs/fub state.rs; offsets never move).
     *
     * @return array<string, mixed>|null
     */
    public function fub(string $address): ?array
    {
        if (! SolFub::isAddress($address)) {
            return null;
        }
        $a = $this->account($address);
        if (! $a) {
            return null;
        }
        if ($a['owner'] !== (string) config('solfub.program_id')) {
            throw new RuntimeException('That account is not a FUB of this program');
        }

        return self::decodeFub($a['data']);
    }

    /** @return array<string, mixed> */
    public static function decodeFub(string $d): array
    {
        if (strlen($d) < 258 || substr($d, 0, 8) !== self::disc('FubState')) {
            throw new RuntimeException('Not a FubState account');
        }
        $u8 = fn (int $o) => ord($d[$o]);
        $u16 = fn (int $o) => unpack('v', $d, $o)[1];
        $u32 = fn (int $o) => unpack('V', $d, $o)[1];
        $key = fn (int $o) => SolFub::b58encode(substr($d, $o, 32));

        return [
            'version' => $u8(8), 'status' => self::STATUS[$u8(11)] ?? 'unknown', 'suspended' => $u8(12) === 1, 'tier' => self::TIERS[$u8(13)] ?? 'common',
            'unique' => $u8(14) === 1, 'layerCount' => $u8(15), 'id' => unpack('P', $d, 16)[1], 'island' => $key(24), 'creator' => $key(56), 'payout' => $key(88),
            'slots' => $u32(120), 'mintCap' => $u32(124), 'maxSupply' => $u32(128), 'minted' => $u32(132), 'vouchers' => $u8(136),
            'royaltyBps' => $u16(140), 'items' => $u32(144), 'nextItem' => $u32(148), 'staged' => $u16(156),
            'manifest' => bin2hex(substr($d, 162, 32)), 'pending' => bin2hex(substr($d, 194, 32)), 'tosHash' => bin2hex(substr($d, 226, 32)),
        ];
    }
}
