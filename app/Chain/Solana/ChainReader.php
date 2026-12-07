<?php

namespace App\Chain\Solana;

/**
 * Reads Flovatar assets from Solana: Helius DAS when the RPC has it (listing by collection / owner, images), raw Core
 * accounts for the truth (owner, attributes, burned tombstones). Every result is in AssetData's shape.
 */
class ChainReader
{
    public function __construct(private SolanaRpc $rpc) {}

    public static function make(): self
    {
        return new self(SolanaRpc::make());
    }

    public function rpc(): SolanaRpc
    {
        return $this->rpc;
    }

    /** Live read of one asset by address (raw account; null = missing or burned). */
    public function asset(string $address): ?array
    {
        $acc = $this->rpc->accounts([$address])[$address] ?? null;

        return AssetData::fromAccount($address, $acc);
    }

    /**
     * Raw reads of many assets: [address => shape|null]. null = no account, or a burned tombstone, or not ours.
     *
     * @param  array<string>  $addresses
     */
    public function assets(array $addresses): array
    {
        $out = [];
        foreach ($this->rpc->accounts($addresses) as $addr => $acc) {
            $out[$addr] = AssetData::fromAccount($addr, $acc);
        }

        return $out;
    }

    /** Every asset of a collection (DAS pages, else getProgramAccounts on Core with the collection at offset 34). */
    public function collection(string $collection, int $maxPages = 50): array
    {
        $out = [];
        if ($this->rpc->hasDas()) {
            for ($page = 1; $page <= $maxPages; $page++) {
                $r = $this->rpc->call('getAssetsByGroup', ['groupKey' => 'collection', 'groupValue' => $collection, 'page' => $page, 'limit' => 1000], 40);
                foreach ((array) ($r['items'] ?? []) as $item) {
                    if ($a = AssetData::fromDas($item)) {
                        $out[$a['address']] = $a;
                    }
                }
                if (count((array) ($r['items'] ?? [])) < 1000) {
                    break;
                }
            }

            return $out;
        }
        $raw = $this->rpc->programAccounts((string) config('solana_chain.mpl_core'), [['memcmp' => ['offset' => 0, 'bytes' => '2']], ['memcmp' => ['offset' => 34, 'bytes' => $collection]]]);
        foreach ($raw as $addr => $data) {
            if ($a = AssetData::fromAccount($addr, ['owner' => config('solana_chain.mpl_core'), 'data' => $data])) {
                $out[$addr] = $a;
            }
        }

        return $out;
    }

    /** Assets of our collections held by a wallet (not the worn Flobits: those belong to the host's equip PDA). */
    public function wallet(string $owner): array
    {
        $out = [];
        $ours = Addresses::collections();
        if ($this->rpc->hasDas()) {
            for ($page = 1; $page <= 10; $page++) {
                $r = $this->rpc->call('getAssetsByOwner', ['ownerAddress' => $owner, 'page' => $page, 'limit' => 1000], 30);
                foreach ((array) ($r['items'] ?? []) as $item) {
                    if (($item['burnt'] ?? false) || ($item['interface'] ?? '') !== 'MplCoreAsset') {
                        continue;
                    }
                    if ($a = AssetData::fromDas($item)) {
                        $out[$a['address']] = $a;
                    }
                }
                if (count((array) ($r['items'] ?? [])) < 1000) {
                    break;
                }
            }
            // DAS keeps burned Core assets around: confirm with the raw accounts (owner too: DAS can lag a few seconds)
            if ($out) {
                $live = $this->assets(array_keys($out));
                foreach ($out as $addr => $a) {
                    $l = $live[$addr] ?? null;
                    if (! $l || $l['owner'] !== $owner) {
                        unset($out[$addr]);

                        continue;
                    }
                    $l['image'] = $a['image'];
                    $out[$addr] = $l;
                }
            }

            return $out;
        }
        // AssetV1 key (1) = '2' in base58, owner at offset 1
        foreach ($this->rpc->programAccounts((string) config('solana_chain.mpl_core'), [['memcmp' => ['offset' => 0, 'bytes' => '2']], ['memcmp' => ['offset' => 1, 'bytes' => $owner]]]) as $addr => $data) {
            $a = AssetData::fromAccount($addr, ['owner' => config('solana_chain.mpl_core'), 'data' => $data]);
            if ($a && isset($ours[$a['collection']])) {
                $out[$addr] = $a;
            }
        }

        return $out;
    }
}
