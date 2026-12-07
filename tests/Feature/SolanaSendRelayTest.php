<?php

namespace Tests\Feature;

use App\Chain\Solana\SendRelay;
use App\Chain\Solana\TxGuard;
use App\Services\SolanaIslands\Decoder;
use App\Services\SolanaIslands\RpcError;
use App\Services\SolanaIslands\TxGuard as IslandsTxGuard;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * Server side of the slow-wallet send flow (App\Chain\Solana\SendRelay, docs/SOLANA-SITE.md §Sending): skipPreflight +
 * maxRetries, a "Blockhash not found" preflight retried without preflight, re-broadcasts with their own budget, and the
 * wallet guard programs (Phantom's Lighthouse) accepted NEXT TO our instructions only.
 */
class SolanaSendRelayTest extends TestCase
{
    private const FUB = '83hJbmm6erKXeBHMLk6XNDLnzFTfUzJW3KUUPkKAEXHz';

    protected function setUp(): void
    {
        parent::setUp();
        config(['cache.default' => 'array']);
        Cache::flush();
    }

    /** signed legacy tx of one payer calling each of $programs once */
    private static function tx(array $programs): string
    {
        $kp = sodium_crypto_sign_keypair();
        $pk = sodium_crypto_sign_publickey($kp);
        $keys = array_values(array_unique($programs));
        $msg = chr(1).chr(0).chr(count($keys)).chr(1 + count($keys)).$pk.implode('', array_map(fn ($p) => Decoder::b58decode($p), $keys)).str_repeat("\x07", 32)
            .chr(count($programs));
        foreach ($programs as $p) {
            $msg .= chr(1 + array_search($p, $keys, true)).chr(1).chr(0).chr(1)."\x01";
        }

        return chr(1).sodium_crypto_sign_detached($msg, sodium_crypto_sign_secretkey($kp)).$msg;
    }

    public function test_send_skips_preflight_by_default_with_max_retries(): void
    {
        $calls = [];
        $wire = self::tx([self::FUB]);
        $sig = SendRelay::send(function ($m, $p) use (&$calls) { $calls[] = [$m, $p]; return 'SIG1'; }, $wire);
        $this->assertSame('SIG1', $sig);
        $this->assertSame('sendTransaction', $calls[0][0]);
        $this->assertSame(base64_encode($wire), $calls[0][1][0]);
        $this->assertSame(['encoding' => 'base64', 'skipPreflight' => true, 'preflightCommitment' => 'confirmed', 'maxRetries' => 5], $calls[0][1][1]);
        $this->assertTrue(SendRelay::seen(SendRelay::signatureOf($wire)), 'an accepted tx is remembered (re-broadcasts)');
    }

    public function test_preflight_blockhash_not_found_is_sent_without_preflight_and_returns_the_signature(): void
    {
        $calls = [];
        $call = function ($m, $p) use (&$calls) {
            $calls[] = $p[1]['skipPreflight'];
            if (! $p[1]['skipPreflight']) {
                $e = new RpcError('Transaction simulation failed: Blockhash not found');
                $e->data = ['err' => 'BlockhashNotFound', 'logs' => []];
                throw $e;
            }

            return 'SIG2';
        };
        $this->assertSame('SIG2', SendRelay::send($call, self::tx([self::FUB]), false));
        $this->assertSame([false, true], $calls);

        // any other preflight failure is the transaction's own problem: reported, not retried
        $calls = [];
        $fail = function ($m, $p) use (&$calls) {
            $calls[] = 1;
            $e = new RpcError('Transaction simulation failed: Error processing Instruction 0: custom program error: 0x1');
            throw $e;
        };
        try {
            SendRelay::send($fail, self::tx([self::FUB]), false);
            $this->fail('a program error was retried');
        } catch (RpcError $e) {
            $this->assertStringContainsString('custom program error', $e->getMessage());
        }
        $this->assertCount(1, $calls);
    }

    public function test_signature_of_and_rate_limit_keys(): void
    {
        $wire = self::tx([self::FUB]);
        $sig = SendRelay::signatureOf($wire);
        $this->assertSame(Decoder::b58encode(substr($wire, 1, 64)), $sig);
        $this->assertNull(SendRelay::signatureOf(chr(1).str_repeat("\0", 64).'x'), 'unsigned');
        $this->assertNull(SendRelay::signatureOf('short'));

        $req = Request::create('/sol/api/send', 'POST', ['tx' => base64_encode($wire)], [], [], ['REMOTE_ADDR' => '203.0.113.9']);
        $new = SendRelay::limit($req);
        $this->assertSame(SendRelay::NEW_PER_MINUTE, $new->maxAttempts);
        $this->assertStringStartsWith('new:', $new->key);
        SendRelay::remember($sig);
        $again = SendRelay::limit($req);
        $this->assertSame(SendRelay::AGAIN_PER_MINUTE, $again->maxAttempts);
        $this->assertSame('again:'.$sig, $again->key);
        // islands/market relays post {transaction}
        $req2 = Request::create('/islands/api/send', 'POST', ['transaction' => base64_encode($wire)]);
        $this->assertSame('again:'.$sig, SendRelay::limit($req2)->key);
    }

    public function test_wallet_guard_instructions_only_next_to_ours(): void
    {
        $lh = SendRelay::LIGHTHOUSE;
        $cb = TxGuard::COMPUTE_BUDGET;
        // site relay guard (App\Chain\Solana\TxGuard)
        TxGuard::check(self::tx([$cb, self::FUB, $lh]), [self::FUB], SendRelay::WALLET_GUARDS);
        foreach ([[[$lh], 'no allowed instruction'], [[self::FUB, $lh], 'allowed programs', []]] as $case) {
            try {
                TxGuard::check(self::tx($case[0]), [self::FUB], $case[2] ?? SendRelay::WALLET_GUARDS);
                $this->fail('accepted '.implode(',', $case[0]));
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString($case[1], $e->getMessage());
            }
        }
        // islands / market relay guard (App\Services\SolanaIslands\TxGuard)
        IslandsTxGuard::check(self::tx([self::FUB, $lh]), self::FUB, SendRelay::WALLET_GUARDS);
        foreach ([[[$lh], SendRelay::WALLET_GUARDS, 'no islands instruction'], [[self::FUB, $lh], [], 'outside the islands program']] as [$progs, $guards, $msg]) {
            try {
                IslandsTxGuard::check(self::tx($progs), self::FUB, $guards);
                $this->fail('islands guard accepted '.implode(',', $progs));
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString($msg, $e->getMessage());
            }
        }
    }
}
