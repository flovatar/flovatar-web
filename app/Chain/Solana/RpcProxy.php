<?php

namespace App\Chain\Solana;

use App\Http\Controllers\Solana\ApiController;
use App\Services\SolanaIslands\Decoder;
use App\Support\SolFub;
use InvalidArgumentException;

/**
 * Policy of the browser JSON-RPC proxy (POST /sol/rpc, config/solana_rpc_proxy.php, docs/SOLANA-SITE.md §RPC proxy):
 * which methods pass, with which parameters, and which programs a simulated / sent transaction may call.
 *
 * Every allowed method has its parameters REBUILT here (known config keys only, typed, capped), so nothing the page did
 * not need reaches the keyed RPC. Refusals throw InvalidArgumentException (message shown to the caller).
 *
 * Programs:
 *   - transactions (simulateTransaction / sendTransaction): every instruction calls one of programs()[0] (the site relay's
 *     programs + the FUB + the islands program) or a helper of programs()[1] (Token-2022, Associated Token, System,
 *     Ed25519 where the builders allow it) or ComputeBudget, with at least one non-helper instruction, no lookup table,
 *     ≤ 1,232 bytes (App\Chain\Solana\TxGuard). sendTransaction must also carry valid signatures.
 *   - getProgramAccounts: our own programs with at least one memcmp filter; mpl-core only with a memcmp that pins a
 *     32-byte key (e.g. the owner at offset 1), never a scan of a whole foreign program.
 */
class RpcProxy
{
    /** read methods the Solana host's pages use (audit: resources/js/solfub/*, web3.js Connection) */
    public const READ_METHODS = [
        'getGenesisHash', 'getLatestBlockhash', 'getMinimumBalanceForRentExemption', 'getFeeForMessage',
        'getBalance', 'getAccountInfo', 'getMultipleAccounts', 'getProgramAccounts', 'getTokenAccountsByOwner',
        'getSignatureStatuses', 'getSignaturesForAddress', 'getTransaction', 'simulateTransaction',
        'getBlockHeight', 'isBlockhashValid', // expiry checks of slow wallets (resources/js/sol-wallet/send.mjs)
    ];

    public const SEND_METHODS = ['sendTransaction'];

    public const SYSTEM = '11111111111111111111111111111111';

    private const COMMITMENTS = ['processed', 'confirmed', 'finalized'];

    private const ENCODINGS = ['base64', 'base58', 'jsonParsed', 'base64+zstd', 'json'];

    private const TOKEN_PROGRAMS = ['TokenkegQfeZyiNwAJbNbGKPFXCWuBvf9Ss623VQ5DA', 'TokenzQdBNbLqP5VEhdkAS6EPFLC1PHnBqCXEpPxuEb'];

    public static function methods(): array
    {
        return array_merge(self::READ_METHODS, self::SEND_METHODS);
    }

    /** Programs this site owns (FUB, islands, flovatar instances, builders): readable with any memcmp filter. */
    public static function ownPrograms(): array
    {
        $list = Addresses::programs();
        if (config('solana_builders.enabled')) {
            $list[] = (string) config('solana_builders.program');
        }
        if (SolFub::active()) {
            $list[] = (string) config('solfub.program_id');
        }
        if (config('solana_islands.enabled')) {
            $list[] = (string) config('solana_islands.program');
        }

        return array_values(array_unique(array_filter($list, fn ($p) => self::isKey($p))));
    }

    /** @return array{0: string[], 1: string[]} [programs a tx may be FOR, helper programs next to them] */
    public static function programs(): array
    {
        [$main, $helpers] = ApiController::relayPrograms();
        $main = array_merge($main, self::ownPrograms());
        $helpers = array_merge($helpers, [(string) config('solana_builders.token_program', self::TOKEN_PROGRAMS[1]),
            (string) config('solana_builders.ata_program', 'ATokenGPvbdGVxr1b2hvZbsiqW5xWH25efTNsLJA8knL'), self::SYSTEM]);
        $main = array_values(array_unique(array_filter($main, fn ($p) => self::isKey($p))));

        return [$main, array_values(array_diff(array_unique(array_filter($helpers, fn ($p) => self::isKey($p))), $main))];
    }

