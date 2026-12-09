<?php

namespace App\Chain\Solana;

use App\Services\SolanaIslands\Decoder;
use InvalidArgumentException;

/**
 * What the wallet page's relay (POST /sol/api/wallet/simulate|send, docs/SOLANA-SITE.md §Wallet page) agrees to
 * simulate / broadcast: ONLY the page's own sends, nothing else.
 *
 *   - legacy or v0, ≤ 1,232 bytes, NO address lookup table, exactly ONE signer (the fee payer = the sender);
 *   - every instruction is one of
 *       System Transfer (index 2) FROM the signer;
 *       Token-2022 TransferChecked (index 12) of an allowed ĐUST mint (WalletKit::sendableMints), authority = the signer,
 *         4 accounts exactly (no multisig);
 *       Associated Token CreateIdempotent ([1]) paid by the signer, for an allowed mint and the Token-2022 program, only
 *         next to a TransferChecked of the same mint;
 *       ComputeBudget SetComputeUnitLimit / SetComputeUnitPrice;
 *       Phantom's Lighthouse guard (SendRelay::WALLET_GUARDS: assertions a wallet adds itself);
 *   - at least one transfer (SOL or ĐUST);
 *   - send: the signature verifies over the message. Simulation (unsigned) skips that check.
 */
class WalletSendGuard
{
    public const COMPUTE_BUDGET = 'ComputeBudget111111111111111111111111111111';

    private static function shortvec(string $b, int &$o): int
    {
        $v = 0;
        for ($i = 0; $i < 3; $i++) {
            if ($o >= strlen($b)) {
                throw new InvalidArgumentException('truncated');
            }
            $c = ord($b[$o++]);
            $v |= ($c & 0x7F) << (7 * $i);
            if (! ($c & 0x80)) {
                return $v;
            }
        }
        throw new InvalidArgumentException('bad shortvec');
    }

