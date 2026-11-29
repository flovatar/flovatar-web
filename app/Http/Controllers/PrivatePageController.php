<?php

namespace App\Http\Controllers;

use App\Support\PrivatePages;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * GET /{private_pages.path}/{slug}/{file?} — static files from storage (App\Support\PrivatePages). The route exists only
 * while the 'pages' stealth feature is active and carries the `stealth:pages` middleware, so only stealth requests
 * (fl_s cookie / admin wallet session) get here; StealthRoutes 404s anonymous requests before any session starts.
 */
class PrivatePageController extends Controller
{
    private const HEADERS = [
        'Cache-Control' => 'private, no-store',
        'X-Robots-Tag' => 'noindex, nofollow, noarchive',
        'X-Content-Type-Options' => 'nosniff',
        'Referrer-Policy' => 'same-origin',
    ];

    /** Bare prefix: list of page sets (visible to the same gate only). */
    public function index()
    {
        $prefix = PrivatePages::path();
        $items = '';
        foreach (PrivatePages::slugs() as $slug) {
            $items .= '<li><a href="/'.$prefix.'/'.$slug.'/">'.e($slug).'</a></li>';
        }
        $html = '<!doctype html><html><head><meta charset="utf-8"><meta name="robots" content="noindex,nofollow">'
            .'<meta name="viewport" content="width=device-width,initial-scale=1"><title>Pages</title></head>'
            .'<body style="font-family:system-ui,sans-serif;margin:2rem"><ul>'.($items ?: '<li>none</li>').'</ul></body></html>';

        return response($html, 200, ['Content-Type' => 'text/html; charset=utf-8'] + self::HEADERS);
    }

    public function show(Request $request, string $slug)
    {
        $prefix = '/'.PrivatePages::path().'/'.$slug;
        $raw = rawurldecode($request->getPathInfo());
        if (! str_starts_with($raw, $prefix)) {
            abort(404);
        }
        $rest = substr($raw, strlen($prefix));
        if ($rest === '' || $rest === false) {
            return $this->redirect($prefix.'/', $request);
        }
        $relative = substr($rest, 1); // drop the leading "/"
        $hit = PrivatePages::resolve($slug, $relative);
        abort_if($hit === null, 404);
        if (! empty($hit['dir'])) {
            return $this->redirect($raw.'/', $request);
        }

        $file = $hit['file'];
        if (in_array($hit['ext'], PrivatePages::MEDIA, true)) {
            $capped = PrivatePages::cappedRange($request->headers->get('Range'), (int) filesize($file));
            if ($capped !== null) {
                $request->headers->set('Range', $capped);
            }
        }

        $response = new BinaryFileResponse($file, 200, ['Content-Type' => PrivatePages::TYPES[$hit['ext']]] + self::HEADERS, false, null, false, true);
        $response->headers->set('Cache-Control', self::HEADERS['Cache-Control']);
        $response->headers->set('Accept-Ranges', 'bytes');

        return $response;
    }

    private function redirect(string $path, Request $request)
    {
        $qs = $request->getQueryString();
        $location = implode('/', array_map('rawurlencode', explode('/', $path))).($qs ? '?'.$qs : '');

        // relative Location: correct on the origin host and behind the headless Worker alike
        return response('', 301, ['Location' => $location] + self::HEADERS);
    }
}
