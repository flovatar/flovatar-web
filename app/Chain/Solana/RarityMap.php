<?php

namespace App\Chain\Solana;

use App\Services\SolanaIslands\Pda;
use Illuminate\Support\Facades\Cache;

/**
 * The builders program's rarity map ["raritymap"] (fs-builders builders.rs RarityMap: the catmap header, 46 B, then one
 * byte per template id: 1 common, 2 rare, 3 epic, 4 legendary). It is what the program checks boosts / kits against, so
 * the builder UI takes a Flobit's rarity from it (the server's template table can lack it: testnet's old kit templates
 * have no rarity). Instances without a map (the portal instance) answer null for every template.
 */
class RarityMap
{
    public const HEADER = 46;

    public const NAMES = [1 => 'common', 2 => 'rare', 3 => 'epic', 4 => 'legendary'];

    public function __construct(private string $entries) {}

    public static function address(?string $program = null): string
    {
        $program = $program ?: Addresses::program();

        return Cache::rememberForever('sol-pda:raritymap:'.$program, fn () => Pda::find(['raritymap'], $program)[0]);
    }

    public static function decode(string $data): self
    {
        if (strlen($data) < self::HEADER) {
            return new self('');
        }
        $count = unpack('V', substr($data, 8, 4))[1];

        return new self(substr($data, self::HEADER, $count));
    }

    /** The on-chain map of an instance (cached 5 min); empty when the program has none. */
    public static function load(?SolanaRpc $rpc = null, ?string $program = null): self
    {
        $program = $program ?: Addresses::program();
        $addr = self::address($program);
        $raw = Cache::remember('sol-chain:raritymap:'.$addr, 300, function () use ($rpc, $addr, $program) {
            $acc = ($rpc ?? SolanaRpc::make())->accounts([$addr])[$addr] ?? null;

            return $acc && $acc['owner'] === $program ? base64_encode($acc['data']) : '';
        });

        return $raw === '' ? new self('') : self::decode(base64_decode($raw));
    }

    public function rarity(int|string|null $templateId): ?string
    {
        $t = (int) $templateId;
        if ($t < 1 || $t > strlen($this->entries)) {
            return null;
        }

        return self::NAMES[ord($this->entries[$t - 1])] ?? null;
    }
}