    /**
     * Validate + rebuild the params of one call.
     *
     * @return array{0: array, 1: int} [params to forward, timeout seconds]
     */
    public static function params(string $method, mixed $params): array
    {
        if (! in_array($method, self::methods(), true)) {
            throw new InvalidArgumentException('method not allowed');
        }
        if ($params === null) {
            $params = [];
        }
        if (! is_array($params) || ! array_is_list($params)) {
            throw new InvalidArgumentException('params must be an array');
        }
        $t = (int) config('solana_rpc_proxy.timeout', 20);
        $p = $params;

        switch ($method) {
            case 'getGenesisHash':
                return [[], $t];
            case 'getLatestBlockhash':
                return [self::opt($p, 0, ['commitment', 'minContextSlot']), $t];
            case 'getBlockHeight':
                return [self::opt($p, 0, ['commitment', 'minContextSlot']), $t];
            case 'isBlockhashValid':
                return [array_merge([self::key($p[0] ?? null)], self::opt($p, 1, ['commitment', 'minContextSlot'])), $t];
            case 'getMinimumBalanceForRentExemption':
                return [array_merge([self::int($p[0] ?? null, 0, 10_485_760, 'size')], self::opt($p, 1, ['commitment'])), $t];
            case 'getFeeForMessage':
                return [array_merge([self::b64($p[0] ?? null, 1232, 'message')], self::opt($p, 1, ['commitment', 'minContextSlot'])), $t];
            case 'getBalance':
                return [array_merge([self::key($p[0] ?? null)], self::opt($p, 1, ['commitment', 'minContextSlot'])), $t];
            case 'getAccountInfo':
                return [array_merge([self::key($p[0] ?? null)], self::opt($p, 1, ['commitment', 'encoding', 'dataSlice', 'minContextSlot'])), $t];
            case 'getMultipleAccounts':
                $keys = $p[0] ?? null;
                if (! is_array($keys) || ! array_is_list($keys) || count($keys) < 1 || count($keys) > (int) config('solana_rpc_proxy.max_keys', 100)) {
                    throw new InvalidArgumentException('1 to '.(int) config('solana_rpc_proxy.max_keys', 100).' accounts per call');
                }

                return [array_merge([array_map(fn ($k) => self::key($k), $keys)], self::opt($p, 1, ['commitment', 'encoding', 'dataSlice', 'minContextSlot'])), $t];
            case 'getProgramAccounts':
                return [self::programAccounts($p), max($t, 30)];
            case 'getTokenAccountsByOwner':
                $f = $p[1] ?? null;
                if (! is_array($f) || count($f) !== 1 || ! (isset($f['mint']) || isset($f['programId']))) {
                    throw new InvalidArgumentException('filter by mint or programId');
                }
                $filter = isset($f['mint']) ? ['mint' => self::key($f['mint'])] : ['programId' => self::key($f['programId'])];
                if (isset($filter['programId']) && ! in_array($filter['programId'], self::TOKEN_PROGRAMS, true)) {
                    throw new InvalidArgumentException('programId must be a token program');
                }

                return [array_merge([self::key($p[0] ?? null), (object) $filter], self::opt($p, 2, ['commitment', 'encoding', 'dataSlice', 'minContextSlot'])), $t];
            case 'getSignatureStatuses':
                $sigs = $p[0] ?? null;
                $max = (int) config('solana_rpc_proxy.max_signatures', 256);
                if (! is_array($sigs) || ! array_is_list($sigs) || count($sigs) < 1 || count($sigs) > $max) {
                    throw new InvalidArgumentException('1 to '.$max.' signatures per call');
                }

                return [array_merge([array_map(fn ($s) => self::sig($s), $sigs)], self::opt($p, 1, ['searchTransactionHistory'])), $t];
            case 'getSignaturesForAddress':
                return [array_merge([self::key($p[0] ?? null)], self::opt($p, 1, ['commitment', 'limit', 'before', 'until', 'minContextSlot'])), $t];
            case 'getTransaction':
                return [array_merge([self::sig($p[0] ?? null)], self::opt($p, 1, ['commitment', 'encoding', 'maxSupportedTransactionVersion'])), $t];
            case 'simulateTransaction':
            case 'sendTransaction':
                return [self::transaction($method, $p), $t];
        }
        throw new InvalidArgumentException('method not allowed'); // @codeCoverageIgnore
    }

