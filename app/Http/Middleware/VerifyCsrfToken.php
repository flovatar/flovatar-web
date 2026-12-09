<?php

namespace App\Http\Middleware;

use App\Support\PublicCache;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken as Middleware;

class VerifyCsrfToken extends Middleware
{
    /**
     * The URIs that should be excluded from CSRF verification.
     * The read-only search endpoints (PublicCache::READONLY_POST_PATHS) change nothing,
     * so they need no token and anonymous visitors can use them without a session.
     *
     * @var array
     */
    protected $except = [
        '/graffle',
        'search',
        'showroom/search',
        'showroom/flobot/search',
        'showroom/dust-collectible/search',
        'transactions/search',
        'builder/search',
        'flobot/builder/search',
        // islands: re-read an island from the chain (no user state; the front end treats /api/* as CSRF-exempt)
        'api/islands/*/refresh',
        // Asteroid Islands on Solana: read-only RPC proxy + broadcast of an already signed islands transaction (no session
        // state; the signature is the authorisation; App\Services\SolanaIslands\TxGuard)
        'islands/api/rpc',
        'islands/api/send',
        // Solana data pages (routes/solana-site.php): read-only RPC proxy, broadcast of an already signed flovatar /
        // mpl-core transaction (App\Chain\Solana\TxGuard), Helius webhook (authHeader secret)
        'sol/api/rpc',
        'sol/api/send',
        'sol/api/webhook',
        // wallet page of the Solana host (routes/solana-wallet.php): simulate / broadcast an already signed SOL / ĐUST
        // transfer (App\Chain\Solana\WalletSendGuard; the signature is the authorisation) and the devnet test-SOL faucet
        // (session-bound: only the signed-in wallet's own address; nothing of value on a test cluster)
        'sol/api/wallet/simulate',
        'sol/api/wallet/send',
        'sol/api/faucet',
        // browser JSON-RPC proxy of the Solana host (App\Chain\Solana\RpcProxy allowlist; the route also skips the web
        // group's session/CSRF middleware)
        'sol/rpc',
        // Solana market (read-only RPC allowlist + guarded broadcast of a signed TCMP transaction; no session state)
        'market/api/rpc',
        'market/api/send',
    ];

    /**
     * Stateless requests (anonymous public pages) must not set the XSRF-TOKEN cookie:
     * the front end fetches a token from /csrf-token before its first state-changing request.
     */
    protected function addCookieToResponse($request, $response)
    {
        if (PublicCache::isStateless($request)) {
            return $response;
        }

        return parent::addCookieToResponse($request, $response);
    }
}
