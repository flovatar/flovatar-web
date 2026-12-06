<?php

namespace App\Http\Controllers;

use App\Support\PortalPrivy;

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

    /** The Solana account (Privy embedded wallet): App ID, script, funding flag, login methods (App\Support\PortalPrivy). */
    private function privy(): ?array
    {
        return PortalPrivy::boot(true);
    }
}
