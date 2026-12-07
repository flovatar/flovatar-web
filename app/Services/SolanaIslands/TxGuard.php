<?php

namespace App\Services\SolanaIslands;

use InvalidArgumentException;

/**
 * What /islands/api/send agrees to broadcast for accounts that can only SIGN (the Privy Solana account): a fully signed
 * legacy or v0 transaction of at most 1,232 bytes, with NO address lookup table, whose every instruction calls the
 * islands program or ComputeBudget, and whose signatures verify over the message. Anything else is refused, so the
 * route can't be used as a general relay. (The fee payer is always the user: the server adds no signature.)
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

    /**
     * @param array<string> $guards wallet guard programs allowed next to ours (App\Chain\Solana\SendRelay::WALLET_GUARDS:
     *                              Phantom's Lighthouse assertions); like ComputeBudget they never count as the purpose
     * @return array{payer: string, signatures: string[], version: string, programs: string[], keys: string[]}
     */
    public static function check(string $wire, string $program, array $guards = []): array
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
        $allowed = array_merge([Decoder::b58decode($program), Decoder::b58decode(self::COMPUTE_BUDGET)], array_map(fn ($g) => Decoder::b58decode($g), array_values(array_filter($guards, 'strlen'))));
        $programs = [];
        $ours = 0;
        for ($i = 0; $i < $nix; $i++) {
            $pi = ord($message[$m++] ?? "\xFF");
            if (! isset($keys[$pi]) || ! in_array($keys[$pi], $allowed, true)) {
                throw new InvalidArgumentException('instruction outside the islands program');
            }
            $ours += $keys[$pi] === $allowed[0] ? 1 : 0;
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
            throw new InvalidArgumentException('no islands instruction');
        }
        if ($version === '0') {
            if (self::shortvec($message, $m) !== 0) {
                throw new InvalidArgumentException('lookup tables are not accepted');
            }
        }
        if ($m !== strlen($message)) {
            throw new InvalidArgumentException('trailing bytes');
        }
        for ($i = 0; $i < $nsig; $i++) {
            if (! sodium_crypto_sign_verify_detached($sigs[$i], $message, $keys[$i])) {
                throw new InvalidArgumentException('signature '.($i + 1).' does not verify');
            }
        }

        return ['payer' => Decoder::b58encode($keys[0]), 'signatures' => array_map(fn ($s) => Decoder::b58encode($s), $sigs),
            'version' => $version, 'programs' => $programs, 'keys' => array_map(fn ($k) => Decoder::b58encode($k), $keys)];
    }
}
