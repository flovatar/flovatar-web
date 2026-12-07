<?php

namespace App\Http\Controllers;

use App\Support\Chain;
use App\Support\CrossChain;
use App\Support\SolanaData;
use Illuminate\Http\Request;

/**
 * Solana-host pages of W1 (routes/solana-w1.php, only with SOLANA_SITE_DATA on the Solana host): rankings, the activity
 * of an address (/transactions/{address}, from sol_events) and the ĐUST + drip JSON of a wallet for the ĐUST page.
 * Pages are the same for every visitor (edge-cache safe); the wallet part of the ĐUST page is filled in by JS.
 */
class SolanaPagesController extends Controller
{
    public function rankings()
    {
        return view('sol-w1.rankings', [
            'rarest' => SolanaData::rarest(20),
            'collectors' => SolanaData::collectors(20),
            'holders' => SolanaData::dustHolders(20),
        ]);
    }

    public function activityHome(Request $request)
    {
        $address = trim((string) $request->query('address', ''));
        if ($address !== '') {
            if (\App\Chain\Solana\Addresses::isAddress($address)) {
                return redirect('/transactions/'.$address);
            }
            if (CrossChain::isFlowAddress($address) && Chain::flowUrl() !== '') {
                return redirect(Chain::flowUrl().'/transactions/'.strtolower($address));
            }
        }

        return view('sol-w1.transactions', ['address' => null, 'activity' => null, 'recent' => SolanaData::recentArrivals(12), 'bad' => $address !== '']);
    }

    public function activity(Request $request, string $address)
    {
        $page = max(1, (int) $request->query('page', 1));

        return view('sol-w1.transactions', ['address' => $address, 'activity' => SolanaData::activity($address, $page), 'page' => $page,
            'recent' => [], 'bad' => false]);
    }

    /** ĐUST balance + drip per Flovatar of a wallet (JSON for the ĐUST page; public chain data only). */
    public function dust(string $address)
    {
        $flovatars = SolanaData::walletDrip($address);
        $claimable = array_sum(array_map(fn ($f) => $f['drip']['amount_e8'], $flovatars));
        $bal = SolanaData::dustBalanceE8($address);

        return response()->json([
            'address' => $address,
            'balance_e8' => $bal,
            'balance' => $bal === null ? null : SolanaData::formatDust($bal),
            'claimable_e8' => $claimable,
            'claimable' => SolanaData::formatDust($claimable),
            'flovatars' => $flovatars,
            'claim' => (bool) config('solana_dust.claim'),
        ])->header('Cache-Control', 'no-store');
    }
}
