<?php

namespace App\Support;

/**
 * The Solana account (Privy embedded wallet) as the Solana host's pages boot it: Portal, Islands and FUB share the same
 * public App ID, the separately built script (`npm run portal:privy` -> public/js/portal-privy) and the login methods
 * (config/portal.php, docs/PORTAL.md). Never anything secret: all of it is sent to the browser.
 */
class PortalPrivy
{
    /** Login methods the pages and Privy may use (PORTAL_PRIVY_LOGIN_METHODS); each must also be enabled in the Privy dashboard. */
    public const LOGIN_METHODS = ['email', 'google', 'apple', 'discord', 'twitter'];

    /**
     * Boot data for the page: appId, clientId, chunk (+ funding when asked) and loginMethods. Null (= Solana wallets
     * only) while the App ID or the built script is missing.
     */
    public static function boot(bool $withFunding = false): ?array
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

        $boot = [
            'appId' => $appId,
            'clientId' => (string) config('portal.privy.client_id'),
            'chunk' => '/'.$dir.'/'.$manifest['entry'].($id !== '' ? '?id='.$id : ''),
        ];
        if ($withFunding) {
            $boot['funding'] = (bool) config('portal.privy.funding');
        }
        $boot['loginMethods'] = self::loginMethods();

        return $boot;
    }

    /** PORTAL_PRIVY_LOGIN_METHODS (comma list) -> the allowed methods in a fixed order; never empty (email). */
    public static function loginMethods(mixed $value = null): array
    {
        $value ??= config('portal.privy.login_methods', 'email');
        $wanted = array_map(fn ($m) => strtolower(trim((string) $m)), is_array($value) ? $value : explode(',', (string) $value));
        $methods = array_values(array_filter(self::LOGIN_METHODS, fn ($m) => in_array($m, $wanted, true)));

        return $methods ?: ['email'];
    }
}
