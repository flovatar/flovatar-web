<?php

namespace App\Services\Crm;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Minimal Resend REST client (Laravel HTTP client, so tests fake it with Http::fake). A sending-only API key is enough:
 * POST /emails and POST /emails/batch (≤ 100 emails, response ids in request order). Idempotency-Key makes retries of
 * the same batch safe for 24 h. Errors raise ResendException (retryable: 429, 5xx, connection errors).
 */
class ResendClient
{
    public function configured(): bool
    {
        return (string) config('crm.resend.key') !== '';
    }

    /**
     * @param  list<array<string, mixed>>  $emails
     * @return list<string> email ids, same order as $emails
     */
    public function batch(array $emails, string $idempotencyKey): array
    {
        $response = $this->call('/emails/batch', $emails, $idempotencyKey);
        $ids = array_map(fn ($row) => (string) ($row['id'] ?? ''), (array) $response->json('data', []));
        if (count($ids) !== count($emails) || in_array('', $ids, true)) {
            throw new ResendException('unexpected batch response', $response->status());
        }

        return $ids;
    }

    /** @param  array<string, mixed>  $email */
    public function send(array $email, ?string $idempotencyKey = null): string
    {
        $id = (string) $this->call('/emails', $email, $idempotencyKey)->json('id', '');
        if ($id === '') {
            throw new ResendException('unexpected send response', 200);
        }

        return $id;
    }

    private function call(string $path, array $body, ?string $idempotencyKey): Response
    {
        if (! $this->configured()) {
            throw new ResendException('Resend API key not configured', 0);
        }
        try {
            $response = $this->http($idempotencyKey)->post(rtrim((string) config('crm.resend.base_url'), '/').$path, $body);
        } catch (ConnectionException $e) {
            throw new ResendException('connection error', 0, retryable: true);
        }
        if ($response->successful()) {
            return $response;
        }
        $status = $response->status();
        $retryAfter = (int) ($response->header('Retry-After') ?: $response->header('ratelimit-reset') ?: 0);
        $name = (string) ($response->json('name') ?? '');
        $message = mb_substr((string) ($response->json('message') ?? ''), 0, 160);

        throw new ResendException(trim("HTTP {$status} {$name} {$message}"), $status, $status === 429 || $status >= 500, $retryAfter ?: null);
    }

    private function http(?string $idempotencyKey): PendingRequest
    {
        $headers = ['User-Agent' => 'crm/1.0 ('.parse_url((string) config('app.url'), PHP_URL_HOST).')'];
        if ($idempotencyKey) {
            $headers['Idempotency-Key'] = $idempotencyKey;
        }

        return Http::withToken((string) config('crm.resend.key'))
            ->acceptJson()
            ->asJson()
            ->withHeaders($headers)
            ->timeout((int) config('crm.resend.timeout', 20));
    }
}
