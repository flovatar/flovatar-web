<?php

namespace App\Http\Controllers\SolFub;

use App\Http\Controllers\Controller;
use App\Models\SolFubDraft;
use App\Models\SolFubOperatorLog;
use App\Services\SolFub\OperatorDoc;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Operator plumbing (docs/SOLANA-FUB.md §Operator): the operator CLI (bin/solfub-operator.mjs, on a box that holds the
 * registered operator key) reads committed drafts here and reports every op it sent. Bearer SOLANA_FUB_OPERATOR_TOKEN
 * (>= 32 chars); without a configured token these endpoints answer 404. No browser session, no CSRF, never public.
 */
class SolFubOperatorController extends Controller
{
    protected function guard(Request $request): void
    {
        $token = (string) config('solfub.operator_token', '');
        abort_if(strlen($token) < 32, 404);
        $given = (string) $request->bearerToken();
        abort_unless($given !== '' && hash_equals($token, $given), 401);
    }

    protected function draft(int $id): SolFubDraft
    {
        $d = SolFubDraft::whereKey($id)->whereNotNull('fub_address')->where('status', '!=', 'abandoned')->firstOrFail();

        return $d;
    }

    /** committed drafts waiting for a sync */
    public function pending(Request $request): JsonResponse
    {
        $this->guard($request);

        return response()->json(['drafts' => SolFubDraft::whereNotNull('fub_address')->whereIn('sync_state', ['pending', 'error'])
            ->whereIn('status', ['committed', 'published'])->orderBy('updated_at')->limit(50)->get(['id', 'fub_address', 'sync_state', 'revision', 'updated_at'])]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $this->guard($request);

        return response()->json(OperatorDoc::build($this->draft($id)));
    }

    /** One op result: {op: {kind, item?, draftItemId?, metaHash?, namesHash?}, ok, signature?, error?, label?} */
    public function report(Request $request, int $id): JsonResponse
    {
        $this->guard($request);
        $d = $this->draft($id);
        $op = (array) $request->input('op', []);
        $kind = (string) ($op['kind'] ?? '');
        abort_unless(in_array($kind, ['init_chunk', 'set_info', 'set_layers', 'set_options', 'put', 'replace', 'remove'], true), 422);
        $ok = $request->boolean('ok');
        $sig = (string) $request->input('signature', '');
        $hex = fn ($v) => is_string($v) && preg_match('/^[0-9a-f]{64}$/', $v) ? $v : null;
        if ($ok) {
            if (in_array($kind, ['put', 'replace'], true) && isset($op['draftItemId'], $op['item'])) {
                $d->items()->whereKey((int) $op['draftItemId'])->update(['chain_item_id' => (int) $op['item'], 'synced_meta_hash' => $hex($op['metaHash'] ?? null)]);
            }
            if ($kind === 'remove' && isset($op['item'])) {
                $d->items()->where('chain_item_id', (int) $op['item'])->update(['chain_item_id' => null, 'synced_meta_hash' => null]);
            }
            if ($kind === 'set_layers' && ($h = $hex($op['namesHash'] ?? null))) {
                $d->synced_names_hash = $h;
            }
            $d->sync_state = 'running';
            $d->sync_error = null;
        } else {
            $d->sync_state = 'error';
            $d->sync_error = substr((string) $request->input('error', 'Operator error'), 0, 300);
        }
        $d->save();
        SolFubOperatorLog::create(['sol_fub_draft_id' => $d->id, 'kind' => $kind, 'item' => isset($op['item']) ? (int) $op['item'] : null,
            'label' => substr((string) $request->input('label', $kind), 0, 200), 'ok' => $ok,
            'signature' => preg_match('/^[1-9A-HJ-NP-Za-km-z]{64,90}$/', $sig) ? $sig : null, 'error' => $ok ? null : $d->sync_error]);

        return response()->json(['ok' => true]);
    }

    /** End of a run: {inSync: bool, revision: int} */
    public function done(Request $request, int $id): JsonResponse
    {
        $this->guard($request);
        $d = $this->draft($id);
        if ($request->boolean('inSync') && (int) $request->input('revision') === (int) $d->revision) {
            $d->update(['sync_state' => 'idle', 'synced_at' => now(), 'sync_error' => null]);
        } elseif ($d->sync_state !== 'error') {
            $d->update(['sync_state' => 'pending']); // edited meanwhile (or ops left): next run picks it up
        }

        return response()->json(['syncState' => $d->sync_state]);
    }
}
