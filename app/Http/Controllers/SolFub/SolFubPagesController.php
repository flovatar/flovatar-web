<?php

namespace App\Http\Controllers\SolFub;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Fub\FubPagesController;
use App\Models\SolFubDraft;
use App\Models\SolFubDraftItem;
use App\Services\SolFub\OperatorDoc;
use App\Support\SolFub;
use App\Support\SolWalletAuth;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

/**
 * FUB on Solana pages (host-only, docs/SOLANA-FUB.md). The pages carry no user data: everything is loaded in the
 * browser from the chain (public RPC) and, for the creator, from the studio API. User SVG is only served here as
 * image/svg+xml with a sandbox CSP and only ever referenced through <img>.
 */
class SolFubPagesController extends Controller
{
    protected function page(string $view, array $data = []): View
    {
        return view($view, $data + ['boot' => SolFub::bootstrap(), 'mock' => request()->boolean('mock')]);
    }

    public function index(): View
    {
        return $this->page('solfub.index');
    }

    public function studio(?int $draft = null): View
    {
        return $this->page('solfub.studio', ['draftId' => (int) $draft]);
    }

    /** /fub/{ref}: ref = the FUB number (#id) or its account address */
    public function show(string $ref): View
    {
        abort_unless(preg_match('/^[0-9]{1,12}$/', $ref) || SolFub::isAddress($ref), 404);

        return $this->page('solfub.show', ['ref' => $ref]);
    }

    /** Public texts of a published FUB (names, descriptions) keyed by chain item id + their hashes (signed via the manifest). */
    public function meta(string $fub): JsonResponse
    {
        abort_unless(SolFub::isAddress($fub), 404);
        $d = SolFubDraft::where('fub_address', $fub)->where('status', 'published')->first();
        if (! $d) {
            return response()->json(['fub' => $fub, 'known' => false], 404);
        }
        $doc = OperatorDoc::build($d);

        return response()->json([
            'fub' => $fub, 'known' => true, 'name' => $d->name, 'description' => $d->description, 'info' => $doc['info'], 'namesJson' => $doc['namesJson'], 'namesHash' => $doc['namesHash'],
            'layers' => $d->layers()->get()->map(fn ($l) => ['key' => $l->key, 'name' => $l->name])->all(),
            'items' => $d->items()->whereNotNull('chain_item_id')->get()->mapWithKeys(fn (SolFubDraftItem $it) => [(string) $it->chain_item_id => [
                'name' => $it->name, 'description' => $it->description, 'rarity' => $it->rarity, 'sha256' => $it->sha256, 'metaJson' => OperatorDoc::metaJson($it),
                'metaHash' => OperatorDoc::metaHash($it)]])->all(),
        ])->header('Cache-Control', 'public, max-age=60');
    }

    /** One item's art by content hash: public once the item is on chain, else only for its owner. */
    public function itemSvg(string $sha): Response
    {
        abort_unless(preg_match('/^[0-9a-f]{64}$/', $sha), 404);
        $wallet = SolWalletAuth::wallet();
        $it = SolFubDraftItem::where('sha256', $sha)->get()->first(function (SolFubDraftItem $i) use ($wallet) {
            $d = $i->draft;

            return $d && $d->status !== 'abandoned' && (($i->chain_item_id !== null && $d->committed()) || $d->isOwnedBy($wallet));
        });
        abort_unless($it && hash('sha256', $it->svg) === $sha, 404);

        return FubPagesController::svgResponse(FubPagesController::frame('', '<g id="fun-l0">'.$it->svg.'</g>'), $it->chain_item_id !== null ? 3600 : 0);
    }

    /** Composition from content hashes in z order (?h=sha,sha,…), same markup as a minted F.U.N. */
    public function composeSvg(Request $request): Response
    {
        $hashes = array_slice(array_values(array_filter(explode(',', (string) $request->query('h', '')), fn ($h) => preg_match('/^[0-9a-f]{64}$/', $h))), 0, 16);
        $wallet = SolWalletAuth::wallet();
        $parts = '';
        foreach ($hashes as $i => $h) {
            $it = SolFubDraftItem::where('sha256', $h)->get()->first(fn (SolFubDraftItem $x) => $x->draft && $x->draft->status !== 'abandoned'
                && (($x->chain_item_id !== null && $x->draft->committed()) || $x->draft->isOwnedBy($wallet)));
            if ($it) {
                $parts .= '<g id="fun-l'.$i.'">'.$it->svg.'</g>';
            }
        }

        return FubPagesController::svgResponse(FubPagesController::frame('', $parts), $wallet ? 0 : 600);
    }
}
