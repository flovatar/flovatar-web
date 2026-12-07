<?php

namespace App\Chain\Solana;

use Illuminate\Support\Facades\Cache;

/**
 * The typed-slot category map of the flovatar program (PDA ["catmap"], docs/EQUIP-SLOTS.md):
 * [8 disc][count u32][locked u8][bump u8][digest 32] then count × (category u8, series u8); entry i = template id i + 1.
 * Category codes: accessory 8, hat 9, eyeglasses 10, background 11 (every other code fits no slot).
 */
class CategoryMap
{
    public const HEADER = 46;

    /** @param string $entries raw (category, series) pairs */
    public function __construct(public readonly string $entries = '', public readonly bool $locked = false, public readonly bool $present = true) {}

    public static function decode(string $data): self
    {
        if (strlen($data) < self::HEADER) {
            return new self('', false, false);
        }
        $count = unpack('V', $data, 8)[1];

        return new self(substr($data, self::HEADER, 2 * $count), ord($data[12]) === 1);
    }

    /** The on-chain map (cached 5 min; entries are append-only, so a stale copy only misses brand-new templates). */
    public static function load(?SolanaRpc $rpc = null, ?string $program = null): self
    {
        $program = $program ?: Addresses::program();
        $addr = Addresses::catmap($program);
        $raw = Cache::remember('sol-chain:catmap:'.$addr, 300, function () use ($rpc, $addr, $program) {
            $acc = ($rpc ?? SolanaRpc::make())->accounts([$addr])[$addr] ?? null;

            return $acc && $acc['owner'] === $program ? base64_encode($acc['data']) : '';
        });

        return $raw === '' ? new self('', false, false) : self::decode(base64_decode($raw));
    }

    public function count(): int
    {
        return intdiv(strlen($this->entries), 2);
    }

    /** @return array{category: int, series: int}|null */
    public function template(int|string|null $templateId): ?array
    {
        $t = (int) $templateId;
        if ($t < 1 || $t > $this->count()) {
            return null;
        }
        $o = ($t - 1) * 2;

        return ['category' => ord($this->entries[$o]), 'series' => ord($this->entries[$o + 1])];
    }

    /** Slot name of a template ('accessory' | 'hat' | 'eyeglasses' | 'background') or null when it fits no slot. */
    public function slot(int|string|null $templateId): ?string
    {
        $c = $this->template($templateId);

        return $c ? (config('solana_chain.slots')[$c['category']] ?? null) : null;
    }

    /**
     * Can this Flobit template be worn by that host (program rules: slot exists on the host kind, series matches)?
     * Returns null when it can, else the program's error name.
     */
    public function wearError(int|string|null $templateId, string $hostKind, int $hostSeries = 1): ?string
    {
        $c = $this->template($templateId);
        if (! $c) {
            return 'UnknownTemplate';
        }
        if (! in_array($c['category'], (array) (config('solana_chain.host_slots')[$hostKind] ?? []), true)) {
            return 'NotWearable';
        }
        $want = $hostKind === 'flovatar' ? $hostSeries : 1;

        return $c['series'] === $want ? null : 'WrongSeries';
    }
}
