<?php

namespace App\Http\Controllers;

use App\Chain\Solana\SendRelay;
use App\Services\SolanaIslands\Decoder;
use App\Services\SolanaIslands\Rpc;
use App\Services\SolanaIslands\RpcError;
use App\Services\SolanaIslands\TxGuard;
use App\Services\SolanaMarket\Market;
use App\Services\SolanaMarket\MarketDecoder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;
use Throwable;

/**
 * Flovatar market on Solana (config/solana_market.php, docs/SOLANA-MARKET.md): pages /market, /market/item/{asset},
 * /market/me, /market/activity, /get-dust and the JSON API under /market/api. Trading runs on Tensor's Marketplace
 * program; transactions are built in the browser (resources/js/sol-market/tcmp.mjs) and signed by the holder's wallet.
 */
class SolanaMarketController extends Controller
{
    private Market $market;

    private Rpc $rpc;

    public function __construct()
    {
        $url = (string) config('solana_market.rpc_url');
        // empty = the Solana site's RPC (config/solana_chain.php: SOLANA_CHAIN_RPC_URL or the Helius key file)
        $this->rpc = new Rpc($url !== '' ? $url : \App\Chain\Solana\SolanaRpc::resolveUrl());
        $this->market = new Market($this->rpc);
    }

    // ------------------------------------------------------------------------------------------------ pages

    public function index()
    {
        return $this->page('sol-market.index', ['page' => 'market']);
    }

    public function item(string $asset)
    {
        abort_unless(Decoder::isAddress($asset), 404);

        return $this->page('sol-market.item', ['page' => 'item', 'asset' => $asset]);
    }

    public function me()
    {
        return $this->page('sol-market.me', ['page' => 'me']);
    }

    public function activityPage()
    {
        return $this->page('sol-market.activity', ['page' => 'activity']);
    }

    public function getDust()
    {
        return $this->page('sol-market.get-dust', ['page' => 'get-dust', 'jupiter' => (bool) config('solana_market.jupiter') && config('solana_market.cluster') === 'mainnet-beta']);
    }

    private function page(string $view, array $boot)
    {
        $cluster = (string) config('solana_market.cluster');

        return response()->view($view, ['boot' => $boot + [
            'api' => '/market/api',
            'cluster' => $cluster,
            'program' => MarketDecoder::TCMP,
            'dustMint' => (string) config('solana_market.dust.mint'),
            'treasury' => (string) config('solana_market.treasury'),
            'trading' => (bool) config('solana_market.trading'),
            'artHost' => (string) config('solana_market.art_host'),
            'explorer' => 'https://explorer.solana.com',
            'explorerSuffix' => $cluster === 'mainnet-beta' ? '' : '?cluster='.$cluster,
            'tensor' => $cluster === 'mainnet-beta' ? 'https://www.tensor.trade/item/' : null,
            'magicEden' => $cluster === 'mainnet-beta' ? 'https://magiceden.io/item-details/' : null,
            'portalUrl' => \App\Support\Chain::isSolana() ? '/portal' : '/',
            'itemPages' => \App\Chain\Solana\SolSite::enabled(),
            'testnet' => $cluster !== 'mainnet-beta',
        ]])->header('X-Robots-Tag', $cluster !== 'mainnet-beta' ? 'noindex, nofollow' : 'all');
    }

    // ------------------------------------------------------------------------------------------------ JSON API

    private function guarded(callable $f, int $maxAge = 10)
    {
        try {
            return response()->json($f())->header('Cache-Control', $maxAge ? 'public, max-age='.$maxAge : 'no-store');
        } catch (InvalidArgumentException $e) {
            return response()->json(['error' => $e->getMessage()], 404)->header('Cache-Control', 'no-store');
        } catch (Throwable $e) {
            report($e);

            return response()->json(['error' => 'chain-unavailable'], 503)->header('Cache-Control', 'no-store');
        }
    }

