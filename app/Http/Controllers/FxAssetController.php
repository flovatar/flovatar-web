<?php

namespace App\Http\Controllers;

use App\Support\Stealth;

/**
 * GET /fx/{code}.js|css — lazy feature bundles (webpack chunks + per-feature CSS). The build moves them from public/fx
 * to storage/app/fx (bin/fx-assets.mjs), so neither nginx nor the headless R2 mirror can serve them: a bundle is
 * returned only to requests the feature is visible to (mode on → everyone; stealth → stealth gate). Otherwise 404.
 */
class FxAssetController extends Controller
{
    public function __invoke(string $file)
    {
        [$code, $ext] = explode('.', $file, 2);
        if ($code === Stealth::ADMIN_ENTRY_CHUNK) {
            // account-menu admin entry: same audience as the entry itself, never shared
            abort_unless($ext === 'js' && Stealth::adminEntry(), 404);
            $public = false;
        } else {
            $feature = Stealth::featureForBundle($code);
            abort_unless($feature && Stealth::visible($feature), 404);
            $public = Stealth::mode($feature) === 'on';
        }
        $path = storage_path('app/fx/'.$file);
        abort_unless(is_file($path), 404);

        return response()->file($path, [
            'Content-Type' => $ext === 'js' ? 'application/javascript; charset=utf-8' : 'text/css; charset=utf-8',
            // public features: cacheable like any asset; stealth: never in a shared cache
            'Cache-Control' => $public ? 'public, max-age=300' : 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