    /** simulate (programs only; the page simulates unsigned txs) / send (programs + signatures) */
    private static function transaction(string $method, array $p): array
    {
        $send = $method === 'sendTransaction';
        $cfg = $p[1] ?? [];
        if (! is_array($cfg) || ($cfg['encoding'] ?? null) !== 'base64') {
            throw new InvalidArgumentException('transactions must be base64 encoded');
        }
        $wire = base64_decode(self::b64($p[0] ?? null, 1644, 'transaction'), true);
        [$main, $helpers] = self::programs();
        // (a wallet's own guard instructions — Phantom's Lighthouse — may sit next to ours: SendRelay::WALLET_GUARDS)
        TxGuard::check((string) $wire, $main, array_merge($helpers, SendRelay::WALLET_GUARDS), $send);
        $keys = $send ? ['encoding', 'skipPreflight', 'preflightCommitment', 'maxRetries', 'minContextSlot']
            : ['encoding', 'commitment', 'sigVerify', 'replaceRecentBlockhash', 'minContextSlot', 'innerInstructions'];
        $out = self::cfg($cfg, $keys);
        if ($send && ! isset($out->skipPreflight)) {
            // pages simulate before the wallet; a slow wallet's fresh blockhash may be unknown to the preflight node
            $out->skipPreflight = true;
        }
        if ($send && ! isset($out->maxRetries)) {
            $out->maxRetries = 5;
        }

        return [base64_encode((string) $wire), $out];
    }

    private static function programAccounts(array $p): array
    {
        $program = self::key($p[0] ?? null);
        $cfg = $p[1] ?? null;
        $filters = is_array($cfg) ? ($cfg['filters'] ?? null) : null;
        $max = (int) config('solana_rpc_proxy.max_filters', 4);
        if (! is_array($filters) || ! array_is_list($filters) || count($filters) < 1 || count($filters) > $max) {
            throw new InvalidArgumentException('getProgramAccounts needs 1 to '.$max.' filters');
        }
        $own = in_array($program, self::ownPrograms(), true);
        if (! $own && $program !== (string) config('solana_chain.mpl_core')) {
            throw new InvalidArgumentException('getProgramAccounts is limited to this site\'s programs');
        }
        $out = [];
        $memcmp = 0;
        $pinsKey = false;
        foreach ($filters as $f) {
            if (is_array($f) && isset($f['dataSize']) && count($f) === 1) {
                $out[] = (object) ['dataSize' => self::int($f['dataSize'], 0, 10_485_760, 'dataSize')];

                continue;
            }
            $m = is_array($f) && count($f) === 1 ? ($f['memcmp'] ?? null) : null;
            if (! is_array($m) || ! is_string($m['bytes'] ?? null) || ! in_array($m['encoding'] ?? 'base58', ['base58', 'base64'], true)) {
                throw new InvalidArgumentException('filters: memcmp {offset, bytes} or dataSize only');
            }
            $enc = $m['encoding'] ?? 'base58';
            $raw = $enc === 'base64' ? base64_decode($m['bytes'], true) : self::b58($m['bytes']);
            if ($raw === false || $raw === null || $raw === '' || strlen($raw) > 128) {
                throw new InvalidArgumentException('filters: bad memcmp bytes');
            }
            $pinsKey = $pinsKey || strlen($raw) === 32;
            $memcmp++;
            $mc = ['offset' => self::int($m['offset'] ?? null, 0, 10_485_760, 'offset'), 'bytes' => $m['bytes']];
            if (isset($m['encoding'])) {
                $mc['encoding'] = $enc;
            }
            $out[] = (object) ['memcmp' => (object) $mc];
        }
        if ($memcmp < 1) {
            throw new InvalidArgumentException('getProgramAccounts needs a memcmp filter');
        }
        if (! $own && ! $pinsKey) {
            throw new InvalidArgumentException('mpl-core accounts only by a 32-byte key (e.g. the owner)');
        }
        $c = self::cfg($cfg, ['commitment', 'encoding', 'dataSlice', 'minContextSlot', 'withContext']);
        $c->filters = $out;

        return [$program, $c];
    }

