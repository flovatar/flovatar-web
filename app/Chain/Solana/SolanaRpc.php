<?php

namespace App\Chain\Solana;

use App\Services\SolanaIslands\Rpc;

/**
 * Server-side Solana JSON-RPC for the Solana site (config/solana_chain.php). The URL carries the provider key, so it never
 * reaches the browser, a log line or an exception message (App\Services\SolanaIslands\Rpc reports errors without it).
 *
 * URL order: SOLANA_CHAIN_RPC_URL → a Helius key read from SOLANA_CHAIN_HELIUS_KEY_FILE (the cluster's Helius host) →
 * the public RPC of the cluster (no DAS).
 */
class SolanaRpc extends Rpc
{
    private bool $das;

    public function __construct(?string $url = null)
    {
        $url ??= self::resolveUrl();
        $das = config('solana_chain.das');
        $this->das = $das === null ? str_contains((string) $url, 'helius-rpc.com') : (bool) $das;
        parent::__construct($url);
    }

    public static function make(): self
    {
        return app()->bound(self::class) ? app(self::class) : new self;
    }

    /** Does this RPC speak the DAS API (getAsset, getAssetsByOwner …)? */
    public function hasDas(): bool
    {
        return $this->das;
    }

    public static function resolveUrl(): string
    {
        $url = trim((string) config('solana_chain.rpc_url', ''));
        if ($url !== '') {
            return $url;
        }
        $key = self::heliusKey();
        if ($key !== null) {
            $host = config('solana_chain.cluster') === 'mainnet-beta' ? 'mainnet.helius-rpc.com' : 'devnet.helius-rpc.com';

            return 'https://'.$host.'/?api-key='.$key;
        }

        return (string) config('solana_chain.public_rpc', 'https://api.devnet.solana.com');
    }

    /** The api-key inside SOLANA_CHAIN_HELIUS_KEY_FILE (a Helius URL or the bare key), or null. */
    public static function heliusKey(): ?string
    {
        $file = trim((string) config('solana_chain.helius_key_file', ''));
        if ($file === '') {
            return null;
        }
        if (str_starts_with($file, '~/')) {
            $file = rtrim((string) (getenv('HOME') ?: ($_SERVER['HOME'] ?? '')), '/').substr($file, 1);
        }
        if (! is_readable($file)) {
            return null;
        }
        $raw = trim((string) @file_get_contents($file));
        if (preg_match('/api-key=([A-Za-z0-9-]{16,})/', $raw, $m)) {
            return $m[1];
        }

        return preg_match('/^[A-Za-z0-9-]{16,}$/', $raw) ? $raw : null;
    }
}
