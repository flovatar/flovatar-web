<?php

namespace App\Http\Controllers\SolFub;

use App\Http\Controllers\Controller;
use App\Support\SolFub;
use App\Support\SolWalletAuth;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** Solana wallet sign-in for the FUB studio (App\Support\SolWalletAuth). */
class SolFubAuthController extends Controller
{
    public function challenge(Request $request): JsonResponse
    {
        $address = (string) $request->input('address', '');
        if (! SolFub::isAddress($address)) {
            throw ValidationException::withMessages(['address' => 'A Solana address is required']);
        }

        return response()->json(SolWalletAuth::challenge($request, $address));
    }

    public function verify(Request $request): JsonResponse
    {
        $address = (string) $request->input('address', '');
        if (! SolFub::isAddress($address) || ! SolWalletAuth::verify($request, $address, (string) $request->input('signature', ''))) {
            return response()->json(['message' => 'The signature was not accepted. Please sign in again.'], 422);
        }

        return response()->json(['wallet' => $address]);
    }

    public function me(Request $request): JsonResponse
    {
        return response()->json(['wallet' => SolWalletAuth::wallet($request)]);
    }

    public function logout(Request $request): JsonResponse
    {
        SolWalletAuth::logout($request);

        return response()->json(['wallet' => null]);
    }
}
