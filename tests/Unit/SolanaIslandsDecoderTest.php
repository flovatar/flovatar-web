<?php

namespace Tests\Unit;

use App\Services\SolanaIslands\Art;
use App\Services\SolanaIslands\Decoder;
use App\Services\SolanaIslands\Pda;
use App\Services\SolanaIslands\TxGuard;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/**
 * Asteroid Islands on Solana: byte decoders, PDAs and the /send guard against REAL devnet accounts and a real signed
 * transaction (tests/Fixtures/sol-islands-devnet.json, captured from the islands devnet instance).
 */
class SolanaIslandsDecoderTest extends TestCase
{
    private const PROGRAM = 'FH1QbyfWsJkmamkuTx9iYRyAKaWn6qnYhRDEvZwcvJv6';

    private static function fx(): array
    {
        return json_decode((string) file_get_contents(__DIR__.'/../Fixtures/sol-islands-devnet.json'), true);
    }

    private static function data(string $name): string
    {
        return base64_decode(self::fx()['accounts'][$name]['data']);
    }

    public function test_base58_round_trip_and_address_check(): void
    {
        foreach (['11111111111111111111111111111111', self::PROGRAM, 'CoREENxT6tW1HoK8ypY1SxRMZTcVPm7R94rH4PZNhX7d'] as $a) {
            $this->assertSame(32, strlen(Decoder::b58decode($a)));
            $this->assertSame($a, Decoder::b58encode(Decoder::b58decode($a)));
            $this->assertTrue(Decoder::isAddress($a));
        }
        $this->assertFalse(Decoder::isAddress('0x2c6a4c4342aeca55'));
        $this->assertFalse(Decoder::isAddress('1111'));
        $this->assertFalse(Decoder::isAddress(null));
    }

    public function test_pdas_match_the_deployed_accounts(): void
    {
        $fx = self::fx()['accounts'];
        $this->assertSame($fx['config']['address'], Pda::find(['config'], self::PROGRAM)[0]);
        $this->assertSame($fx['template79']['address'], Pda::find(['template', pack('V', 79)], self::PROGRAM)[0]);
        $this->assertSame($fx['island1']['address'], Pda::find(['island', Decoder::b58decode('DCVxDR76PsgsS9hZ2ionD64jsoZwZorcwhxgey5F8vYm')], self::PROGRAM)[0]);
        $this->assertSame($fx['istate1']['address'], Pda::find(['istate', Decoder::b58decode($fx['island1']['address'])], self::PROGRAM)[0]);
        // voucher asset = ["asset", 2, flow_id] under the portal flovatar instance
        $this->assertSame($fx['voucher']['address'], Pda::find(['asset', chr(2), pack('P', 910000007)], '5x55XNDyeCaLyjyU8Snb3Amk5m8go6dEewsi7K5Roi5K')[0]);
    }

    public function test_config(): void
    {
        $c = Decoder::config(self::data('config'));
        $this->assertSame(0, $c['paused']);
        $this->assertSame('3HpAwe1LEVgExEi9W6DrUcxVxAUjgdvCSSuGBMGrRbeh', $c['voucherCollection']);
        $this->assertSame([69, 70, 71], $c['deedTemplates']);
        $this->assertSame('K313/', $c['designationPrefix']);
        $this->assertSame('https://solana.flovatar.com/islands/meta/', $c['uriBase']);
        $this->assertSame([3, 6, 10], $c['premiumSlots']);
        $this->assertSame(['sky', 'fx', 'display'], Decoder::layerNames($c['sharedLayers']));
        $this->assertSame(['sky', 'fx'], Decoder::layerNames($c['mutableLayers']));
        $this->assertSame(['epic', 'legendary'], Decoder::rarities($c['tintRarities']));
        $colls = array_column(array_filter($c['rules'], fn ($r) => $r['list'] === 0 && $r['allowed']), 'collection');
        $this->assertContains('GrrGfMfdi73js8m5xzKymEK78GUp1ndzMmGka4X4SUmg', $colls);
        $this->assertContains('DdbMS4xS8fE5wyjjn7BtV11n3kA2A7ck4RG9dZR7pWoe', $colls);
        $this->expectException(InvalidArgumentException::class);
        Decoder::config(self::data('template79'));
    }

    public function test_template(): void
    {
        $t = Decoder::template(self::data('template79'));
        $this->assertSame(['id' => 79, 'layer' => 'base', 'rarity' => 'common', 'enabled' => true, 'size' => 26430], array_intersect_key($t, array_flip(['id', 'layer', 'rarity', 'enabled', 'size'])));
        $this->assertSame('c0d25185b7519e13aabc5e17bbd65b7bfad664bf91793dddcf6140ec8f8129b0', $t['sha256']);
        $this->assertSame(hash('sha256', 'abc'), Art::chainHash('abc', ''));
        $this->assertSame(hash('sha256', hash('sha256', 'a', true).hash('sha256', 'b', true)), Art::chainHash('a', 'b'));
    }

