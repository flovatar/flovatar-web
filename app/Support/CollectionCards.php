<?php

namespace App\Support;

/**
 * Alpine expressions of the shared collection cards (resources/views/partials/flovatar|flobot|collectible|
 * component-collection.blade.php). The Flow pages print the default (the exact bytes they always printed); the Solana
 * host's collection page (App\Http\Controllers\Solana\CollectionController) switches to its card fields, so both hosts
 * render one markup: the Solana items carry their own art / item page / listing currency (an extra instance's
 * Flovatar #24 is not Flow's #24, so '/api/image/24' would be another Flovatar).
 */
class CollectionCards
{
    private static bool $solana = false;

    /** Solana expressions, by card field. */
    private const SOLANA = [
        'flovatar.href' => 'flovatar.url',
        'flovatar.img' => 'flovatar.image',
        'flobot.href' => 'flobot.url',
        'flobot.img' => 'flobot.image',
        'collectible.href' => 'collectible.url',
        'collectible.img' => 'collectible.image',
        'component.href' => "component.url || ('/components/'+component.id)",
        'component.img' => "component.image || ('/api/image/template/'+(component.metadata ? component.metadata.templateId : component.templateId))",
        'stack.img' => "%1\$s.image || ('/api/image/template/'+%1\$s.templateId)",
        'send.placeholder' => 'Solana address',
        'unit' => "'+(%1\$s.currency || 'SOL')+'",
    ];

    public static function solana(bool $on = true): void
    {
        self::$solana = $on;
    }

    public static function isSolana(): bool
    {
        return self::$solana;
    }

    /** The expression for $key: the Solana one on the Solana collection page, else $default unchanged. */
    public static function x(string $key, string $default, string $item = ''): string
    {
        if (! self::$solana || ! isset(self::SOLANA[$key])) {
            return $default;
        }

        return $item !== '' ? sprintf(self::SOLANA[$key], $item) : self::SOLANA[$key];
    }
}
