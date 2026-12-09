<?php

namespace App\Chain\Solana;

use App\Services\SolanaIslands\Decoder;

/**
 * One shape for a Flovatar Core asset, whether it comes from Helius DAS or from the raw account (Decoder::coreAsset):
 *  address, kind, flow_id (string), collection, owner, name, attributes [key => value], template_id, series, json_uri,
 *  image, burnt, equipped [flobit flow id (string) => template id (int)] (host attributes "eq:<id>" = "<template>").
 */
class AssetData
{
    public static function fromDas(array $item): ?array
    {
        $collection = null;
        foreach ((array) ($item['grouping'] ?? []) as $g) {
            if (($g['group_key'] ?? '') === 'collection') {
                $collection = (string) $g['group_value'];
            }
        }
        $attrs = [];
        foreach ((array) ($item['plugins']['attributes']['data']['attribute_list'] ?? []) as $a) {
            if (isset($a['key'])) {
                $attrs[(string) $a['key']] = (string) ($a['value'] ?? '');
            }
        }

        return self::shape(
            (string) ($item['id'] ?? ''),
            $collection,
            (string) ($item['ownership']['owner'] ?? ''),
            (string) ($item['content']['metadata']['name'] ?? ''),
            (string) ($item['content']['json_uri'] ?? ''),
            $attrs,
            (string) ($item['content']['links']['image'] ?? ''),
            (bool) ($item['burnt'] ?? false),
        );
    }

    /** From raw account bytes (null data / tombstone = burnt when $address is known). */
    public static function fromAccount(string $address, ?array $account): ?array
    {
        if (! $account || ($account['owner'] ?? '') !== config('solana_chain.mpl_core')) {
            return null;
        }
        $core = Decoder::coreAsset($account['data']);
        if (! $core) {
            return null;
        }

        return self::shape($address, $core['groupKind'] === 'collection' ? $core['group'] : null, $core['owner'], $core['name'], $core['uri'], $core['attributes'], '', false);
    }

    public static function shape(string $address, ?string $collection, string $owner, string $name, string $uri, array $attrs, string $image, bool $burnt): ?array
    {
        $kind = Addresses::kindOfCollection($collection);
        if ($kind === null || $address === '') {
            return null;
        }
        $flowId = (string) ($attrs['flow_id'] ?? '');
        if (! preg_match('/^\d{1,20}$/', $flowId) && preg_match('/#(\d{1,20})/', $name, $m)) {
            $flowId = $m[1];
        }
        if (! preg_match('/^\d{1,20}$/', $flowId)) {
            return null;
        }
        $equipped = [];
        foreach ($attrs as $k => $v) {
            if (preg_match('/^eq:(\d{1,20})$/', (string) $k, $m) && preg_match('/^\d{1,20}$/', (string) $v)) {
                $equipped[$m[1]] = (int) $v;
            }
        }
        $template = $attrs['template_id'] ?? ($attrs['template'] ?? null);

        return [
            'address' => $address,
            'kind' => $kind,
            'flow_id' => $flowId,
            'collection' => $collection,
            // the program (instance) the item belongs to: its PDAs and txs use it (Addresses::instances)
            'program' => Addresses::programOf($collection),
            'owner' => $owner,
            'name' => $name,
            'attributes' => $attrs,
            'template_id' => is_numeric($template) ? (int) $template : null,
            'series' => is_numeric($attrs['series'] ?? null) ? (int) $attrs['series'] : null,
            'json_uri' => $uri,
            'image' => $image,
            'burnt' => $burnt,
            'equipped' => $equipped,
        ];
    }
}
