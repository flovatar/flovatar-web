<?php

namespace App\Http\Controllers\Api\V2;

use App\Http\Controllers\Controller;
use App\Support\SolanaLogin;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * /api/v2/auth/* on the Solana host (App\Support\SolanaLogin, docs/SOLANA-SITE.md §Wallet). Api\V2\AuthController sends
 * every Solana-host request here; the Flow host keeps the FCL account-proof login unchanged.
 *
 *   GET  nonce?address=<base58>  {chain, authenticated, address, nonce, message, issuedAt}: a fresh SIWS challenge
 *                                (without `address`: only the login state)
 *   POST login {address, signature}  signature = base58 or base64 of the 64-byte ed25519 signature of `message`
 *                                -> {result, chain, address}; 422 when the signature is refused
 *   GET  me                      {chain, authenticated, address}
 *   POST logout                  {result: true}
 */
class SolanaAuthController extends Controller
{
    private function json(array $data, int $status = 200): JsonResponse
    {
        return response()->json($data, $status)->header('Cache-Control', 'private, no-store');
    }

    private function state(): array
    {
        $address = SolanaLogin::current();

        return ['chain' => SolanaLogin::CHAIN, 'authenticated' => $address !== null, 'address' => $address];
    }

    public function nonce(Request $request): JsonResponse
    {
        $address = (string) $request->query('address', '');
        if ($address === '') {
            return $this->json($this->state());
        }
        if (! SolanaLogin::isAddress($address)) {
            return $this->json(['message' => 'A Solana address is required.', 'errors' => ['address' => ['A Solana address is required.']]], 422);
        }

        return $this->json($this->state() + SolanaLogin::challenge($request, $address));
    }

    public function me(Request $request): JsonResponse
    {
        return $this->json($this->state());
    }

    public function login(Request $request): JsonResponse
    {
        $address = (string) $request->input('address', '');
        $signature = (string) $request->input('signature', '');
        if (! SolanaLogin::isAddress($address) || $signature === '') {
            return $this->json(['result' => false, 'chain' => SolanaLogin::CHAIN, 'address' => null, 'message' => 'A Solana address and a signature are required.'], 422);
        }
        if (! SolanaLogin::usersReady()) {
            report(new \RuntimeException('Solana sign-in: users.chain / users.sol_address missing (run the migrations)'));

            return $this->json(['result' => false, 'chain' => SolanaLogin::CHAIN, 'address' => null, 'message' => 'Sign-in is not available right now.'], 503);
        }
        if (! SolanaLogin::verify($request, $address, $signature)) {
            return $this->json(['result' => false, 'chain' => SolanaLogin::CHAIN, 'address' => null, 'message' => 'The signature was not accepted. Please sign in again.'], 422);
        }
        SolanaLogin::login($request, $address);

        return $this->json(['result' => true, 'chain' => SolanaLogin::CHAIN, 'address' => $address]);
    }

    public function logout(Request $request): JsonResponse
    {
        SolanaLogin::logout($request);

        return $this->json(['result' => true]);
    }
}
