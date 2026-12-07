<?php

namespace App\Http\Controllers;

use App\Support\Chain;
use App\Support\CrossChain;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * robots.txt + sitemap.xml of the Solana host (docs/SOLANA-SITE.md §SEO). Registered for the Solana host(s) only
 * (routes/web.php); the Flow host keeps public/robots.txt and the headless sitemap untouched.
 *
 *  - While SOLANA_SITE_NOINDEX is on (default): robots.txt lets crawlers in (they must fetch the pages to see the
 *    noindex meta / X-Robots-Tag) and names no sitemap; /sitemap.xml answers 404.
 *  - After: robots.txt points at the host's /sitemap.xml, which lists the public Solana pages (config solana_nav.sitemap,
 *    minus the Flow-only paths, plus /islands, /fub, /market when served on this host).
 *
 * Note: a static public/robots.txt is served by the web server before Laravel; on the Solana host nginx must pass
 * /robots.txt to PHP (owner step in docs/SOLANA-SITE.md).
 */
class SolanaSeoController extends Controller
{
    public function robots(Request $request): Response
    {
        $body = "User-agent: *\nDisallow:\n";
        if (! Chain::noindex($request)) {
            $body .= "\nSitemap: ".$request->getSchemeAndHttpHost()."/sitemap.xml\n";
        }

        return response($body, 200, ['Content-Type' => 'text/plain; charset=UTF-8', 'Cache-Control' => 'public, max-age=3600']);
    }

    public function sitemap(Request $request): Response
    {
        abort_if(Chain::noindex($request), 404);

        $xml = '<?xml version="1.0" encoding="UTF-8"?>'."\n".'<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'."\n";
        foreach (self::paths($request) as $path) {
            $xml .= '  <url><loc>'.htmlspecialchars($request->getSchemeAndHttpHost().($path === '/' ? '/' : '/'.$path), ENT_XML1).'</loc></url>'."\n";
        }
        $xml .= '</urlset>'."\n";

        return response($xml, 200, ['Content-Type' => 'application/xml; charset=utf-8', 'Cache-Control' => 'public, max-age=3600']);
    }

    /** @return array<int, string> path list of the Solana host sitemap */
    public static function paths(Request $request): array
    {
        $paths = array_values(array_filter((array) config('solana_nav.sitemap', []), 'is_string'));
        if (CrossChain::islandsHere($request)) {
            $paths[] = 'islands';
        }
        if (CrossChain::fubHere($request)) {
            $paths[] = 'fub';
        }
        if (CrossChain::marketHere($request)) {
            $paths[] = 'market';
        }
        $flowOnly = array_values(array_filter((array) config('solana_site.flow_only', []), static fn ($p) => is_string($p) && $p !== ''));

        return array_values(array_unique(array_filter($paths, static function (string $p) use ($flowOnly) {
            foreach ($flowOnly as $pattern) {
                if (\Illuminate\Support\Str::is($pattern, ltrim($p, '/'))) {
                    return false;
                }
            }

            return true;
        })));
    }
}
