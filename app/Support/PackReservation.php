<?php

namespace App\Support;

use App\Chain\Solana\Addresses;
use App\Chain\Solana\SolanaRpc;
use App\Services\SolanaIslands\Decoder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Pack reservations of the builders program (P1 BUILDERS.md `buy_pack`; review L-5; docs/SOLANA-SITE.md §Packs).
 *
 * A pack sale with a reservation key (`sale.signer`) only sells to a transaction that carries an Ed25519 signature by
 * that key over "FLVPACK1" ‖ program ‖ sale_id u32 LE ‖ pack_id u64 LE ‖ buyer ‖ expiry i64 LE [‖ sale epoch u32 LE,
 * spec v1.2]. Flow did the same with the backend signing the pack's randomString for the user who reserved it. Here:
 *
 *  - the SERVER picks the pack (random among the packs the sale holds that nobody else has an open reservation on), so
 *    buyers can't choose the best packs of a mixed sale (L-5 point 1);
 *  - the signature binds the sale epoch when the account has one (v1.2), so a reservation dies when the sale changes
 *    (L-5 point 2); expiry = now + SOLANA_PACK_RESERVATION_TTL (≤ 2 days, the program's MAX_ATTESTATION_TTL);
 *  - only a Sign-In-With-Solana session can reserve, for its own address; one open reservation per buyer and sale
 *    (asking again returns the same one), throttled per IP by the route.
 *
 * Key: SOLANA_PACK_RESERVATION_KEY_FILE = a Solana keypair JSON (64 numbers: seed ‖ public key), mode 0600, outside the
 * repo. It must be the sale's `signer` (set_pack_sale) and distinct from the claim / portal keys. Never logged.
 */
class PackReservation
{
    public const DOMAIN = 'FLVPACK1';

    public const MAX_TTL = 172800; // MAX_ATTESTATION_TTL (lib.rs)

    private static array $keys = [];

    /** [secret 64 B, public 32 B] or null when not configured / unreadable / wrong. */
    private static function key(): ?array
    {
        $path = (string) config('solana_packs.reservation_key_file');
        if ($path === '') {
            return null;
        }
        if (array_key_exists($path, self::$keys)) {
            return self::$keys[$path];
        }
        self::$keys[$path] = null;
        try {
            if (! is_file($path) || ! is_readable($path)) {
                Log::warning('pack reservation key file missing or unreadable', ['path' => $path]);

                return null;
            }
            if ((fileperms($path) & 0o077) !== 0) {
                Log::warning('pack reservation key file must be mode 0600; not used', ['path' => $path]);

                return null;
            }
            $nums = json_decode((string) file_get_contents($path), true);
            if (! is_array($nums) || count($nums) !== 64) {
                Log::warning('pack reservation key file is not a Solana keypair', ['path' => $path]);

                return null;
            }
            $bin = '';
            foreach ($nums as $n) {
                if (! is_int($n) || $n < 0 || $n > 255) {
                    return null;
                }
                $bin .= chr($n);
            }
            $pair = sodium_crypto_sign_seed_keypair(substr($bin, 0, 32));
            $public = sodium_crypto_sign_publickey($pair);
            if (! hash_equals($public, substr($bin, 32, 32))) {
                Log::warning('pack reservation key file: public half does not match the seed', ['path' => $path]);

                return null;
            }

            return self::$keys[$path] = [sodium_crypto_sign_secretkey($pair), $public];
        } catch (Throwable) {
            return null;
        }
    }

    public static function forget(): void
    {
        self::$keys = [];
    }

    public static function configured(): bool
    {
        return (bool) config('solana_packs.buy') && self::key() !== null;
    }

    /** Base58 public key of the site's reservation key (null when not configured). */
    public static function publicKey(): ?string
    {
        $k = self::key();

        return $k ? Decoder::b58encode($k[1]) : null;
    }

    public static function message(string $program, int $saleId, string $packId, string $buyer, int $expiry, ?int $epoch): string
    {
        $m = self::DOMAIN.Decoder::b58decode($program).pack('V', $saleId).Addresses::u64($packId).Decoder::b58decode($buyer).pack('P', $expiry);

        return $epoch === null ? $m : $m.pack('V', $epoch);
    }

    public static function ttl(): int
    {
        return max(60, min(self::MAX_TTL - 60, (int) config('solana_packs.reservation_ttl', 300)));
    }

    /**
     * Reserve a pack of $saleId for $buyer. Returns ['ok' => true, …reservation] or ['ok' => false, 'error' => code]:
     * off | sale | open | other_key | paused | sold_out.
     */
    public static function reserve(int $saleId, string $buyer, ?int $now = null): array
    {
        $now ??= time();
        $key = self::key();
        if (! config('solana_packs.buy') || ! $key || ! Addresses::isAddress($buyer)) {
            return ['ok' => false, 'error' => 'off'];
        }
        $program = (string) config('solana_packs.builders_program');
        if (! in_array($saleId, (array) config('solana_packs.sales'), true) || ! Addresses::isAddress($program)) {
            return ['ok' => false, 'error' => 'sale'];
        }
        $rpc = SolanaRpc::make();
        $pda = SolanaPacks::salePda($saleId, $program);
        $acc = $rpc->accounts([$pda])[$pda] ?? null; // fresh read: the epoch must be the current one
        $sale = $acc && $acc['owner'] === $program ? SolanaPacks::parseSale($acc['data']) : null;
        if (! $sale) {
            return ['ok' => false, 'error' => 'sale'];
        }
        if (! $sale['reservation']) {
            return ['ok' => false, 'error' => 'open'];
        }
        if ($sale['signer'] !== Decoder::b58encode($key[1])) {
            return ['ok' => false, 'error' => 'other_key'];
        }
        if ($sale['paused']) {
            return ['ok' => false, 'error' => 'paused'];
        }
        $epoch = $sale['epoch'];
        $scope = 'sol-pack-resv:'.$program.':'.$saleId.':'.($epoch ?? 'v1').':';
        $ttl = self::ttl();

        // one open reservation per buyer and sale: the same answer until it expires
        $mine = Cache::get($scope.'buyer:'.$buyer);
        if (is_array($mine) && ($mine['expiry'] ?? 0) > $now + 30) {
            return ['ok' => true] + $mine;
        }

        $packs = (new \Random\Randomizer(new \Random\Engine\Secure))->shuffleArray(array_column(SolanaPacks::packsHeldBy($rpc, $pda, $program), 'flow_id'));
        foreach ($packs as $packId) { // the choice is the server's (CSPRNG), not the buyer's
            if (! Cache::add($scope.'pack:'.$packId, $buyer, $ttl + 30)) {
                continue; // someone else holds an open reservation on this pack
            }
            $expiry = $now + $ttl;
            $sig = sodium_crypto_sign_detached(self::message($program, $saleId, $packId, $buyer, $expiry, $epoch), $key[0]);
            $r = ['sale_id' => $saleId, 'pack_id' => $packId, 'buyer' => $buyer, 'expiry' => $expiry, 'epoch' => $epoch,
                'signer' => Decoder::b58encode($key[1]), 'signature' => base64_encode($sig), 'program' => $program];
            Cache::put($scope.'buyer:'.$buyer, $r, $ttl);

            return ['ok' => true] + $r;
        }

        return ['ok' => false, 'error' => 'sold_out'];
    }
}