    /**
     * @param list<string>|null $mints allowed ĐUST mints (default WalletKit::sendableMints())
     * @return array{payer: string, signature: string, transfers: list<array{kind: string, to: string, amount: string, mint?: string}>}
     */
    public static function check(string $wire, bool $verify = true, ?array $mints = null): array
    {
        $mints ??= WalletKit::sendableMints();
        if (strlen($wire) < 66 || strlen($wire) > 1232) {
            throw new InvalidArgumentException('transaction size');
        }
        $o = 0;
        $nsig = self::shortvec($wire, $o);
        if ($nsig !== 1) {
            throw new InvalidArgumentException('wallet sends have exactly one signer');
        }
        $sig = substr($wire, $o, 64);
        $o += 64;
        $message = substr($wire, $o);
        if ($message === '') {
            throw new InvalidArgumentException('truncated');
        }
        $m = 0;
        $v0 = false;
        if (ord($message[0]) & 0x80) {
            if ((ord($message[0]) & 0x7F) !== 0) {
                throw new InvalidArgumentException('only legacy or v0 transactions');
            }
            $v0 = true;
            $m = 1;
        }
        if (strlen($message) < $m + 3) {
            throw new InvalidArgumentException('truncated');
        }
        $required = ord($message[$m]);
        $roSigned = ord($message[$m + 1]);
        $roUnsigned = ord($message[$m + 2]);
        $m += 3;
        if ($required !== 1 || $roSigned !== 0) {
            throw new InvalidArgumentException('the sender must be the only, writable signer');
        }
        $nkeys = self::shortvec($message, $m);
        if ($nkeys < 2 || $nkeys > 16) {
            throw new InvalidArgumentException('account count');
        }
        $keys = [];
        for ($i = 0; $i < $nkeys; $i++) {
            if ($m + 32 > strlen($message)) {
                throw new InvalidArgumentException('truncated keys');
            }
            $keys[] = Decoder::b58encode(substr($message, $m, 32));
            $m += 32;
        }
        if ($roUnsigned > $nkeys - 1) {
            throw new InvalidArgumentException('bad header');
        }
        $writable = fn (int $i) => $i === 0 || ($i >= 1 && $i < $nkeys - $roUnsigned);
        $m += 32; // recent blockhash
        $nix = self::shortvec($message, $m);
        if ($nix < 1 || $nix > 8) {
            throw new InvalidArgumentException('instruction count');
        }
        $signer = $keys[0];
        $ixs = [];
        for ($i = 0; $i < $nix; $i++) {
            if ($m >= strlen($message)) {
                throw new InvalidArgumentException('truncated instruction');
            }
            $pi = ord($message[$m++]);
            if (! isset($keys[$pi])) {
                throw new InvalidArgumentException('bad program index');
            }
            $na = self::shortvec($message, $m);
            $accts = [];
            for ($a = 0; $a < $na; $a++) {
                if ($m >= strlen($message)) {
                    throw new InvalidArgumentException('truncated instruction');
                }
                $ai = ord($message[$m++]);
                if (! isset($keys[$ai])) {
                    throw new InvalidArgumentException('bad account index');
                }
                $accts[] = $ai;
            }
            $nd = self::shortvec($message, $m);
            $data = substr($message, $m, $nd);
            if (strlen($data) !== $nd) {
                throw new InvalidArgumentException('truncated instruction');
            }
            $m += $nd;
            $ixs[] = ['program' => $keys[$pi], 'accounts' => $accts, 'data' => $data];
        }
        if ($v0 && self::shortvec($message, $m) !== 0) {
            throw new InvalidArgumentException('lookup tables are not accepted');
        }
        if ($m !== strlen($message)) {
            throw new InvalidArgumentException('trailing bytes');
        }

        $transfers = [];
        $tokenMints = [];
        $creates = [];
        foreach ($ixs as $ix) {
            $p = $ix['program'];
            $acc = $ix['accounts'];
            $d = $ix['data'];
            if ($p === WalletKit::SYSTEM) {
                // Transfer: u32 2 + u64 lamports, accounts [from (signer, writable), to (writable)]
                if (strlen($d) !== 12 || unpack('V', substr($d, 0, 4))[1] !== 2 || count($acc) !== 2) {
                    throw new InvalidArgumentException('only SOL transfers are accepted from the System program');
                }
                if ($keys[$acc[0]] !== $signer || ! $writable($acc[1])) {
                    throw new InvalidArgumentException('SOL transfers must come from the signer');
                }
                $transfers[] = ['kind' => 'sol', 'to' => $keys[$acc[1]], 'amount' => (string) self::u64(substr($d, 4, 8))];

                continue;
            }
            if ($p === WalletKit::TOKEN_2022) {
                // TransferChecked: [12, u64 amount, u8 decimals], accounts [source, mint, destination, authority]
                if (strlen($d) !== 10 || ord($d[0]) !== 12 || count($acc) !== 4) {
                    throw new InvalidArgumentException('only ĐUST transfers are accepted from the token program');
                }
                $mint = $keys[$acc[1]];
                if (! in_array($mint, $mints, true)) {
                    throw new InvalidArgumentException('this token cannot be sent from the wallet page');
                }
                if ($keys[$acc[3]] !== $signer) {
                    throw new InvalidArgumentException('token transfers must be signed by the owner');
                }
                $tokenMints[] = $mint;
                $transfers[] = ['kind' => 'token', 'mint' => $mint, 'to' => $keys[$acc[2]], 'amount' => (string) self::u64(substr($d, 1, 8))];

                continue;
            }
            if ($p === WalletKit::ATA) {
                // CreateIdempotent: [1], accounts [payer, ata, owner, mint, system, token program]
                if ($d !== "\x01" || count($acc) !== 6) {
                    throw new InvalidArgumentException('only idempotent token-account creation is accepted');
                }
                if ($keys[$acc[0]] !== $signer || $keys[$acc[4]] !== WalletKit::SYSTEM || $keys[$acc[5]] !== WalletKit::TOKEN_2022) {
                    throw new InvalidArgumentException('token-account creation must be paid by the signer for Token-2022');
                }
                if (! in_array($keys[$acc[3]], $mints, true)) {
                    throw new InvalidArgumentException('this token cannot be sent from the wallet page');
                }
                $creates[] = $keys[$acc[3]];

                continue;
            }
            if ($p === self::COMPUTE_BUDGET) {
                if ($d === '' || ! in_array(ord($d[0]), [2, 3], true) || $acc !== []) {
                    throw new InvalidArgumentException('only compute limit / price instructions are accepted');
                }

                continue;
            }
            if (in_array($p, SendRelay::WALLET_GUARDS, true)) {
                continue; // the wallet's own guard (assertions only)
            }
            throw new InvalidArgumentException('instruction outside the wallet transfers');
        }
        if (! $transfers) {
            throw new InvalidArgumentException('no transfer');
        }
        foreach ($creates as $mint) {
            if (! in_array($mint, $tokenMints, true)) {
                throw new InvalidArgumentException('token-account creation without a transfer of that token');
            }
        }
        if ($verify && ! sodium_crypto_sign_verify_detached($sig, $message, Decoder::b58decode($signer))) {
            throw new InvalidArgumentException('signature does not verify');
        }

        return ['payer' => $signer, 'signature' => Decoder::b58encode($sig), 'transfers' => $transfers];
    }

    /** little-endian u64 as a decimal string (no float rounding; PHP ints are signed 64-bit) */
    private static function u64(string $b): string
    {
        return sprintf('%u', unpack('P', $b)[1]);
    }
}
