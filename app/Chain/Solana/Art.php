<?php

namespace App\Chain\Solana;

use App\Models\Flovatar;
use App\Support\TemplateSvgs;

/**
 * Art for the Solana pages. A Flovatar's face never changes, its worn Flobits do: the Solana image is the Flow base SVG
 * (flovatars.svg, same id) with the Flobits worn ON SOLANA drawn in Flow's order (background, base, accessory,
 * eyeglasses, hat — Flovatar::getFullSvgAttribute), so an equip on Solana shows at once. Flobit art = the template
 * image; Flobots / Collectibles = the Flow render. SOLANA_CHAIN_ART_HOST points template/Flow art at another host
 * (devnet crossings come from Flow testnet, whose template ids differ from mainnet).
 */
class Art
{
    public static function host(): string
    {
        return (string) config('solana_chain.art_host', '');
    }

    public static function templateImage(int|string|null $templateId): string
    {
        return self::host().'/api/image/template/'.(int) $templateId;
    }

    public static function itemImage(string $kind, string $flowId, bool $onSolana, bool $hasFlowRow = true, ?string $solImage = null): string
    {
        return match ($kind) {
            'flovatar' => $onSolana ? ($hasFlowRow ? '/sol/image/flovatar/'.$flowId.'.svg' : ($solImage ?: '/images/sol-placeholder.svg')) : '/api/image/'.$flowId,
            'flobot' => self::host().'/api/image/flobot/'.$flowId,
            'collectible' => self::host().'/api/image/collectible/'.$flowId,
            default => $solImage ?: '/images/sol-placeholder.svg',
        };
    }

    /**
     * Full SVG of a Flovatar as it looks on Solana: base face from the Flow row + the Solana slots.
     *
     * @param  array<string, array{template_id: int}>  $slots  slot => worn Flobit
     */
    public static function flovatarSvg(string $flowId, array $slots, bool $background = true): ?string
    {
        $f = Flovatar::where('flow_id', $flowId)->first(['svg']);
        if (! $f || ! $f->svg) {
            return null;
        }
        $t = fn (string $slot) => isset($slots[$slot]) ? (string) TemplateSvgs::get((int) $slots[$slot]['template_id']) : '';

        return config('flovatar.svgOpen').($background ? $t('background') : '').$f->svg.$t('accessory').$t('eyeglasses').$t('hat').config('flovatar.svgClose');
    }
}
