<?php

namespace App\Chain\Solana;

use App\Services\SolanaIslands\Decoder;

use InvalidArgumentException;

/**
 * What /sol/api/send agrees to broadcast for accounts that can only SIGN (the Privy Solana account): a fully signed
 * legacy or v0 transaction of at most 1,232 bytes, with NO address lookup table, whose every instruction calls one of the
 * allowed programs (flovatar program: equip/unequip; mpl-core: gift = TransferV1) or ComputeBudget, with at least one
 * non-ComputeBudget instruction, and whose signatures verify over the message. Same rules as
 * App\Services\SolanaIslands\TxGuard, for a list of programs. The server adds no signature (the user pays the fee).
 * `$helpers` = programs allowed next to them that never count as the transaction's purpose (Token-2022 / Associated
 * Token: the ĐUST account create + burn of the builders); a tx of helpers + ComputeBudget only is refused.
 */
class TxGuard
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

    /** @return array{payer: string, signatures: string[], version: string, programs: string[], keys: string[]} */
    /**
     * @param array<string> $programs @param array<string> $helpers
     * @param bool $verify false = programs/shape only (simulation of an UNSIGNED tx: the browser RPC proxy, RpcProxy)
     */
    public static function check(string $wire, array $programs, array $helpers = [], bool $verify = true): array
    {
        if (strlen($wire) < 66 || strlen($wire) > 1232) {
            throw new InvalidArgumentException('transaction size');
        }
        $o = 0;
        $nsig = self::shortvec($wire, $o);
        if ($nsig < 1 || $nsig > 4) {
            throw new InvalidArgumentException('signature count');
        }
        $sigs = [];
        for ($i = 0; $i < $nsig; $i++) {
            $sigs[] = substr($wire, $o, 64);
            $o += 64;
        }
        $message = substr($wire, $o);
        $m = 0;
        $version = 'legacy';
        if (ord($message[0]) & 0x80) {
            if ((ord($message[0]) & 0x7F) !== 0) {
                throw new InvalidArgumentException('only legacy or v0 transactions');
            }
            $version = '0';
            $m = 1;
        }
        $required = ord($message[$m]);
        $m += 3;
        if ($required !== $nsig) {
            throw new InvalidArgumentException('signature count mismatch');
        }
        $nkeys = self::shortvec($message, $m);
        $keys = [];
        for ($i = 0; $i < $nkeys; $i++) {
            if ($m + 32 > strlen($message)) {
                throw new InvalidArgumentException('truncated keys');
            }
            $keys[] = substr($message, $m, 32);
            $m += 32;
        }
        $m += 32; // recent blockhash
        $nix = self::shortvec($message, $m);
        if ($nix < 1 || $nix > 12) {
            throw new InvalidArgumentException('instruction count');
        }
        $cb = Decoder::b58decode(self::COMPUTE_BUDGET);
        $main = array_map(fn ($p) => Decoder::b58decode($p), array_values(array_filter($programs, 'strlen')));
        $help = array_map(fn ($p) => Decoder::b58decode($p), array_values(array_filter($helpers, 'strlen')));
        $allowed = array_merge($main, $help, [$cb]);
        $programs = [];
        $ours = 0;
        for ($i = 0; $i < $nix; $i++) {
            $pi = ord($message[$m++] ?? "\xFF");
            if (! isset($keys[$pi]) || ! in_array($keys[$pi], $allowed, true)) {
                throw new InvalidArgumentException('instruction outside the allowed programs');
            }
            $ours += in_array($keys[$pi], $main, true) ? 1 : 0;
            $programs[] = Decoder::b58encode($keys[$pi]);
            $na = self::shortvec($message, $m);
            $m += $na;
            $nd = self::shortvec($message, $m);
            $m += $nd;
            if ($m > strlen($message)) {
                throw new InvalidArgumentException('truncated instruction');
            }
        }
        if ($ours < 1) {
            throw new InvalidArgumentException('no allowed instruction');
        }
        if ($version === '0') {
            if (self::shortvec($message, $m) !== 0) {
                throw new InvalidArgumentException('lookup tables are not accepted');
            }
        }
        if ($m !== strlen($message)) {
            throw new InvalidArgumentException('trailing bytes');
        }
        for ($i = 0; $verify && $i < $nsig; $i++) {
            if (! sodium_crypto_sign_verify_detached($sigs[$i], $message, $keys[$i])) {
                throw new InvalidArgumentException('signature '.($i + 1).' does not verify');
            }
        }

        return ['payer' => Decoder::b58encode($keys[0]), 'signatures' => array_map(fn ($s) => Decoder::b58encode($s), $sigs),
            'version' => $version, 'programs' => $programs, 'keys' => array_map(fn ($k) => Decoder::b58encode($k), $keys)];
    }
}
