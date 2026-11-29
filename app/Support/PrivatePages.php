<?php

namespace App\Support;

/**
 * Private pages: static folders in storage (config/private_pages.php) served only to stealth requests.
 * Mode: Stealth feature 'pages' (PRIVATE_PAGES_MODE). This class only maps URLs to files safely.
 */
class PrivatePages
{
    public const SLUG_RE = '[a-z0-9][a-z0-9_-]{0,63}';

    /** Served extensions → Content-Type. Anything else is a 404. */
    public const TYPES = [
        'html' => 'text/html; charset=utf-8',
        'htm' => 'text/html; charset=utf-8',
        'css' => 'text/css; charset=utf-8',
        'js' => 'application/javascript; charset=utf-8',
        'mjs' => 'application/javascript; charset=utf-8',
        'json' => 'application/json; charset=utf-8',
        'txt' => 'text/plain; charset=utf-8',
        'md' => 'text/plain; charset=utf-8',
        'csv' => 'text/csv; charset=utf-8',
        'srt' => 'text/plain; charset=utf-8',
        'vtt' => 'text/vtt; charset=utf-8',
        'png' => 'image/png',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'gif' => 'image/gif',
        'webp' => 'image/webp',
        'avif' => 'image/avif',
        'svg' => 'image/svg+xml',
        'ico' => 'image/x-icon',
        'pdf' => 'application/pdf',
        'mp4' => 'video/mp4',
        'm4v' => 'video/mp4',
        'webm' => 'video/webm',
        'mov' => 'video/quicktime',
        'mp3' => 'audio/mpeg',
        'm4a' => 'audio/mp4',
        'wav' => 'audio/wav',
        'woff' => 'font/woff',
        'woff2' => 'font/woff2',
        'ttf' => 'font/ttf',
        'otf' => 'font/otf',
        'zip' => 'application/zip',
    ];

    /** Media types whose open-ended Range requests are answered in slices. */
    public const MEDIA = ['mp4', 'm4v', 'webm', 'mov', 'mp3', 'm4a', 'wav'];

    public static function path(): string
    {
        $p = strtolower(trim((string) config('private_pages.path', 'hq'), '/ '));

        return preg_match('/^[a-z0-9][a-z0-9-]{0,31}$/', $p) ? $p : 'hq';
    }

    public static function root(): string
    {
        return rtrim((string) config('private_pages.root', storage_path('app/private-pages')), '/');
    }

    /** Request::is() patterns owned by the feature (StealthRoutes 404s anonymous requests before any session). */
    public static function patterns(): array
    {
        $p = self::path();

        return [$p, $p.'/*'];
    }

    /** Page sets present on disk (sorted). */
    public static function slugs(): array
    {
        $root = self::root();
        if (! is_dir($root)) {
            return [];
        }
        $out = [];
        foreach (scandir($root) ?: [] as $name) {
            if (preg_match('/^'.self::SLUG_RE.'$/', $name) && is_dir($root.'/'.$name)) {
                $out[] = $name;
            }
        }
        sort($out);

        return $out;
    }

    /**
     * Map slug + relative path to a file. Returns ['file' => abs path, 'ext' => ext], ['dir' => true] when the path is a
     * directory requested without the trailing slash, or null (→ 404). No dot segments, hidden files, backslashes,
     * control bytes or symlinks out of the slug directory.
     */
    public static function resolve(string $slug, ?string $relative): ?array
    {
        if (! preg_match('/^'.self::SLUG_RE.'$/', $slug)) {
            return null;
        }
        $base = realpath(self::root().'/'.$slug);
        if ($base === false || ! is_dir($base)) {
            return null;
        }
        $relative = (string) $relative;
        if (strlen($relative) > 512 || preg_match('/[\x00-\x1f\x7f\\\\]/', $relative)) {
            return null;
        }
        $trailing = $relative === '' || str_ends_with($relative, '/');
        $parts = array_values(array_filter(explode('/', $relative), fn ($s) => $s !== ''));
        foreach ($parts as $seg) {
            if ($seg[0] === '.' || strlen($seg) > 200) {
                return null; // ".", "..", hidden files
            }
        }
        $candidate = $base.($parts ? '/'.implode('/', $parts) : '');
        if (is_dir($candidate)) {
            if (! $trailing) {
                return ['dir' => true];
            }
            $candidate .= '/index.html';
        } elseif ($trailing) {
            return null;
        }
        $real = realpath($candidate);
        if ($real === false || ! is_file($real) || ! str_starts_with($real, $base.'/')) {
            return null;
        }
        $ext = strtolower(pathinfo($real, PATHINFO_EXTENSION));
        if (! isset(self::TYPES[$ext])) {
            return null;
        }

        return ['file' => $real, 'ext' => $ext];
    }

    /**
     * Open-ended media range "bytes=N-" → "bytes=N-(N+chunk-1)" when that is shorter than the rest of the file.
     * Other range forms are left alone (Symfony's BinaryFileResponse validates them).
     */
    public static function cappedRange(?string $range, int $size): ?string
    {
        $chunk = max(65536, (int) config('private_pages.range_chunk_bytes', 4 * 1024 * 1024));
        if ($range === null || ! preg_match('/^bytes=(\d+)-$/', trim($range), $m)) {
            return null;
        }
        $start = (int) $m[1];
        if ($start >= $size || $size - $start <= $chunk) {
            return null;
        }

        return 'bytes='.$start.'-'.($start + $chunk - 1);
    }
}