    // ------------------------------------------------------------------------------------------------ value checks

    /** optional config object at $i (absent → nothing) */
    private static function opt(array $p, int $i, array $keys): array
    {
        if (count($p) > $i + 1) {
            throw new InvalidArgumentException('too many params');
        }
        if (! array_key_exists($i, $p) || $p[$i] === null) {
            return [];
        }
        if (! is_array($p[$i]) || ($p[$i] !== [] && array_is_list($p[$i]))) {
            throw new InvalidArgumentException('config must be an object');
        }

        return [self::cfg($p[$i], $keys)];
    }

    /** known keys only, typed; JSON object even when empty */
    private static function cfg(array $c, array $keys): object
    {
        $out = [];
        foreach ($keys as $k) {
            if (! array_key_exists($k, $c) || $c[$k] === null) {
                continue;
            }
            $v = $c[$k];
            $out[$k] = match ($k) {
                'commitment', 'preflightCommitment' => in_array($v, self::COMMITMENTS, true) ? $v : throw new InvalidArgumentException('bad '.$k),
                'encoding' => in_array($v, self::ENCODINGS, true) ? $v : throw new InvalidArgumentException('bad encoding'),
                'dataSlice' => is_array($v) ? (object) ['offset' => self::int($v['offset'] ?? null, 0, 10_485_760, 'dataSlice'), 'length' => self::int($v['length'] ?? null, 0, 10_485_760, 'dataSlice')]
                    : throw new InvalidArgumentException('bad dataSlice'),
                'minContextSlot' => self::int($v, 0, PHP_INT_MAX, $k),
                'limit' => self::int($v, 1, 1000, $k),
                'maxRetries' => self::int($v, 0, 5, $k),
                'maxSupportedTransactionVersion' => self::int($v, 0, 0, $k),
                'before', 'until' => self::sig($v),
                default => is_bool($v) ? $v : throw new InvalidArgumentException('bad '.$k), // flags
            };
        }

        return (object) $out;
    }

    private static function int(mixed $v, int $min, int $max, string $what): int
    {
        if (! is_int($v) || $v < $min || $v > $max) {
            throw new InvalidArgumentException('bad '.$what);
        }

        return $v;
    }

    private static function b64(mixed $v, int $maxBytes, string $what): string
    {
        $raw = is_string($v) && strlen($v) <= (int) ceil($maxBytes / 3) * 4 ? base64_decode($v, true) : false;
        if ($raw === false || $raw === '' || strlen($raw) > $maxBytes) {
            throw new InvalidArgumentException('bad '.$what);
        }

        return $v;
    }

    public static function isKey(mixed $v): bool
    {
        return is_string($v) && preg_match('/^[1-9A-HJ-NP-Za-km-z]{32,44}$/', $v) === 1 && strlen((string) self::b58($v)) === 32;
    }

    private static function key(mixed $v): string
    {
        if (! self::isKey($v)) {
            throw new InvalidArgumentException('bad address');
        }

        return $v;
    }

    private static function sig(mixed $v): string
    {
        if (! is_string($v) || preg_match('/^[1-9A-HJ-NP-Za-km-z]{64,90}$/', $v) !== 1) {
            throw new InvalidArgumentException('bad signature');
        }

        return $v;
    }

    private static function b58(string $s): ?string
    {
        if (preg_match('/^[1-9A-HJ-NP-Za-km-z]{1,180}$/', $s) !== 1) {
            return null;
        }
        try {
            return Decoder::b58decode($s);
        } catch (\Throwable $e) {
            return null;
        }
    }
}
