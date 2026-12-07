<?php

namespace App\Chain\Solana;

use App\Support\PortalPrivy;

/**
 * The account menu, /wallet page and "Add SOL" of the Solana host (config/solana_wallet.php, docs/SOLANA-SITE.md
 * §Wallet page): which ĐUST mints a wallet shows / may send, and how SOL is added on this cluster.
 *
 * Funding modes (the browser picks the final action per wallet kind, resources/js/sol-wallet/fund.mjs):
 *   privy   mainnet + Privy funding on: Privy's funding screen (card, Apple Pay, exchange) for the email account
 *   faucet  a test cluster: free test SOL from POST /sol/api/faucet (App\Chain\Solana\WalletFaucet)
 *   manual  mainnet without Privy funding: the address + "buy SOL in your wallet app / send from an exchange"
 *   off     nothing offered
 * Privy's card onramps deliver real tokens only, so a test cluster never gets the privy mode (Privy docs: Stripe's
 * onramp does not support testnets even in sandbox; MoonPay: "onramps cannot deliver testnet tokens").
 */
class WalletKit
{
    public const TOKEN_2022 = 'TokenzQdBNbLqP5VEhdkAS6EPFLC1PHnBqCXEpPxuEb';

    public const TOKEN = 'TokenkegQfeZyiNwAJbNbGKPFXCWuBvf9Ss623VQ5DA';

    public const ATA = 'ATokenGPvbdGVxr1b2hvZbsiqW5xWH25efTNsLJA8knL';

    public const SYSTEM = '11111111111111111111111111111111';

    public const MODES = ['auto', 'privy', 'faucet', 'off'];

    public static function cluster(): string
    {
        $c = strtolower((string) config('solana_wallet.cluster', 'devnet'));

        return $c === 'mainnet' ? 'mainnet-beta' : $c;
    }

    public static function isMainnet(): bool
    {
        return self::cluster() === 'mainnet-beta';
    }

    /** Privy funding configured: the App ID + built script (PortalPrivy::boot) and PORTAL_PRIVY_FUNDING=true. */
    public static function privyFunding(): bool
    {
        return (bool) config('portal.privy.funding') && config('solana_wallet.email', true) && PortalPrivy::boot() !== null;
    }

    /**
     * SOLANA_WALLET_FUNDING → privy | faucet | manual | off for this cluster. `$setting`, `$mainnet`, `$privy` override the
     * configuration (tests).
     */
    public static function fundingMode(?string $setting = null, ?bool $mainnet = null, ?bool $privy = null): string
    {
        $setting = strtolower(trim((string) ($setting ?? config('solana_wallet.funding', 'auto'))));
        if (! in_array($setting, self::MODES, true)) {
            $setting = 'auto';
        }
        $mainnet ??= self::isMainnet();
        $privy ??= self::privyFunding();
        if ($setting === 'off') {
            return 'off';
        }
        if ($mainnet) {
            // the faucet never runs on mainnet; Privy only when it is configured
            return ($setting === 'auto' || $setting === 'privy') && $privy ? 'privy' : 'manual';
        }

        // test cluster: Privy's card onramps can't deliver test SOL
        return 'faucet';
    }

    /**
     * ĐUST mints a wallet shows and may send (Token-2022, 8 decimals): the site's (config solana_dust.mint) first, then on
     * test clusters only the other test mints (the market's / FUB's, SOLANA_WALLET_EXTRA_DUST_MINTS).
     *
     * @return list<array{mint: string, symbol: string, label: string, decimals: int, program: string, primary: bool}>
     */
    public static function dustTokens(): array
    {
        $primary = trim((string) config('solana_dust.mint', ''));
        $out = [];
        if (self::isKey($primary)) {
            $out[] = ['mint' => $primary, 'symbol' => 'ĐUST', 'label' => 'ĐUST', 'decimals' => (int) config('solana_dust.decimals', 8), 'program' => self::TOKEN_2022, 'primary' => true];
        }
        if (! self::isMainnet()) {
            $raw = config('solana_wallet.extra_dust_mints');
            $extra = $raw === null || trim((string) $raw) === ''
                ? [(string) config('solana_market.dust.mint', '')]
                : explode(',', (string) $raw);
            foreach ($extra as $mint) {
                $mint = trim($mint);
                if (! self::isKey($mint) || in_array($mint, array_column($out, 'mint'), true)) {
                    continue;
                }
                $out[] = ['mint' => $mint, 'symbol' => 'ĐUST', 'label' => 'ĐUST (market/FUB test mint)', 'decimals' => 8, 'program' => self::TOKEN_2022, 'primary' => false];
            }
        }

        return $out;
    }

    /** @return list<string> */
    public static function sendableMints(): array
    {
        return array_column(self::dustTokens(), 'mint');
    }

    public static function pageEnabled(): bool
    {
        return (bool) config('solana_wallet.page', true);
    }

    /** Static-safe boot data for the wallet bundle (window.SOL_WALLET.kit): nothing secret, the same for every visitor. */
    public static function boot(): array
    {
        $has = fn (string $name) => \Illuminate\Support\Facades\Route::has($name);
        $mode = self::fundingMode();

        return [
            'funding' => [
                'mode' => $mode,
                'faucet' => $mode === 'faucet' && $has('sol.wallet.faucet') ? '/sol/api/faucet' : null,
                'faucetSite' => 'https://faucet.solana.com',
                'defaultLamports' => (int) config('solana_wallet.faucet.default_lamports', 50_000_000),
                'capLamports' => (int) config('solana_wallet.faucet.cap_lamports', 100_000_000),
            ],
            'tokens' => self::dustTokens(),
            'page' => $has('sol.wallet.page') ? '/wallet' : null,
            'qr' => $has('sol.wallet.qr') ? '/sol/api/qr/' : null,
            'send' => $has('sol.wallet.send') ? ['send' => '/sol/api/wallet/send', 'simulate' => '/sol/api/wallet/simulate'] : null,
            'rpc' => $has('sol.rpc') ? '/'.ltrim((string) config('solana_rpc_proxy.path', 'sol/rpc'), '/') : null,
            'transactions' => $has('sol.transactions') ? '/transactions/' : null,
            'collection' => $has('sol.collection') ? '/collection/' : null,
            'items' => $has('sol.api.wallet') ? '/sol/api/wallet/' : null,
            'kinds' => (array) config('solana_chain.kind_labels', []),
        ];
    }

    public static function isKey(?string $s): bool
    {
        return is_string($s) && preg_match('/^[1-9A-HJ-NP-Za-km-z]{32,44}$/', $s) === 1;
    }
}
