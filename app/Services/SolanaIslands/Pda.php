<?php

namespace App\Services\SolanaIslands;

use RuntimeException;

/**
 * Program-derived addresses (Solana's find_program_address: highest bump whose sha256 is NOT an ed25519 curve point).
 * The curve test is curve25519-dalek's `CompressedEdwardsY::decompress` (y from the low 255 bits, reduced mod p; valid iff
 * (y²−1)/(d·y²+1) is a square). libsodium's is_valid_point is stricter (main subgroup only) and would give wrong PDAs.
 */
class Pda
{
    /** @param array<string> $seeds raw seed bytes; @return array{0: string, 1: int} [base58 address, bump] */
    public static function find(array $seeds, string $program): array
    {
        $prog = Decoder::b58decode($program);
        for ($bump = 255; $bump >= 0; $bump--) {
            $h = hash('sha256', implode('', $seeds).chr($bump).$prog.'ProgramDerivedAddress', true);
            if (! self::onCurve($h)) {
                return [Decoder::b58encode($h), $bump];
            }
        }
        throw new RuntimeException('no PDA');
    }

    public static function onCurve(string $bytes32): bool
    {
        static $p = null, $d = null, $e = null;
        if ($p === null) {
            $p = gmp_sub(gmp_pow(2, 255), 19);
            $d = gmp_mod(gmp_mul(-121665, gmp_invert(121666, $p)), $p);
            $e = gmp_div_q(gmp_sub($p, 1), 2);
        }
        $le = strrev($bytes32);
        $le[0] = chr(ord($le[0]) & 0x7F);
        $y = gmp_mod(gmp_import($le, 1, GMP_MSW_FIRST | GMP_BIG_ENDIAN), $p);
        $y2 = gmp_mod(gmp_mul($y, $y), $p);
        $u = gmp_mod(gmp_sub($y2, 1), $p);
        $v = gmp_mod(gmp_add(gmp_mul($d, $y2), 1), $p);
        if (gmp_cmp($u, 0) === 0) {
            return true;
        }
        $x2 = gmp_mod(gmp_mul($u, gmp_invert($v, $p)), $p);

        return gmp_cmp(gmp_powm($x2, $e, $p), 1) === 0;
    }
}