    public function test_island_state_and_resident_status(): void
    {
        $s = Decoder::islandState(self::data('istate1'));
        $this->assertSame(1, $s['serial']);
        $this->assertSame('common', $s['rarity']);
        $this->assertSame(1, $s['deedCount']);
        $this->assertSame(['910000001'], $s['deedIds']);
        $this->assertSame('E2E Outpost', $s['name']);
        $this->assertSame(79, $s['layers']['base']);
        $this->assertSame(97, $s['layers']['display']);
        $this->assertSame(self::fx()['accounts']['island1']['address'], $s['asset']);
        $slots = array_column($s['residents'], 'slot');
        $this->assertContains('P1', $slots);
        $cfg = Decoder::config(self::data('config'));
        $island = Decoder::coreAsset(self::data('island1'));
        $p1 = $s['residents'][array_search('P1', $slots, true)];
        $this->assertSame('3NqeJT9mEQoVzmaV3B1XZA4nRtqyCDg8XTEnFhxLBCVF', $p1['asset']);
        $flovatar = Decoder::coreAsset(self::data('flovatarTest'));
        $this->assertSame('valid', Decoder::residentStatus($cfg, $s, $island['owner'], $p1, $flovatar));
        $this->assertSame('not-owned', Decoder::residentStatus($cfg, $s, $island['owner'], $p1, ['owner' => 'Someone1111111111111111111111111111111111111'] + $flovatar));
        $this->assertSame('not-owned', Decoder::residentStatus($cfg, $s, $island['owner'], $p1, null));
        $this->assertSame('island-owner-changed', Decoder::residentStatus($cfg, $s, 'NewOwner11111111111111111111111111111111111', $p1, $flovatar));
        $this->assertSame('type-not-allowed', Decoder::residentStatus($cfg, $s, $island['owner'], $p1, ['group' => 'NotAFlovatar1111111111111111111111111111111'] + $flovatar));
        $this->assertSame('slot-invalid', Decoder::residentStatus($cfg, $s, $island['owner'], ['slotKind' => 0, 'slotIndex' => 4] + $p1, $flovatar));
    }

    public function test_core_assets_with_attributes(): void
    {
        $v = Decoder::coreAsset(self::data('voucher'));
        $this->assertSame('A4K8xriGFToMLSkBq2kYsEriEQX2THzgCzF3SuJYD8Dy', $v['owner']);
        $this->assertSame('3HpAwe1LEVgExEi9W6DrUcxVxAUjgdvCSSuGBMGrRbeh', $v['group']);
        $this->assertSame(['flow_id' => '910000007', 'template_id' => '69'], $v['attributes']);
        $f = Decoder::coreAsset(self::data('flovatarMig'));
        $this->assertSame('DdbMS4xS8fE5wyjjn7BtV11n3kA2A7ck4RG9dZR7pWoe', $f['group']);
        $this->assertSame('6528', $f['attributes']['flow_id']);
        $i = Decoder::coreAsset(self::data('island1'));
        $this->assertSame('3NADGkzaW17ASTdJjQ3SesYy9ffLPoATtW4jwQGGPFYH', $i['group']);
        $this->assertStringStartsWith('Asteroid K313/0001', $i['name']);
        $this->assertSame('https://solana.flovatar.com/islands/meta/1.json', $i['uri']);
        $this->assertNull(Decoder::coreAsset("\x00"));
        $this->assertNull(Decoder::coreAsset(substr(self::data('voucher'), 0, 40)));
    }

    public function test_send_guard_accepts_a_real_islands_transaction(): void
    {
        $wire = base64_decode(self::fx()['signedSetLayerTx']['wire']);
        $r = TxGuard::check($wire, self::PROGRAM);
        $this->assertSame('0', $r['version']);
        $this->assertSame('H5aGBsaJn4pR5igvBddRKvfd4sktRpQHCZgAvtFNwF1C', $r['payer']);
        $this->assertSame(self::fx()['signedSetLayerTx']['signature'], $r['signatures'][0]);
        $this->assertSame(['ComputeBudget111111111111111111111111111111', self::PROGRAM], $r['programs']);
    }

    public function test_send_guard_refusals(): void
    {
        $wire = base64_decode(self::fx()['signedSetLayerTx']['wire']);
        $refused = function (string $w, string $why, string $program = self::PROGRAM) {
            try {
                TxGuard::check($w, $program);
                $this->fail('accepted: '.$why);
            } catch (InvalidArgumentException $e) {
                $this->assertMatchesRegularExpression('/'.$why.'/', $e->getMessage());
            }
        };
        // another program id: its instructions are "outside the islands program"
        $refused($wire, 'outside the islands program', '5x55XNDyeCaLyjyU8Snb3Amk5m8go6dEewsi7K5Roi5K');
        // a tampered message: the signature no longer verifies
        $t = $wire;
        $t[strlen($t) - 3] = chr(ord($t[strlen($t) - 3]) ^ 1); // inside the last instruction's data
        $refused($t, 'does not verify|truncated|trailing');
        // unsigned (zero signature)
        $u = substr($wire, 0, 1).str_repeat("\0", 64).substr($wire, 65);
        $refused($u, 'does not verify');
        // a lookup table entry appended (v0 lookups count ≠ 0) → refused before signatures
        $refused($wire."\x01", 'lookup tables|trailing');
        $refused(str_repeat('x', 1300), 'size');
        $refused('', 'size');
    }
}
