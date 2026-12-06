<?php

namespace App\Support;

use Illuminate\Http\Request;

/**
 * Desiglicious assistant panel on the Solana FUB studio (docs/SOLFUB-ASSISTANT.md). Public config only: the panel
 * signs in to Desiglicious from the browser (SIWS with the studio's wallet) and asks this site for a draft grant via
 * the owner-only grant endpoint (SolFubToolGrantController). No token of any kind is ever part of bootstrap().
 */
class SolFubAssistant
{
    public const DEVNET_PROGRAM = '83hJbmm6erKXeBHMLk6XNDLnzFTfUzJW3KUUPkKAEXHz';

    /** Panel exists only on devnet, with the devnet program, grants on, and an approved API base. */
    public static function enabled(): bool
    {
        return SolFubTools::enabled()
            && config('solfub.cluster') === 'devnet'
            && config('solfub.program_id') === self::DEVNET_PROGRAM
            && self::api() !== null;
    }

    public static function visible(?Request $request = null): bool
    {
        return self::enabled() && SolFub::onHost($request);
    }

    /**
     * The approved API base, or null. https with a host; no userinfo, query or fragment; http only for loopback in
     * local/testing builds. Must not be the operator or tool endpoints of this site.
     *
     * @return array{base: string, origin: string, loopback: bool}|null
     */
    public static function api(): ?array
    {
        $url = (string) config('solfub_assistant.api_url', '');
        if ($url === '' || strlen($url) > 300 || preg_match('/[\s"\'<>\\\\]/', $url)) {
            return null;
        }
        $u = parse_url($url);
        if (! is_array($u) || empty($u['scheme']) || empty($u['host']) || isset($u['user']) || isset($u['pass']) || isset($u['query']) || isset($u['fragment'])) {
            return null;
        }
        $scheme = strtolower($u['scheme']);
        $host = strtolower($u['host']);
        $loopback = in_array($host, ['127.0.0.1', 'localhost', '[::1]'], true);
        if (! ($scheme === 'https' || ($scheme === 'http' && $loopback && app()->environment('local', 'testing')))) {
            return null;
        }
        $path = rtrim($u['path'] ?? '', '/');
        if (preg_match('#/api/solfub#i', $path) || ! preg_match('#^(/[A-Za-z0-9._~-]+)*$#', $path)) {
            return null;
        }
        $origin = $scheme.'://'.$host.(isset($u['port']) ? ':'.$u['port'] : '');

        return ['base' => $origin.$path, 'origin' => $origin, 'loopback' => $scheme === 'http'];
    }

    /** @return array{apiBase: string, apiOrigin: string, allowLoopback: bool, siteHost: string, cluster: string} */
    public static function bootstrap(): array
    {
        $api = self::api();

        return [
            'apiBase' => $api['base'] ?? '',
            'apiOrigin' => $api['origin'] ?? '',
            'allowLoopback' => (bool) ($api['loopback'] ?? false),
            // host[:port] as the browser sees it (SIWS domain must equal it); only ever the configured SOLANA_FUB_HOST
            'siteHost' => SolFub::onHost() ? strtolower(request()->getHttpHost()) : SolFub::host(),
            'cluster' => (string) config('solfub.cluster'),
        ];
    }
}
