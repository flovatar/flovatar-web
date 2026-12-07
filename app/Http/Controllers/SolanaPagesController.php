<?php

namespace App\Http\Controllers;

use App\Support\Chain;
use App\Support\CrossChain;
use App\Support\SolanaData;
use App\Support\SolanaPacks;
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

    /** What a claim_drip transaction paid (DripClaimed events; spec v1.2 pays only the days that fit the day's cap). */
    public function dripClaimed(string $signature)
    {
        abort_unless((bool) config('solana_dust.claim'), 404);

        return response()->json(['signature' => $signature, 'events' => SolanaData::dripClaimed($signature)])->header('Cache-Control', 'no-store');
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

    // ------------------------------------------------------------------ packs (docs/SOLANA-SITE.md §Packs)

    public function packs()
    {
        return view('sol-w1.packs', ['buy' => (bool) config('solana_packs.buy')]);
    }

    /** Sealed packs a wallet holds on Solana (read model). */
    public function ownedPacks(string $address)
    {
        return response()->json(['address' => $address, 'packs' => SolanaPacks::owned($address)])->header('Cache-Control', 'no-store');
    }

    /** Salt + contents for open_pack (Portal service), checked against the pack's on-chain commitment. */
    public function packOpen(string $id)
    {
        $d = SolanaPacks::openData($id);
        if ($d['ok']) {
            $d['show'] = array_map(fn ($i) => ['flow_id' => $i['flow_id'], 'image' => \App\Chain\Solana\Art::templateImage($i['template_id']),
                'url' => SolanaData::itemPath('flobit', $i['flow_id'])], $d['items']);
        }
        $status = $d['ok'] ? 200 : (['not_found' => 404, 'unknown' => 404, 'mismatch' => 409][$d['error']] ?? 503);
        $messages = [
            'not_found' => 'This pack is not on Solana (or it was already opened).',
            'unknown' => 'The Portal has no contents for this pack yet. Try again later or ask us on Discord.',
            'mismatch' => 'The contents the Portal gave do not match this pack. Nothing was sent; please tell us on Discord.',
            'unavailable' => 'The Portal did not answer. Try again in a minute.',
        ];

        return response()->json($d['ok'] ? $d : ['error' => $d['error'], 'message' => $messages[$d['error']] ?? 'Try again later.'], $status)
            ->header('Cache-Control', 'no-store');
    }

    /** Pack sales of the builders program (only with SOLANA_BUILDERS). */
    public function packSales()
    {
        if (! config('solana_packs.buy')) {
            return response()->json(['sales' => [], 'enabled' => false]);
        }

        return response()->json(SolanaPacks::sales() + ['enabled' => true])->header('Cache-Control', 'no-store');
    }

    /**
     * Reservation for a reserved pack sale (App\Support\PackReservation): the server picks the pack and signs
     * FLVPACK1(sale, pack, buyer, expiry[, epoch]) for the signed-in Solana wallet. Body: {sale_id}.
     */
    public function packReserve(\Illuminate\Http\Request $request)
    {
        $buyer = \App\Support\SolanaLogin::current($request);
        if ($buyer === null) {
            return response()->json(['error' => 'auth', 'message' => 'Sign in with your wallet to reserve a pack.'], 401)->header('Cache-Control', 'no-store');
        }
        $saleId = filter_var($request->input('sale_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 4294967295]]);
        if ($saleId === false) {
            return response()->json(['error' => 'sale', 'message' => 'Unknown sale.'], 422)->header('Cache-Control', 'no-store');
        }
        try {
            $r = \App\Support\PackReservation::reserve($saleId, $buyer);
        } catch (\Throwable) {
            $r = ['ok' => false, 'error' => 'rpc'];
        }
        if ($r['ok']) {
            unset($r['ok']);

            return response()->json($r)->header('Cache-Control', 'no-store');
        }
        [$status, $message] = match ($r['error']) {
            'off' => [404, 'Reserved pack sales are not open on this site.'],
            'sale' => [404, 'Unknown sale.'],
            'open' => [409, 'This sale needs no reservation.'],
            'other_key' => [409, 'This sale is reserved through another service.'],
            'paused' => [409, 'This sale is paused.'],
            'sold_out' => [409, 'No pack is free right now. Try again in a few minutes.'],
            default => [503, 'The Solana network did not answer. Try again in a minute.'],
        };

        return response()->json(['error' => $r['error'], 'message' => $message], $status)->header('Cache-Control', 'no-store');
    }
}
