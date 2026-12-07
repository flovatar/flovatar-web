<?php

namespace App\Chain\Solana;

use App\Services\SolanaIslands\Decoder;
use App\Services\SolanaIslands\RpcError;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * Shared rules of the server relays that broadcast transactions the user's wallet signed (/sol/api/send,
 * /islands/api/send, /market/api/send, sendTransaction on POST /sol/rpc), docs/SOLANA-SITE.md §Sending.
 *
 * Slow wallets (Phantom can take a minute to show a transaction): the pages simulate BEFORE asking the wallet, then send
 * with skipPreflight and re-broadcast the same signed bytes every ~2 s until the transaction is confirmed or its
 * blockhash expired (resources/js/sol-wallet/send.mjs). So here:
 *   - sendTransaction runs with skipPreflight (page's choice, default true) + maxRetries; when a page asks for a
 *     preflight and the node can't simulate because it does not know the (fresh) blockhash yet, the transaction is sent
 *     again without preflight and the signature returned (that answer said nothing about the transaction itself);
 *   - a re-broadcast of a transaction this relay already accepted does not eat the per-IP budget of NEW transactions
 *     (it has its own per-signature cap), so a 60–90 s wait never ends in 429;
 *   - wallet guard instructions (Phantom's Lighthouse assertions) may sit next to ours: a helper program that never
 *     counts as the transaction's purpose (like ComputeBudget).
 */
class SendRelay
{
    /** Lighthouse: Phantom's transaction guard (assertions only; the tx fails if the asserted state changed). */
    public const LIGHTHOUSE = 'L2TExMFKdjpN9kozasaurPirfHy9P8sbXoAN1qA3S95';

    /** programs a wallet may add next to ours (never the purpose of a transaction) */
    public const WALLET_GUARDS = [self::LIGHTHOUSE];

    /** per-IP budget of NEW transactions per minute and route; re-broadcasts of an accepted one per signature */
    public const NEW_PER_MINUTE = 20;

    public const AGAIN_PER_MINUTE = 60;

    private const SEEN_TTL = 300;

    /** sendTransaction config: skipPreflight from the page (default true), maxRetries, base64 */
    public static function config(bool $skipPreflight = true): array
    {
        return ['encoding' => 'base64', 'skipPreflight' => $skipPreflight, 'preflightCommitment' => 'confirmed', 'maxRetries' => 5];
    }

    public static function skipPreflight(Request $r): bool
    {
        return $r->has('skipPreflight') ? $r->boolean('skipPreflight') : true;
    }

    /**
     * Broadcast with `$call(method, params)` (the controller's RPC client); returns the signature. A preflight that only
     * failed because the node doesn't know the blockhash ("Blockhash not found") is retried without preflight.
     */
    public static function send(callable $call, string $wire, bool $skipPreflight = true): string
    {
        $b64 = base64_encode($wire);
        try {
            $sig = (string) $call('sendTransaction', [$b64, self::config($skipPreflight)]);
        } catch (RpcError $e) {
            if ($skipPreflight || ! self::blockhashNotFound($e)) {
                throw $e;
            }
            $sig = (string) $call('sendTransaction', [$b64, self::config(true)]);
        }
        self::remember(self::signatureOf($wire));

        return $sig !== '' ? $sig : (string) self::signatureOf($wire);
    }

    public static function blockhashNotFound(\Throwable $e): bool
    {
        $data = $e instanceof RpcError ? json_encode($e->data) : '';

        return (bool) preg_match('/blockhash ?not ?found/i', $e->getMessage().' '.$data);
    }

    /** base58 of the first signature of wire bytes (the transaction id), null when malformed / unsigned */
    public static function signatureOf(string $wire): ?string
    {
        if (strlen($wire) < 65) {
            return null;
        }
        $n = ord($wire[0]);
        if ($n < 1 || $n > 0x7F) {
            return null;
        }
        $sig = substr($wire, 1, 64);
        if (strlen($sig) !== 64 || trim($sig, "\0") === '') {
            return null;
        }

        return Decoder::b58encode($sig);
    }

    public static function remember(?string $sig): void
    {
        if ($sig) {
            Cache::put('sol-send-seen:'.$sig, 1, self::SEEN_TTL);
        }
    }

    public static function seen(?string $sig): bool
    {
        return $sig !== null && Cache::has('sol-send-seen:'.$sig);
    }

    /** signature of the transaction in a relay request body ({tx} or {transaction}, base64) */
    public static function requestSignature(Request $r): ?string
    {
        $b64 = $r->input('tx', $r->input('transaction'));
        $wire = is_string($b64) && strlen($b64) <= 2200 ? base64_decode($b64, true) : false;

        return $wire === false ? null : self::signatureOf($wire);
    }

    /**
     * Named rate limiter `sol-send` of the relay routes: re-broadcasts of an accepted transaction have their own cap
     * per signature; everything else shares NEW_PER_MINUTE per IP and route.
     */
    public static function limit(Request $r): Limit
    {
        $sig = self::requestSignature($r);
        if (self::seen($sig)) {
            return Limit::perMinute(self::AGAIN_PER_MINUTE)->by('again:'.$sig);
        }

        return Limit::perMinute(self::NEW_PER_MINUTE)->by('new:'.$r->path().'|'.$r->ip());
    }
}
