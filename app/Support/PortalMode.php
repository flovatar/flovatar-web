<?php

namespace App\Support;

/**
 * The Portal's mode (config/portal.php, docs/PORTAL.md § Rehearsal).
 *
 *  rehearsal()    PORTAL_ENABLED + PORTAL_MODE=rehearsal + PORTAL_FLOW_NETWORK=mainnet: the holder proves ownership on
 *                 Flow MAINNET with a wallet signature (FCL account-proof, no transaction, nothing locked) and receives
 *                 devnet copies. Anything else = the normal Portal (lock transaction on the site's Flow network).
 *  flowNetwork()  the Flow network the Portal page signs and reads on (PORTAL_FLOW_NETWORK, else the site's).
 *  fcl()          FCL settings for the page when that network is not the site's (null = keep the site's FCL).
 *
 * Off by default: without the env keys nothing changes anywhere.
 */
class PortalMode
{
    public const LOCK = 'lock';

    public const REHEARSAL = 'rehearsal';

    public static function flowNetwork(): string
    {
        $network = (string) config('portal.flow_network', '');

        return $network !== '' ? $network : (string) config('services.flow.network', 'mainnet');
    }

    public static function rehearsal(): bool
    {
        return (bool) config('portal.enabled', false)
            && config('portal.mode') === self::REHEARSAL
            && self::flowNetwork() === 'mainnet';
    }

    public static function mode(): string
    {
        return self::rehearsal() ? self::REHEARSAL : self::LOCK;
    }

    /** FCL for the Portal page when its Flow network differs from the site's build (MIX_FLOW_NETWORK). */
    public static function fcl(): ?array
    {
        $network = self::flowNetwork();
        if ($network === (string) config('services.flow.network') && ! self::rehearsal()) {
            return null;
        }
        $cfg = config('portal.fcl.'.$network);

        return is_array($cfg) ? ['network' => $network] + $cfg : null;
    }

    /** Flowscan of the Portal's Flow network. */
    public static function flowscan(): string
    {
        return self::flowNetwork() === 'mainnet' ? 'https://www.flowscan.io' : 'https://testnet.flowscan.io';
    }

    /** "View on Flow" origin for the Portal's Flow network: flovatar.com for mainnet, else this Flow site. */
    public static function flowSite(): string
    {
        return self::flowNetwork() === 'mainnet' ? (string) config('portal.flow_site', 'https://flovatar.com') : Chain::flowUrl();
    }

    /** Item images (/api/image/...): PORTAL_IMAGE_BASE, else the Flow site of the Portal's network in rehearsal. */
    public static function imageBase(): string
    {
        $base = (string) config('portal.image_base', '');
        if ($base !== '' || ! self::rehearsal()) {
            return $base;
        }

        return self::flowSite();
    }
}
