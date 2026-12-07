<?php

namespace App\Chain\Solana;

use App\Services\SolanaIslands\Decoder;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Free TEST SOL for the signed-in wallet of the Solana host ("Add SOL" on a test cluster, POST /sol/api/faucet,
 * docs/SOLANA-SITE.md §Add SOL). Same rules as the Portal service's faucet (fs-portal-v2 claim-service
 * src/portal/faucet.ts), which only serves Portal crossing jobs:
 *   - devnet only: SOLANA_WALLET_CLUSTER=devnet AND the RPC's genesis hash is devnet's;
 *   - adds what the page asked for (default 0.05 SOL), at most 0.1 SOL per drop; nothing for a wallet holding ≥ 1 SOL;
 *   - 3 drops per address, 6 per IP and 1 SOL in total per 24 h (config/solana_wallet.php faucet.*);
 *   - paid from SOLANA_WALLET_FAUCET_KEY_FILE when set and funded, else the cluster's requestAirdrop.
 * Drops are kept in the cache (lock-protected): reserved before sending, released when nothing could be sent.
 */
class WalletFaucet
{
    public const DEVNET_GENESIS = 'EtWTRABZaYq6iMfeYKouRu166VU2xqa1wcaWoxPkrZBG';

    public const WINDOW = 86400;

    private const RENT_MIN = 890_880;

    private const FEE = 5_000;

    private const STORE = 'sol-wallet-faucet:drops';

    /** @var callable(string, array): mixed */
    private $call;

    /** @var callable(): int */
    private $now;

    public function __construct(?callable $call = null, ?callable $now = null)
    {
        $this->call = $call ?? function (string $method, array $params) {
            return SolanaRpc::make()->call($method, $params, 20);
        };
        $this->now = $now ?? fn () => time();
    }

    public static function enabled(): bool
    {
        return WalletKit::fundingMode() === 'faucet';
    }

    /**
     * Adds `$want` lamports (what the page asked for, e.g. "Get 0.05 test SOL"; at most the cap per drop) to `$address`.
     * A wallet that already holds `enough_lamports` (1 SOL) gets nothing.
     *
     * @return array{0: int, 1: array} [HTTP status, body]: {ok, lamports, via, signature?, balance, short, used, limit} or
     *                                  {error: faucet_disabled|already_served|ip_limit|daily_limit|faucet_empty, retryAfter?}
     */
    public function drop(string $address, int $want, string $ip): array
    {
        if (! self::enabled() || ! $this->isDevnet()) {
            return [403, ['error' => 'faucet_disabled']];
        }
        $cfg = (array) config('solana_wallet.faucet');
        $cap = (int) ($cfg['cap_lamports'] ?? 100_000_000);
        $want = max(1, min(10_000_000_000, $want));
        $balance = (int) (($this->rpc('getBalance', [$address, ['commitment' => 'confirmed']])['value']) ?? 0);
        if ($balance >= (int) ($cfg['enough_lamports'] ?? 1_000_000_000)) {
            return [200, ['ok' => true, 'lamports' => 0, 'via' => 'none', 'balance' => $balance, 'short' => 0]];
        }
        $missing = $want;

        $lock = Cache::lock('sol-wallet-faucet:lock', 30);
        try {
            $lock->block(10);
        } catch (Throwable $e) {
            return [429, ['error' => 'busy', 'retryAfter' => 5]];
        }
        try {
            $now = ($this->now)();
            $drops = array_values(array_filter((array) Cache::get(self::STORE, []), fn ($d) => is_array($d) && $now - (int) ($d['time'] ?? 0) < self::WINDOW));
            $mine = array_values(array_filter($drops, fn ($d) => ($d['address'] ?? '') === $address));
            $limit = (int) ($cfg['per_address'] ?? 3);
            if (count($mine) >= $limit) {
                $oldest = min(array_map(fn ($d) => (int) $d['time'], $mine));

                return [429, ['error' => 'already_served', 'retryAfter' => max(1, $oldest + self::WINDOW - $now), 'used' => count($mine), 'limit' => $limit]];
            }
            $ipHash = hash('sha256', 'faucet|'.$ip);
            if (count(array_filter($drops, fn ($d) => ($d['ip'] ?? '') === $ipHash)) >= (int) ($cfg['per_ip'] ?? 6)) {
                return [429, ['error' => 'ip_limit']];
            }
            // a brand-new account must receive at least the rent-exempt minimum
            $lamports = min($cap, max($missing, $balance ? 0 : self::RENT_MIN));
            if (array_sum(array_map(fn ($d) => (int) $d['lamports'], $drops)) + $lamports > (int) ($cfg['daily_lamports'] ?? 1_000_000_000)) {
                return [429, ['error' => 'daily_limit']];
            }
            $rec = ['address' => $address, 'lamports' => $lamports, 'time' => $now, 'ip' => $ipHash, 'id' => bin2hex(random_bytes(8))];
            $drops[] = $rec;
            Cache::put(self::STORE, $drops, self::WINDOW);
        } finally {
            $lock->release();
        }

        $sent = $this->send($address, $lamports);
        if (! $sent) {
            $this->forget($rec['id']);

            return [503, ['error' => 'faucet_empty']];
        }

        return [200, ['ok' => true, 'lamports' => $lamports, 'via' => $sent['via'], 'signature' => $sent['signature'], 'balance' => $balance,
            'short' => max(0, $missing - $lamports), 'used' => count($mine) + 1, 'limit' => $limit]];
    }

