<?php

namespace App\Http\Controllers;

use App\Chain\Solana\Art;
use App\Chain\Solana\Reader;
use App\Services\Render\Rasterizer;
use App\Services\Render\SvgFlattener;
use App\Support\SolanaData;
use Atymic\Twitter\Facade\Twitter;
use Illuminate\Support\Facades\Session;
use Throwable;

/**
 * Twitter/X profile picture from a Flovatar on Solana (routes/solana-w1.php, docs/SOLANA-SITE.md §Twitter): the Solana
 * twin of TwitterController::setProfileImage. `flovatars/{id}/{solana address}/twitter`: the Flovatar must be owned by
 * that address right now (fresh chain read, not just the index); the picture is the Flovatar as it looks on Solana (Flow
 * face + its Solana Flobits), rasterized to a 400 px PNG. Twitter sign-in reuses the Flow site's OAuth flow.
 */
class SolanaTwitterController extends Controller
{
    public function profile(string $id, string $address)
    {
        if (! Session::has('oauth_request_token')) {
            Session::put('twitter_redirect', request()->url());

            return app(TwitterController::class)->login();
        }
        try {
            $item = (app()->bound(Reader::class) ? app(Reader::class) : Reader::make())->item('flovatar', $id, true);
        } catch (Throwable $e) {
            report($e);
            abort(503, 'Solana did not answer. Try again in a minute.');
        }
        if (! $item || ($item['owner'] ?? null) !== $address) {
            abort(404);
        }
        $svg = Art::flovatarSvg($id, $item['slots'] ?? []);
        if ($svg === null) {
            abort(404);
        }
        $png = app(Rasterizer::class)->png((new SvgFlattener)->flatten($svg), 400, 400);
        Twitter::postProfileImage(['image' => base64_encode($png)]);

        return redirect(SolanaData::itemPath('flovatar', $id));
    }
}
