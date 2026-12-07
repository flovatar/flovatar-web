<?php

namespace App\Chain\Solana;

use App\Support\Chain;
use Illuminate\Support\Facades\Route;

/**
 * Switches + page helpers of the Solana data pages (config/solana_chain.php, routes/solana-site.php).
 */
class SolSite
{
    /** Data pages on: SOLANA_SITE_DATA and a Solana host configured (config/solana_site.php). */
    public static function enabled(): bool
    {
        return (bool) config('solana_chain.enabled') && Chain::solanaSiteConfigured();
    }

    /** Register routes/solana-site.php on every Solana host (called from routes/web.php before the Flow routes). */
    public static function routes(string $file): void
    {
        if (! self::enabled()) {
            return;
        }
        foreach (Chain::solanaHosts() as $i => $host) {
            Route::domain($host)->name($i === 0 ? '' : 'h'.$i.'.')->group($file);
        }
    }

    /** mix() asset with a plain-path fallback (a manifest without the entry must not 500 the page). */
    public static function asset(string $path): string
    {
        try {
            return (string) mix($path);
        } catch (\Throwable) {
            return '/'.ltrim($path, '/');
        }
    }

    /** Public config for the page script (no RPC URL, no key). */
    public static function clientConfig(array $extra = []): array
    {
        $collections = [];
        foreach (Addresses::collections() as $addr => $kind) {
            $collections[$kind] = $addr;
        }

        return $extra + [
            'cluster' => (string) config('solana_chain.cluster'),
            'program' => Addresses::program(),
            'mplCore' => (string) config('solana_chain.mpl_core'),
            'kindIds' => (array) config('solana_chain.kind_ids'),
            'collections' => $collections,
            'slots' => (array) config('solana_chain.slots'),
            'hostSlots' => (array) config('solana_chain.host_slots'),
            'api' => '/sol/api',
            'artHost' => Art::host(),
            'explorer' => 'https://explorer.solana.com/{type}/{id}'.(config('solana_chain.cluster') === 'mainnet-beta' ? '' : '?cluster='.config('solana_chain.cluster')),
        ];
    }

    public static function explorer(string $type, string $id): string
    {
        $c = (string) config('solana_chain.cluster');

        return 'https://explorer.solana.com/'.$type.'/'.$id.($c === 'mainnet-beta' ? '' : '?cluster='.$c);
    }

    public static function short(?string $a): string
    {
        $a = (string) $a;

        return strlen($a) > 12 ? substr($a, 0, 4).'…'.substr($a, -4) : $a;
    }
}
