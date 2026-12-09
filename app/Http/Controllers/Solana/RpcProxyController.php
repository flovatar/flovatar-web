<?php

namespace App\Http\Controllers\Solana;

use App\Chain\Solana\RpcProxy;
use App\Chain\Solana\SendRelay;
use App\Chain\Solana\SolanaRpc;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use InvalidArgumentException;
use Throwable;

/**
 * POST /sol/rpc on the Solana host(s): a JSON-RPC 2.0 endpoint a web3.js `Connection` can use directly (single or batch
 * requests, answers are the upstream's own JSON-RPC envelopes, byte for byte). Only RpcProxy's allowlist passes (method,
 * rebuilt params, transaction programs); everything goes to the server's keyed RPC (SolanaRpc: SOLANA_CHAIN_RPC_URL /
 * Helius), whose URL never reaches the browser, a response or a log line. No WebSocket: pages poll.
 *
 * Limits (config/solana_rpc_proxy.php): body size, batch size, throttle middleware per IP on the route (reads), and a
 * separate per-IP budget for sendTransaction. HTTP status: 200 with a JSON-RPC error for refusals; 413 / 400 for a body
 * that is too big / not JSON-RPC; 429 (web3.js backs off and retries) when a limit or the upstream says "too many";
 * 503 when the upstream can't be reached.
 */
class RpcProxyController extends Controller
{
    public function __invoke(Request $r)
    {
        $body = (string) $r->getContent();
        if (strlen($body) > (int) config('solana_rpc_proxy.max_body_bytes', 32768)) {
            return $this->json(self::error(null, -32600, 'request too large'), 413);
        }
        $req = json_decode($body, true, 32);
        if (! is_array($req) || $req === []) {
            return $this->json(self::error(null, -32700, 'parse error'), 400);
        }
        if (! array_is_list($req)) {
            [$out, $status] = $this->one($r, $req);

            return $this->json($out, $status);
        }
        $max = (int) config('solana_rpc_proxy.max_batch', 10);
        if (count($req) > $max) {
            return $this->json(self::error(null, -32600, 'at most '.$max.' requests per batch'), 400);
        }
        $parts = [];
        foreach ($req as $item) {
            $parts[] = $this->one($r, is_array($item) ? $item : [])[0];
        }

        return $this->json('['.implode(',', $parts).']', 200);
    }

    /** @return array{0: string, 1: int} [JSON envelope, HTTP status for a single request] */
    private function one(Request $r, array $call): array
    {
        $id = $call['id'] ?? null;
        if (! (is_int($id) || (is_string($id) && strlen($id) <= 64)) || ($call['jsonrpc'] ?? '2.0') !== '2.0' || ! is_string($call['method'] ?? null)) {
            return [self::error(is_int($id) || is_string($id) ? $id : null, -32600, 'invalid request'), 200];
        }
        $method = $call['method'];
        try {
            [$params, $timeout] = RpcProxy::params($method, $call['params'] ?? []);
        } catch (InvalidArgumentException $e) {
            $code = $e->getMessage() === 'method not allowed' ? -32601 : -32602;

            return [self::error($id, $code, $e->getMessage() === 'method not allowed' ? 'method not allowed: '.substr($method, 0, 64) : 'refused: '.$e->getMessage()), 200];
        }
        $sendSig = null;
        if (in_array($method, RpcProxy::SEND_METHODS, true)) {
            // re-broadcasts of a transaction already accepted here (slow-wallet flow, resources/js/sol-wallet/send.mjs)
            // don't eat the per-IP budget of new transactions; they have their own cap per signature
            $sendSig = SendRelay::signatureOf((string) base64_decode((string) ($params[0] ?? ''), true));
            $again = SendRelay::seen($sendSig);
            $key = $again ? 'sol-rpc-again:'.$sendSig : 'sol-rpc-send:'.sha1((string) $r->ip());
            $max = $again ? SendRelay::AGAIN_PER_MINUTE : (int) config('solana_rpc_proxy.sends_per_minute', 30);
            if (RateLimiter::tooManyAttempts($key, $max)) {
                return [self::error($id, -32429, 'too many transactions from this address: wait a minute'), 429];
            }
            RateLimiter::hit($key, 60);
        }
        try {
            $res = Http::timeout($timeout)->connectTimeout(6)->acceptJson()
                ->withBody(json_encode(['jsonrpc' => '2.0', 'id' => $id, 'method' => $method, 'params' => $params], JSON_UNESCAPED_SLASHES), 'application/json')
                ->post(SolanaRpc::resolveUrl());
        } catch (Throwable $e) {
            return [self::error($id, -32005, 'Solana RPC unavailable'), 503];
        }
        if ($res->status() === 429) {
            return [self::error($id, -32429, 'Solana RPC busy: try again'), 429];
        }
        $raw = trim((string) $res->body());
        $j = json_decode($raw);
        // a JSON-RPC envelope passes as is (some nodes send errors with a 4xx status); anything else = unavailable
        if (! is_object($j) || ! (($res->successful() && property_exists($j, 'result')) || property_exists($j, 'error'))) {
            return [self::error($id, -32005, 'Solana RPC unavailable'), 503];
        }
        if ($sendSig !== null && property_exists($j, 'result')) {
            SendRelay::remember($sendSig);
        }

        return [$raw, 200];
    }

    private static function error(int|string|null $id, int $code, string $message): string
    {
        return json_encode(['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]], JSON_UNESCAPED_SLASHES);
    }

    private function json(string $body, int $status): Response
    {
        return response($body, $status, ['Content-Type' => 'application/json', 'Cache-Control' => 'no-store']);
    }
}
