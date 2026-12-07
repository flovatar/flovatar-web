<?php

namespace App\Http\Controllers\Solana;

use App\Chain\Solana\SendRelay;
use App\Chain\Solana\SolanaRpc;
use App\Chain\Solana\WalletFaucet;
use App\Chain\Solana\WalletKit;
use App\Chain\Solana\WalletSendGuard;
use App\Http\Controllers\Controller;
use App\Services\SolanaIslands\RpcError;
use App\Support\SolanaLogin;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Throwable;

/**
 * The wallet of the Solana host (routes/solana-wallet.php, docs/SOLANA-SITE.md §Wallet page):
 *   GET  /wallet                    balances, tokens, items, Add SOL / Send SOL / Send ĐUST (signed-in page; the data is
 *                                   read in the browser through the /sol/rpc proxy)
 *   GET  /sol/api/qr/{address}.svg  QR code of an address
 *   POST /sol/api/wallet/simulate   simulate an UNSIGNED wallet send (WalletSendGuard, no signature check)
 *   POST /sol/api/wallet/send       broadcast a SIGNED wallet send (WalletSendGuard: SOL / ĐUST transfers only)
 *   POST /sol/api/faucet            free test SOL for the signed-in wallet (devnet only, WalletFaucet)
 */
class WalletController extends Controller
{
    public function page(Request $r)
    {
        return response()->view('sol-wallet.page', ['address' => SolanaLogin::current($r)])
            ->header('Cache-Control', 'no-store, private');
    }

    public function qr(string $address)
    {
        if (! WalletKit::isKey($address) || ! class_exists(\chillerlan\QRCode\QRCode::class)) {
            abort(404);
        }
        $opts = new \chillerlan\QRCode\QROptions([
            'outputType' => \chillerlan\QRCode\Output\QROutputInterface::MARKUP_SVG,
            'outputBase64' => false,
            'eccLevel' => \chillerlan\QRCode\Common\EccLevel::M,
            'addQuietzone' => true,
            'quietzoneSize' => 2,
            'svgAddXmlHeader' => true,
            'drawLightModules' => false,
            'markupDark' => '#000',
        ]);
        $svg = (new \chillerlan\QRCode\QRCode($opts))->render('solana:'.$address);

        return response($svg, 200, ['Content-Type' => 'image/svg+xml', 'Cache-Control' => 'public, max-age=86400']);
    }

    private function wire(Request $r): ?string
    {
        $b64 = $r->input('tx');
        if (! is_string($b64) || strlen($b64) > 1700) {
            return null;
        }
        $wire = base64_decode($b64, true);

        return $wire === false ? null : $wire;
    }

    public function simulate(Request $r)
    {
        $wire = $this->wire($r);
        if ($wire === null) {
            return response()->json(['error' => 'bad transaction encoding'], 422);
        }
        try {
            WalletSendGuard::check($wire, false);
        } catch (InvalidArgumentException $e) {
            return response()->json(['error' => 'refused: '.$e->getMessage()], 422);
        }
        try {
            $out = SolanaRpc::make()->call('simulateTransaction', [base64_encode($wire),
                ['encoding' => 'base64', 'sigVerify' => false, 'replaceRecentBlockhash' => true, 'commitment' => 'confirmed']], 20);
        } catch (RpcError $e) {
            return response()->json(['error' => $e->getMessage(), 'data' => $e->data], 422);
        } catch (Throwable $e) {
            return response()->json(['error' => 'Solana RPC unavailable'], 503);
        }

        return response()->json(['result' => $out]);
    }

    public function send(Request $r)
    {
        $wire = $this->wire($r);
        if ($wire === null) {
            return response()->json(['error' => 'bad transaction encoding'], 422);
        }
        try {
            WalletSendGuard::check($wire, true);
        } catch (InvalidArgumentException $e) {
            return response()->json(['error' => 'refused: '.$e->getMessage()], 422);
        }
        try {
            $rpc = SolanaRpc::make();
            $sig = SendRelay::send(fn ($m, $p) => $rpc->call($m, $p), $wire, SendRelay::skipPreflight($r));
        } catch (RpcError $e) {
            return response()->json(['error' => $e->getMessage(), 'data' => $e->data], 422);
        } catch (Throwable $e) {
            return response()->json(['error' => 'Solana RPC unavailable'], 503);
        }

        return response()->json(['signature' => $sig]);
    }

    public function faucet(Request $r)
    {
        $me = SolanaLogin::current($r);
        $address = (string) $r->input('address', $me);
        if (! $me) {
            return response()->json(['error' => 'not_signed_in'], 401);
        }
        if ($address !== $me) {
            return response()->json(['error' => 'not_your_address'], 403);
        }
        $cfg = (array) config('solana_wallet.faucet');
        $wanted = $r->filled('lamports') ? (int) $r->input('lamports') : (int) ($cfg['default_lamports'] ?? 50_000_000);
        try {
            [$status, $body] = (new WalletFaucet)->drop($address, $wanted, (string) $r->ip());
        } catch (Throwable $e) {
            report($e);

            return response()->json(['error' => 'faucet_empty'], 503);
        }

        return response()->json($body, $status);
    }
}
