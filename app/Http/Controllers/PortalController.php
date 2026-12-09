<?php

namespace App\Http\Controllers;

use App\Support\PortalMode;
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
        // the Portal's Flow network: the site's, or Flow mainnet in the devnet rehearsal (App\Support\PortalMode)
        $network = PortalMode::flowNetwork();
        $rehearsal = PortalMode::rehearsal();

        return view('portal', [
            'rehearsal' => $rehearsal,
            'boot' => [
                'apiBase' => config('portal.api_base'),
                'imageBase' => PortalMode::imageBase(),
                'network' => $network,
                'mode' => PortalMode::mode(),
                'flowscan' => PortalMode::flowscan(),
                'flowSite' => PortalMode::flowSite(),
                // FCL re-pointed for this page only (rehearsal: Flow mainnet, Flow Wallet + Dapper); null = the site's
                'fcl' => PortalMode::fcl(),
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
