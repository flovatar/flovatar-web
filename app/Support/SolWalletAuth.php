<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Solana wallet sign-in for the FUB studio (docs/SOLANA-FUB.md §Sign-in): the wallet signs a one-time message (free, no
 * transaction); the server checks the ed25519 signature against the address and keeps the wallet in the session.
 * Works with Phantom / Solflare / Backpack (signMessage) and the Solana account (Privy embedded wallet signMessage).
 */
class SolWalletAuth
{
    private const SESSION = 'solfub.wallet';

    private const NONCE = 'solfub.nonce';

    public static function wallet(?Request $request = null): ?string
    {
        $w = ($request ?? request())->session()->get(self::SESSION);

        return is_string($w) && SolFub::isAddress($w) ? $w : null;
    }

    /** @return array{message: string, nonce: string} a fresh message for `address` (kept in the session until used) */
    public static function challenge(Request $request, string $address): array
    {
        $nonce = Str::random(24);
        $issued = now()->utc()->format('Y-m-d\TH:i:s\Z');
        $request->session()->put(self::NONCE, ['nonce' => $nonce, 'address' => $address, 'issued' => $issued, 'at' => time()]);

        return ['message' => self::message($request->getHost(), $address, $nonce, $issued), 'nonce' => $nonce];
    }

    public static function message(string $host, string $address, string $nonce, string $issued): string
    {
        return $host." wants you to sign in with your Solana account:\n".$address."\n\n"
            ."Sign in to the FUB studio. This is free and sends no transaction.\n\n"
            .'URI: https://'.$host."\n"
            .'Version: 1'."\n"
            .'Chain ID: '.self::chainId()."\n"
            .'Nonce: '.$nonce."\n"
            .'Issued At: '.$issued;
    }

    /**
     * SIWS "Chain ID" for the configured cluster. Wallets (Phantom) parse any message that starts with
     * "<domain> wants you to sign in with your Solana account:" as Sign In With Solana and refuse to show it
     * ("invalid formatting") when it carries a field outside the spec (we had "Cluster:") or misses "Version: 1".
     */
    public static function chainId(): string
    {
        $c = strtolower((string) config('solfub.cluster', 'devnet'));

        return match ($c) {
            'mainnet', 'mainnet-beta' => 'mainnet',
            'testnet' => 'testnet',
            'localnet', 'localhost' => 'localnet',
            default => 'devnet',
        };
    }

    /** Verifies the signature (base58 or base64, 64 bytes) of the pending challenge; signs the wallet in. */
    public static function verify(Request $request, string $address, string $signature): bool
    {
        $c = $request->session()->pull(self::NONCE);
        if (! is_array($c) || ! hash_equals((string) $c['address'], $address) || time() - (int) $c['at'] > (int) config('solfub.login_ttl_seconds', 600)) {
            return false;
        }
        $pub = SolFub::b58decode($address);
        $sig = preg_match('/^[1-9A-HJ-NP-Za-km-z]{80,90}$/', $signature) ? SolFub::b58decode($signature) : base64_decode($signature, true);
        if ($pub === null || strlen($pub) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES || ! is_string($sig) || strlen($sig) !== SODIUM_CRYPTO_SIGN_BYTES) {
            return false;
        }
        $msg = self::message($request->getHost(), $address, (string) $c['nonce'], (string) $c['issued']);
        try {
            $ok = sodium_crypto_sign_verify_detached($sig, $msg, $pub);
        } catch (\SodiumException $e) {
            return false;
        }
        if ($ok) {
            $request->session()->regenerate();
            $request->session()->put(self::SESSION, $address);
        }

        return $ok;
    }

    public static function logout(Request $request): void
    {
        $request->session()->forget([self::SESSION, self::NONCE]);
    }
}
