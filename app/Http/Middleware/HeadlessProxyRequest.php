<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * Requests proxied by the headless Worker (flovatar-headless, docs/HEADLESS.md).
 *
 * 1. Client IP. Every Worker subrequest reaches the origin from Cloudflare's Workers address
 *    (2a06:98c0:3600::103), so without this all visitors share ONE IP for every per-IP limit
 *    (`/login/nonce` 60/min is called on every page view, POST /login 10/min, the api group 60/min).
 *    The Worker sends the visitor's CF-Connecting-IP as `X-Headless-Client-IP` (+ `X-Headless-Proxy: 1`);
 *    it is trusted only when the connection itself comes from the Workers range (nginx already resolved
 *    the Cloudflare hop via real_ip). Anyone else sending the header is ignored.
 * 2. Origin host (e.g. api.flovatar.com, the Worker's ORIGIN): direct hits get `X-Robots-Tag: noindex`
 *    so the server-rendered copy of the site is never indexed next to flovatar.com. Requests through the
 *    Worker don't (it serves them on the frontend host; the Worker also drops the header).
 * 3. Admin panel (Filament/Livewire) behind the Worker: the origin sees its own host (api.flovatar.com), so url()/
 *    asset() would point the Livewire update URI, Livewire JS and Filament fonts/JS/CSS at the origin host, i.e.
 *    cross-origin from the page (CORS errors, dead buttons). For panel paths the root URL is forced to the frontend
 *    host the browser is on; the Worker proxies all of those paths (/admin, /livewire-*, /js|css/filament,
 *    /fonts/filament via its asset fallback) back here.
 */
class HeadlessProxyRequest
{
    public function handle(Request $request, Closure $next)
    {
        $viaWorker = self::fromWorker($request);
        if ($viaWorker) {
            $ip = trim((string) $request->headers->get('X-Headless-Client-IP', ''));
            if ($ip !== '' && filter_var($ip, FILTER_VALIDATE_IP)) {
                $request->server->set('REMOTE_ADDR', $ip);
            }
            if (self::isPanelPath($request)) {
                URL::forceRootUrl(self::frontendRoot($request));
                URL::forceScheme('https');
            }
        }

        $response = $next($request);

        if (! $viaWorker && self::isOriginHost($request)) {
            $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
        }

        return $response;
    }

    public static function fromWorker(Request $request): bool
    {
        if ($request->headers->get('X-Headless-Proxy') !== '1') {
            return false;
        }
        $remote = (string) $request->server->get('REMOTE_ADDR', '');
        $ranges = (array) config('headless.worker_ips', []);

        return $remote !== '' && $ranges && IpUtils::checkIp($remote, $ranges);
    }

    /** Admin panel pages, Livewire endpoints (/livewire-<hash>/update, its JS) and Filament routes. */
    public static function isPanelPath(Request $request): bool
    {
        return $request->is('admin', 'admin/*', 'livewire*', 'filament/*');
    }

    /**
     * Root URL of the host the browser is on for a Worker-proxied request: the forwarded host when it is one of
     * ours (headless.frontend_url / app.url), else headless.frontend_url. Never a host taken blindly from a header.
     */
    public static function frontendRoot(Request $request): string
    {
        $frontend = rtrim((string) (config('headless.frontend_url') ?: config('app.url')), '/');
        $allowed = array_values(array_filter(array_map(
            fn ($u) => strtolower((string) parse_url((string) $u, PHP_URL_HOST)),
            [config('headless.frontend_url'), config('app.url')])));
        $forwarded = strtolower(trim(explode(',', (string) $request->headers->get('X-Forwarded-Host', ''))[0]));

        if ($forwarded !== '' && in_array($forwarded, $allowed, true)) {
            return 'https://'.$forwarded;
        }

        return $frontend;
    }

    public static function isOriginHost(Request $request): bool
    {
        $hosts = (array) config('headless.origin_hosts', []);

        return $hosts && in_array(strtolower($request->getHost()), $hosts, true);
    }
}
