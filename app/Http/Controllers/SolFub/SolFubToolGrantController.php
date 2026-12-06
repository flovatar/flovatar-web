<?php

namespace App\Http\Controllers\SolFub;

use App\Http\Controllers\Controller;
use App\Models\SolFubDraft;
use App\Support\SolFub;
use App\Support\SolFubTools;
use App\Support\SolWalletAuth;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The draft OWNER (signed-in Solana wallet session, CSRF) mints, refreshes and revokes the design-assistant grant of one
 * draft (docs/SOLFUB-GRANTS.md). The secret is in the create/refresh response body only (no-store, no-referrer).
 */
class SolFubToolGrantController extends Controller
{
    /** @return array{0: string, 1: SolFubDraft} */
    protected function ctx(Request $request, int $id): array
    {
        abort_unless(SolFubTools::enabled() && SolFub::onHost($request), 404);
        $w = SolWalletAuth::wallet($request);
        abort_unless($w !== null, 401, 'Sign in with your Solana wallet first');
        $d = SolFubDraft::whereKey($id)->where('status', '!=', 'abandoned')->first();
        abort_unless($d && $d->isOwnedBy($w), 404);

        return [$w, $d];
    }

    /** @param array<string, mixed> $body */
    protected function reply(array $body, int $status = 200): JsonResponse
    {
        return response()->json($body, $status)->header('Cache-Control', 'no-store, private')->header('Referrer-Policy', 'no-referrer');
    }

    /** @param array{grant: string, expires: int} $g */
    protected function minted(string $w, SolFubDraft $d, array $g, int $status): JsonResponse
    {
        return $this->reply($g + ['draftId' => $d->id, 'address' => $w, 'toolUrl' => 'https://'.SolFub::host().'/api/solfub-tools', 'ttl' => SolFubTools::GRANT_TTL], $status);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        [, $d] = $this->ctx($request, $id);

        return $this->reply(['draftId' => $d->id] + SolFubTools::status($d));
    }

    /** New grant; any earlier grant of this draft stops working. */
    public function store(Request $request, int $id): JsonResponse
    {
        [$w, $d] = $this->ctx($request, $id);

        return $this->minted($w, $d, SolFubTools::issue($d, $w), 201);
    }

    /** Rotate an existing (maybe expired, not revoked) grant: new secret + new expiry, the old secret dies. */
    public function refresh(Request $request, int $id): JsonResponse
    {
        [$w, $d] = $this->ctx($request, $id);
        $cur = SolFubTools::current($d);
        abort_unless($cur && hash_equals($cur->owner, $w), 404, 'No grant to refresh: create one');

        return $this->minted($w, $d, SolFubTools::issue($d, $w), 200);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        [, $d] = $this->ctx($request, $id);

        return $this->reply(['draftId' => $d->id, 'revoked' => SolFubTools::revoke($d)] + SolFubTools::status($d));
    }
}
