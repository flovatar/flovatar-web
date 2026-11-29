<?php

namespace App\Services\Crm;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Admin email preview only: the preview is a sandboxed srcdoc iframe (opaque origin), so every remote web font in the
 * email's @font-face rules is a cross-origin font load that needs CORS headers the font host may not send (console
 * errors in the panel, fallback fonts in the preview). Inline those fonts as data: URIs (fetched once server-side and
 * cached); a font that can't be fetched is dropped from the preview (fallback stack, no request, no console error).
 * The HTML that is actually sent is untouched: email clients load web fonts without CORS.
 */
class PreviewFonts
{
    public const MAX_BYTES = 262144;

    public const MAX_FONTS = 12;

    private const FONT_URL_RE = '~url\(\s*([\'"]?)(https?://[^\'")\s]+\.(woff2|woff|ttf|otf))(?:\?[^\'")\s]*)?\1\s*\)~i';

    private const MIME = ['woff2' => 'font/woff2', 'woff' => 'font/woff', 'ttf' => 'font/ttf', 'otf' => 'font/otf'];

    public function inline(string $html): string
    {
        $seen = 0;

        return preg_replace_callback(self::FONT_URL_RE, function ($m) use (&$seen) {
            $data = ++$seen <= self::MAX_FONTS ? $this->dataUri($m[2], strtolower($m[3])) : null;

            return $data !== null ? "url('{$data}')" : "local('crm-preview-unavailable')";
        }, $html) ?? $html;
    }

    private function dataUri(string $url, string $ext): ?string
    {
        $b64 = Cache::get($key = 'crm:preview-font:'.sha1($url));
        if ($b64 === null) {
            $b64 = $this->fetch($url);
            // fonts are versioned brand assets: keep a hit for a week, retry a miss after 10 minutes
            Cache::put($key, $b64, $b64 === '' ? 600 : 604800);
        }

        return $b64 === '' ? null : 'data:'.self::MIME[$ext].';base64,'.$b64;
    }

    /** Base64 font bytes, or '' when the URL doesn't return a font. */
    private function fetch(string $url): string
    {
        try {
            $r = Http::timeout(5)->withUserAgent('Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) '.
                'Chrome/138.0.0.0 Safari/537.36')->get($url);
        } catch (\Throwable) {
            return '';
        }
        $body = $r->successful() ? $r->body() : '';
        if ($body === '' || strlen($body) > self::MAX_BYTES || ! $this->looksLikeFont($body)) {
            return '';
        }

        return base64_encode($body);
    }

    private function looksLikeFont(string $b): bool
    {
        $magic = substr($b, 0, 4);

        return in_array($magic, ['wOF2', 'wOFF', 'OTTO', "\x00\x01\x00\x00", 'true'], true);
    }
}
