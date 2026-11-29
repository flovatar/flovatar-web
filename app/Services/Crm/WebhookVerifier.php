<?php

namespace App\Services\Crm;

/**
 * Svix webhook signature check (what Resend uses): base64(HMAC-SHA256(key, "{id}.{timestamp}.{raw body}")) must match
 * one of the space-separated "v1,<sig>" entries; key = base64-decoded secret without its "whsec_" prefix; the timestamp
 * must be within 5 minutes (replay protection).
 */
class WebhookVerifier
{
    public const TOLERANCE = 300;

    public function verify(?string $secret, ?string $id, ?string $timestamp, ?string $signature, string $body, ?int $now = null): bool
    {
        if (! $secret || ! $id || ! $timestamp || ! $signature || ! ctype_digit($timestamp)) {
            return false;
        }
        if (abs(($now ?? time()) - (int) $timestamp) > self::TOLERANCE) {
            return false;
        }
        $key = base64_decode(str_starts_with($secret, 'whsec_') ? substr($secret, 6) : $secret, true);
        if ($key === false || $key === '') {
            return false;
        }
        $expected = base64_encode(hash_hmac('sha256', "{$id}.{$timestamp}.{$body}", $key, true));
        foreach (preg_split('/\s+/', trim($signature)) as $part) {
            [$version, $sig] = array_pad(explode(',', $part, 2), 2, '');
            if ($version === 'v1' && hash_equals($expected, $sig)) {
                return true;
            }
        }

        return false;
    }
}
