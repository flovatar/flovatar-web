<?php

namespace App\Http\Controllers\SolFub;

use App\Http\Controllers\Controller;
use App\Models\SolFubDraft;
use App\Models\SolFubDraftItem;
use App\Models\SolFubToolGrant;
use App\Services\SolFub\SolDraftEditor;
use App\Support\SolFub;
use App\Support\SolFubTools;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Draft-tool API for the design assistant server (Desiglicious App\Services\Fub\WebDraftClient), docs/SOLFUB-GRANTS.md.
 * Auth = FUB_TOOL_TOKEN bearer AND an owner-minted X-Fub-Grant; never the browser session. Scope = one draft of one wallet.
 * Rules = SolDraftEditor (the studio's rules), called with the wallet that minted the grant.
 *
 * Not here, by design: operator, commit, sync, publish, additions, mint, spend, other drafts. Writes only while the
 * draft is a sketch (off chain): a committed draft's edits would make the operator write to the chain. Destructive
 * calls need confirm=1, which the assistant sends only after the user clicked Confirm in its UI.
 */
class SolFubToolController extends Controller
{
    private const DRAFT_FIELDS = ['name', 'description', 'royalty_bps', 'unique', 'max_supply', 'license'];

    private const ITEM_FIELDS = ['layer', 'name', 'description', 'rarity', 'price', 'max_mint', 'curve_bps', 'price_cap'];

    public function __construct(protected SolDraftEditor $editor) {}

    /** @return array{0: string, 1: SolFubDraft, 2: SolFubToolGrant} */
    protected function ctx(Request $request): array
    {
        abort_unless(SolFubTools::enabled() && SolFub::onHost($request), 404);
        abort_unless(SolFubTools::tokenOk($request->bearerToken()), 401, 'Bad tool token');
        $g = SolFubTools::verify($request->header('X-Fub-Grant'));
        abort_unless($g !== null, 403, 'Draft grant missing, expired or revoked');

        return [$g[0]->owner, $g[1], $g[0]];
    }

    /** @return array{0: string, 1: SolFubDraft} */
    protected function writable(Request $request): array
    {
        [$w, $d] = $this->ctx($request);
        abort_unless($d->status === 'sketch', 409, 'This draft is on chain now: the assistant can read it, edits happen in the studio');

        return [$w, $d];
    }

    /** @param array<string, mixed> $body */
    protected function reply(array $body, int $status = 200): JsonResponse
    {
        return response()->json($body, $status)->header('Cache-Control', 'no-store, private');
    }

    /** @return array<string, mixed> the studio snapshot minus operator data */
    protected function snapshot(SolFubDraft $d): array
    {
        $s = $this->editor->snapshot($d->fresh());
        unset($s['operatorDoc'], $s['log']);

        return $s;
    }

    /** @param array<string, mixed> $extra */
    protected function done(SolFubDraft $d, array $extra = []): JsonResponse
    {
        return $this->reply($extra + ['draft' => $this->snapshot($d)]);
    }

    protected function item(SolFubDraft $d, int $id): SolFubDraftItem
    {
        $it = $d->items()->whereKey($id)->first();
        abort_unless($it, 404, 'No such item in this draft');

        return $it;
    }

    public function grant(Request $request): JsonResponse
    {
        [$w, $d, $g] = $this->ctx($request);

        return $this->reply(['address' => $w, 'draftId' => $d->id, 'expires' => $g->expires_at->getTimestamp(), 'status' => $d->status,
            'chain' => 'solana', 'cluster' => (string) config('solfub.cluster')]);
    }

    public function draft(Request $request): JsonResponse
    {
        [, $d] = $this->ctx($request);

        return $this->done($d);
    }

    public function itemSvg(Request $request, int $id): JsonResponse
    {
        [, $d] = $this->ctx($request);

        return $this->reply(['id' => $id, 'svg' => $this->item($d, $id)->svg]);
    }

    public function validateSvg(Request $request): JsonResponse
    {
        $this->ctx($request);

        return $this->reply($this->editor->validateSvg((string) $request->input('svg', ''), $request->boolean('large')));
    }

    public function updateDraft(Request $request): JsonResponse
    {
        [$w, $d] = $this->writable($request);
        $this->editor->updateDraft($w, $d, $request->only(self::DRAFT_FIELDS));

        return $this->done($d);
    }

    public function addLayer(Request $request): JsonResponse
    {
        [$w, $d] = $this->writable($request);
        $l = $this->editor->addLayer($w, $d, $request->only(['name', 'required', 'key']));

        return $this->done($d, ['layer' => $l->key]);
    }

    public function updateLayer(Request $request, string $key): JsonResponse
    {
        [$w, $d] = $this->writable($request);
        $this->editor->updateLayer($w, $d, $key, $request->only(['name', 'required']));

        return $this->done($d);
    }

    /** {keys: [every key, back to front]} or {key, position} (0 = back); the editor checks the full order. */
    public function reorderLayers(Request $request): JsonResponse
    {
        [$w, $d] = $this->writable($request);
        if ($request->has('keys')) {
            $keys = array_values(array_map('strval', (array) $request->input('keys', [])));
        } else {
            $keys = $d->layers()->pluck('key')->all();
            $key = (string) $request->input('key', '');
            $at = array_search($key, $keys, true);
            if ($at === false) {
                $keys[] = $key; // unknown key: the editor refuses the order
            } else {
                array_splice($keys, $at, 1);
                array_splice($keys, max(0, min(count($keys), (int) $request->input('position', 0))), 0, [$key]);
            }
        }
        $this->editor->reorderLayers($w, $d, $keys);

        return $this->done($d);
    }

    public function deleteLayer(Request $request, string $key): JsonResponse
    {
        [$w, $d] = $this->writable($request);
        $this->editor->deleteLayer($w, $d, $key, $request->boolean('confirm'));

        return $this->done($d);
    }

    public function addItem(Request $request): JsonResponse
    {
        [$w, $d] = $this->writable($request);
        $r = $this->editor->createItem($w, $d, $request->only([...self::ITEM_FIELDS, 'large', 'svg']));

        return $this->done($d, ['item' => $r['item']->id, 'report' => $r['report']]);
    }

    public function updateItem(Request $request, int $id): JsonResponse
    {
        [$w, $d] = $this->writable($request);
        $this->editor->updateItem($w, $d, $this->item($d, $id), $request->only(self::ITEM_FIELDS));

        return $this->done($d);
    }

    public function replaceSvg(Request $request, int $id): JsonResponse
    {
        [$w, $d] = $this->writable($request);
        $r = $this->editor->replaceItemSvg($w, $d, $this->item($d, $id), (string) $request->input('svg', ''), $request->has('large') ? $request->boolean('large') : null);

        return $this->done($d, ['report' => $r['report']]);
    }

    public function deleteItem(Request $request, int $id): JsonResponse
    {
        [$w, $d] = $this->writable($request);
        $this->editor->deleteItem($w, $d, $this->item($d, $id), $request->boolean('confirm'));

        return $this->done($d);
    }
}