    public function apiConfig()
    {
        return $this->guarded(fn () => $this->market->pageConfig(), 60);
    }

    public function apiListings(Request $request)
    {
        return $this->guarded(fn () => $this->market->listings($request->boolean('fresh')), $request->boolean('fresh') ? 0 : 10);
    }

    public function apiItem(string $asset)
    {
        return $this->guarded(fn () => $this->market->item($asset), 0);
    }

    public function apiWallet(string $address)
    {
        abort_unless(Decoder::isAddress($address), 422);

        return $this->guarded(fn () => $this->market->wallet($address), 0);
    }

    public function apiActivity()
    {
        return $this->guarded(fn () => $this->market->activity(), 20);
    }

    /** Art of an item: same source as the islands residents (Flovatar no-bg SVG, else the metadata image). */
    public function art(string $asset)
    {
        if (config('solana_islands.enabled') && class_exists(SolanaIslandsController::class)) {
            return app(SolanaIslandsController::class)->art($asset);
        }

        return response('', 404, ['Cache-Control' => 'public, max-age=300']);
    }

    // ------------------------------------------------------------------------------------------------ RPC + send

    private const READ_METHODS = ['getLatestBlockhash', 'getSignatureStatuses', 'getBalance', 'getAccountInfo', 'getMultipleAccounts', 'simulateTransaction', 'getBlockHeight', 'isBlockhashValid'];

    /** Read-only RPC for the page (keyed URL stays on the server). simulateTransaction never verifies or sends. */
    public function rpc(Request $request)
    {
        $method = (string) $request->input('method');
        $params = (array) $request->input('params', []);
        if (! in_array($method, self::READ_METHODS, true)) {
            return response()->json(['error' => 'method not allowed'], 403);
        }
        if ($method === 'simulateTransaction') {
            $params = [(string) ($params[0] ?? ''), ['encoding' => 'base64', 'sigVerify' => false, 'replaceRecentBlockhash' => true, 'commitment' => 'confirmed']];
        }
        try {
            return response()->json(['result' => $this->rpc->call($method, $params)])->header('Cache-Control', 'no-store');
        } catch (RpcError $e) {
            return response()->json(['error' => $e->getMessage(), 'data' => $e->data], 400);
        } catch (Throwable $e) {
            return response()->json(['error' => 'rpc-unavailable'], 503);
        }
    }

    /**
     * Broadcast a fully signed market transaction for accounts that can only SIGN (the Privy Solana account): legacy or
     * v0 without lookup table, ≤ 1,232 bytes, every instruction TCMP or ComputeBudget, signatures verified (TxGuard).
     */
    public function send(Request $request)
    {
        $wire = base64_decode((string) $request->input('transaction'), true);
        if ($wire === false) {
            return response()->json(['error' => 'bad transaction'], 400);
        }
        try {
            $tx = TxGuard::check($wire, MarketDecoder::TCMP, SendRelay::WALLET_GUARDS);
        } catch (InvalidArgumentException $e) {
            return response()->json(['error' => 'refused: '.str_replace('islands', 'market', $e->getMessage())], 400);
        }
        try {
            // skipPreflight by default (the page simulated before the wallet) + maxRetries; re-broadcasts: SendRelay
            $sig = SendRelay::send(fn ($m, $p) => $this->rpc->call($m, $p), $wire, SendRelay::skipPreflight($request));
        } catch (RpcError $e) {
            $logs = is_array($e->data) ? ($e->data['logs'] ?? []) : [];

            return response()->json(['error' => $e->getMessage(), 'logs' => array_slice((array) $logs, -12)], 400);
        } catch (Throwable $e) {
            return response()->json(['error' => 'send_failed'], 503);
        }
        Cache::forget('sol-market:listings:'.config('solana_market.cluster'));

        return response()->json(['signature' => $sig, 'payer' => $tx['payer']]);
    }
}
