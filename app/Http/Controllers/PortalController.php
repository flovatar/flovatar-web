<?php

namespace App\Http\Controllers;

/**
 * The Portal: one-way Flow -> Solana migration page (config/portal.php, docs/PORTAL.md).
 *
 * A static page (no data, no session): everything happens in the browser (resources/js/portal) against the wallets, the
 * Flow access node and the portal service API (/portal-api, proxied by nginx). `?mock=1` runs the whole flow against
 * mock answers in the browser, without any transaction.
 */
class PortalController extends Controller
{
    public function __invoke()
    {
        $network = (string) config('services.flow.network', 'mainnet');

        return view('portal', [
            'boot' => [
                'apiBase' => config('portal.api_base'),
                'imageBase' => config('portal.image_base'),
                'network' => $network,
                'flowscan' => $network === 'mainnet' ? 'https://www.flowscan.io' : 'https://testnet.flowscan.io',
                'siteUrl' => rtrim((string) config('app.url'), '/'),
                'privy' => $this->privy(),
            ],
        ]);
    }

    /**
     * The Face ID account (Privy embedded wallet): its PUBLIC App ID and the URL of its script, built on its own by
     * `npm run portal:privy`. Null (= Solana wallets only) while either is missing.
     */
    private function privy(): ?array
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

        return [
            'appId' => $appId,
            'clientId' => (string) config('portal.privy.client_id'),
            'chunk' => '/'.$dir.'/'.$manifest['entry'].($id !== '' ? '?id='.$id : ''),
            'funding' => (bool) config('portal.privy.funding'),
        ];
    }
}
