<?php

namespace App\Services\SolanaIslands;

use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Server-side Solana JSON-RPC (keyed provider from SOLANA_ISLANDS_RPC_URL; the URL never reaches the browser or a log
 * line: errors are reported without it).
 */
class Rpc
{
    public function __construct(private ?string $url = null)
    {
        $this->url = $url ?: (string) config('solana_islands.rpc_url');
    }

    public function configured(): bool
    {
        return $this->url !== '';
    }

    /** @return mixed the `result` field */
    public function call(string $method, array $params = [], int $timeout = 20)
    {
        if (! $this->configured()) {
            throw new RuntimeException('Solana RPC not configured');
        }
        try {
            $res = Http::timeout($timeout)->connectTimeout(6)->acceptJson()->asJson()
                ->post($this->url, ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params]);
        } catch (\Throwable $e) {
            throw new RuntimeException('Solana RPC unreachable ('.$method.')');
        }
        $j = $res->json();
        if (! $res->successful() || ! is_array($j)) {
            throw new RuntimeException('Solana RPC answered '.$res->status().' ('.$method.')');
        }
        if (isset($j['error'])) {
            $e = new RpcError((string) ($j['error']['message'] ?? 'RPC error'));
            $e->data = $j['error']['data'] ?? null;
            $e->rpcCode = (int) ($j['error']['code'] ?? 0);
            throw $e;
        }

        return $j['result'] ?? null;
    }

    /** getProgramAccounts (base64) -> [pubkey => raw bytes] */
    public function programAccounts(string $program, array $filters): array
    {
        $out = [];
        foreach ((array) $this->call('getProgramAccounts', [$program, ['encoding' => 'base64', 'commitment' => 'confirmed', 'filters' => $filters]], 30) as $a) {
            $out[$a['pubkey']] = base64_decode((string) ($a['account']['data'][0] ?? ''));
        }

        return $out;
    }

    /** getMultipleAccounts in chunks of 100 -> [pubkey => ['owner' => .., 'data' => raw, 'lamports' => ..] | null] */
    public function accounts(array $keys): array
    {
        $out = [];
        foreach (array_chunk(array_values(array_unique($keys)), 100) as $chunk) {
            $res = $this->call('getMultipleAccounts', [$chunk, ['encoding' => 'base64', 'commitment' => 'confirmed']]);
            foreach ($chunk as $i => $k) {
                $v = $res['value'][$i] ?? null;
                $out[$k] = $v ? ['owner' => $v['owner'], 'lamports' => (int) $v['lamports'], 'data' => base64_decode((string) ($v['data'][0] ?? ''))] : null;
            }
        }

        return $out;
    }
}