    private function forget(string $id): void
    {
        $lock = Cache::lock('sol-wallet-faucet:lock', 30);
        try {
            $lock->block(10);
            Cache::put(self::STORE, array_values(array_filter((array) Cache::get(self::STORE, []), fn ($d) => ($d['id'] ?? '') !== $id)), self::WINDOW);
        } catch (Throwable $e) {
            // the reservation then counts until it expires: never more SOL than the limits
        } finally {
            optional($lock)->release();
        }
    }

    private function rpc(string $method, array $params): mixed
    {
        return ($this->call)($method, $params);
    }

    public function isDevnet(): bool
    {
        if (WalletKit::cluster() !== 'devnet') {
            return false;
        }

        return (bool) Cache::remember('sol-wallet-faucet:devnet', 3600, function () {
            try {
                return $this->rpc('getGenesisHash', []) === self::DEVNET_GENESIS;
            } catch (Throwable $e) {
                return false;
            }
        });
    }

    /** @return array{via: string, signature: string}|null */
    private function send(string $address, int $lamports): ?array
    {
        $key = self::keypair((string) config('solana_wallet.faucet.key_file', ''));
        if ($key) {
            try {
                $from = Decoder::b58encode($key['public']);
                $have = (int) (($this->rpc('getBalance', [$from, ['commitment' => 'confirmed']])['value']) ?? 0);
                if ($have >= $lamports + self::FEE + self::RENT_MIN) {
                    $bh = $this->rpc('getLatestBlockhash', [['commitment' => 'confirmed']]);
                    $wire = self::transferTx($key, $address, $lamports, (string) ($bh['value']['blockhash'] ?? ''));
                    $sig = $this->rpc('sendTransaction', [base64_encode($wire), ['encoding' => 'base64', 'preflightCommitment' => 'confirmed', 'maxRetries' => 5]]);

                    return ['via' => 'faucet', 'signature' => (string) $sig];
                }
            } catch (Throwable $e) {
                // fall back to the cluster airdrop
            }
        }
        try {
            $sig = $this->rpc('requestAirdrop', [$address, $lamports, ['commitment' => 'confirmed']]);

            return is_string($sig) && $sig !== '' ? ['via' => 'airdrop', 'signature' => $sig] : null;
        } catch (Throwable $e) {
            return null;
        }
    }

    /** {secret (64 bytes, sodium format), public (32)} from a solana-keygen JSON file (64 or 32 numbers), or null. */
    public static function keypair(string $file): ?array
    {
        if ($file === '') {
            return null;
        }
        if (str_starts_with($file, '~/')) {
            $file = rtrim((string) (getenv('HOME') ?: ($_SERVER['HOME'] ?? '')), '/').substr($file, 1);
        }
        if (! is_readable($file)) {
            return null;
        }
        $raw = json_decode((string) @file_get_contents($file), true);
        if (! is_array($raw) || ! in_array(count($raw), [32, 64], true)) {
            return null;
        }
        $bytes = implode('', array_map(fn ($b) => chr(((int) $b) & 0xFF), $raw));
        $pair = sodium_crypto_sign_seed_keypair(substr($bytes, 0, 32));
        $secret = sodium_crypto_sign_secretkey($pair);
        $public = sodium_crypto_sign_publickey($pair);
        if (strlen($bytes) === 64 && substr($bytes, 32) !== $public) {
            return null; // the file's public half does not match its seed
        }

        return ['secret' => $secret, 'public' => $public];
    }

    /** Signed legacy transaction: one System transfer of `lamports` from the key to `to`. */
    public static function transferTx(array $key, string $to, int $lamports, string $blockhash): string
    {
        $toBin = Decoder::b58decode($to);
        $bh = Decoder::b58decode($blockhash);
        if (strlen($toBin) !== 32 || strlen($bh) !== 32) {
            throw new \InvalidArgumentException('bad address or blockhash');
        }
        $message = "\x01\x00\x01"."\x03".$key['public'].$toBin.str_repeat("\x00", 32).$bh
            ."\x01"."\x02"."\x02\x00\x01"."\x0c".pack('V', 2).pack('P', $lamports);

        return "\x01".sodium_crypto_sign_detached($message, $key['secret']).$message;
    }
}
