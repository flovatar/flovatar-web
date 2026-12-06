<?php

namespace App\Support;

use Illuminate\Http\Request;

/**
 * FUB on Solana switch + helpers (config/solfub.php, docs/SOLANA-FUB.md). Host-only and off by default: active() is
 * false unless SOLANA_FUB=true, a host is set, the cluster is devnet/localnet and the program id is a valid address.
 */
class SolFub
{
    public const CLUSTERS = ['devnet', 'localnet'];

    private const B58 = '123456789ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz';

    public static function active(): bool
    {
        if (! app()->bound('config') || ! config('solfub.enabled')) {
            return false;
        }

        return self::host() !== '' && in_array(config('solfub.cluster'), self::CLUSTERS, true) && self::isAddress((string) config('solfub.program_id'));
    }

    public static function host(): string
    {
        return strtolower(trim((string) config('solfub.host', '')));
    }

    /** True on the Solana FUB host while the feature is active. */
    public static function onHost(?Request $request = null): bool
    {
        $request ??= request();

        return self::active() && $request !== null && strtolower($request->getHost()) === self::host();
    }

    /** window.SOLFUB: public, same for every visitor (no user data, no server RPC, no tokens). */
    public static function bootstrap(): array
    {
        return [
            'cluster' => (string) config('solfub.cluster'),
            'programId' => (string) config('solfub.program_id'),
            'rpc' => (string) config('solfub.rpc'),
            'explorer' => (string) config('solfub.explorer'),
            'dustDecimals' => (int) config('solfub.dust_decimals', 8),
            'privy' => self::privy(),
            'terms' => ['version' => (string) config('solfub.terms_version'), 'text' => self::termsText(), 'hash' => self::tosHash()],
        ];
    }

    /** The Face ID account (portal Privy package): public App ID + the built script, or null. */
    public static function privy(): ?array
    {
        $appId = (string) config('portal.privy.app_id');
        if ($appId === '' || ! preg_match('/^[A-Za-z0-9_-]{8,64}$/', $appId)) {
            return null;
        }
        $dir = trim((string) config('portal.privy.dir', 'js/portal-privy'), '/');
        $manifest = @json_decode((string) @file_get_contents(public_path($dir.'/manifest.json')), true);
        if (! is_array($manifest) || empty($manifest['entry']) || ! preg_match('/^[A-Za-z0-9._-]+\.js$/', (string) $manifest['entry'])) {
            return null;
        }
        $id = preg_replace('/[^A-Za-z0-9]/', '', (string) ($manifest['id'] ?? ''));

        return ['appId' => $appId, 'clientId' => (string) config('portal.privy.client_id'), 'chunk' => '/'.$dir.'/'.$manifest['entry'].($id !== '' ? '?id='.$id : '')];
    }

    /** @return list<string> */
    public static function terms(): array
    {
        return [
            'You own the art you upload, or you have the right to sell it as NFTs. Stolen or copied art gets your FUB hidden and suspended.',
            'No hate, harassment, sexual content involving minors, scams or illegal content. No text that impersonates Flovatar or anyone else.',
            'Publishing is final: published items, prices, supply rules and the layer order can never change. Your FUB building on your island is permanent.',
            'After publishing you can pause, resume or close minting, lower the royalty, change your payout wallet and add new items to free slots in existing layers.',
            'Every F.U.N. sale pays 95% to your payout wallet and 5% to the Flovatar ecosystem (2.5% treasury, 2.5% burned), in DUST.',
            'F.U.N. holders get the licence you chose for their F.U.N.; the item hashes stay on chain for good.',
            'The Flovatar team may hide a FUB from this site or suspend it on chain after a report review. Nothing is ever deleted from the chain.',
        ];
    }

    /** Exact bytes the ToS hash covers (ASCII). */
    public static function termsText(): string
    {
        return config('solfub.terms_version')."\n".implode("\n", array_map(fn ($l, $i) => ($i + 1).'. '.$l, self::terms(), array_keys(self::terms())));
    }

    public static function tosHash(): string
    {
        return hash('sha256', self::termsText());
    }

    public static function contentUrl(string $path): string
    {
        return '/fub-content/sol/'.ltrim($path, '/');
    }

    // ------------------------------------------------------------------------------------------------- base58

    public static function b58decode(string $s): ?string
    {
        if ($s === '' || strlen($s) > 128) {
            return null;
        }
        $bytes = []; // little-endian
        for ($i = 0, $n = strlen($s); $i < $n; $i++) {
            $carry = strpos(self::B58, $s[$i]);
            if ($carry === false) {
                return null;
            }
            foreach ($bytes as $j => $b) {
                $carry += $b * 58;
                $bytes[$j] = $carry & 0xFF;
                $carry >>= 8;
            }
            while ($carry > 0) {
                $bytes[] = $carry & 0xFF;
                $carry >>= 8;
            }
        }

        return str_repeat("\0", strspn($s, '1')).implode('', array_map('chr', array_reverse($bytes)));
    }

    public static function b58encode(string $bin): string
    {
        $digits = []; // little-endian base 58
        for ($i = 0, $n = strlen($bin); $i < $n; $i++) {
            $carry = ord($bin[$i]);
            foreach ($digits as $j => $d) {
                $carry += $d << 8;
                $digits[$j] = $carry % 58;
                $carry = intdiv($carry, 58);
            }
            while ($carry > 0) {
                $digits[] = $carry % 58;
                $carry = intdiv($carry, 58);
            }
        }
        $lead = strlen($bin) - strlen(ltrim($bin, "\0"));

        return str_repeat('1', $lead).implode('', array_map(fn ($d) => self::B58[$d], array_reverse($digits)));
    }

    /** A canonical base58 32-byte public key (no case folding: base58 is case sensitive). */
    public static function isAddress(?string $s): bool
    {
        $s = (string) $s;
        if (! preg_match('/^[1-9A-HJ-NP-Za-km-z]{32,44}$/', $s)) {
            return false;
        }
        $b = self::b58decode($s);

        return $b !== null && strlen($b) === 32 && self::b58encode($b) === $s;
    }
}
