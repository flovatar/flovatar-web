<?php

namespace App\Http\Controllers\Crm;

use App\Http\Controllers\Controller;
use App\Services\Crm\WebhookProcessor;
use App\Services\Crm\WebhookVerifier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** POST /api/crm/webhooks/resend — svix-signed Resend events (RESEND_WEBHOOK_SECRET). 401 without a valid signature. */
class ResendWebhookController extends Controller
{
    public function handle(Request $request, WebhookVerifier $verifier, WebhookProcessor $processor): JsonResponse
    {
        $body = (string) $request->getContent();
        $id = $request->header('svix-id') ?? $request->header('webhook-id');
        $ok = $verifier->verify(
            config('crm.resend.webhook_secret'),
            $id,
            $request->header('svix-timestamp') ?? $request->header('webhook-timestamp'),
            $request->header('svix-signature') ?? $request->header('webhook-signature'),
            $body,
        );
        if (! $ok) {
            return response()->json(['error' => 'invalid signature'], 401);
        }
        $payload = json_decode($body, true);
        if (! is_array($payload)) {
            return response()->json(['error' => 'invalid payload'], 400);
        }

        return response()->json(['ok' => true, 'result' => $processor->handle((string) $id, $payload)]);
    }
}
