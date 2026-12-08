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
    private const B58 = '/^[1-9A-HJ-NP-Za-km-z]{32,44}$/';

    /**
     * Panel exists only on DEVNET, with an allowlisted FUB program, a valid ĐUST mint, grants on, and an approved API
     * base. Any other cluster (localnet, mainnet…) is refused whatever the allowlist says.
     */
    public static function enabled(): bool
    {
        $program = (string) config('solfub.program_id');

        return SolFubTools::enabled()
            && config('solfub.cluster') === 'devnet'
            && preg_match(self::B58, $program) === 1
            && in_array($program, self::programs(), true)
            && preg_match(self::B58, self::dustMint()) === 1
            && self::api() !== null;
    }

    /**
     * Devnet FUB programs the panel may run on: SOLFUB_ASSISTANT_PROGRAMS (comma list), or else the configured devnet
     * FUB program (SOLANA_FUB_PROGRAM_ID). Empty off devnet.
     *
     * @return list<string>
     */
    public static function programs(): array
    {
        if (config('solfub.cluster') !== 'devnet') {
            return [];
        }
        $list = array_values(array_filter(array_map('trim', (array) config('solfub_assistant.programs', [])), fn ($p) => $p !== ''));

        return $list !== [] ? $list : array_values(array_filter([(string) config('solfub.program_id')]));
    }

    /** ĐUST mint of the FUB tank (the program's FubConfig mint): SOLFUB_ASSISTANT_DUST_MINT, else the market's mint. */
    public static function dustMint(): string
    {
        $mint = trim((string) config('solfub_assistant.dust_mint', ''));

        return $mint !== '' ? $mint : trim((string) config('solana_market.dust.mint', ''));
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

    /**
     * program/dustMint are what the browser pins: the Desiglicious API and the refill plan must name exactly these, and
     * the on-chain FubConfig of the program must hold that mint (resources/js/solfub/assistant/core.mjs).
     *
     * @return array{apiBase: string, apiOrigin: string, allowLoopback: bool, siteHost: string, cluster: string, program: string, dustMint: string}
     */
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
            'program' => (string) config('solfub.program_id'),
            'dustMint' => self::dustMint(),
        ];
    }
}
