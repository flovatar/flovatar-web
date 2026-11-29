<?php

namespace App\Services\Crm;

use App\Models\Crm\Campaign;
use App\Models\Crm\CampaignSend;
use App\Models\Crm\Contact;
use App\Models\Crm\CrmEvent;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;

/**
 * Applies one verified Resend webhook event. The send is found by our crm_send tag (else the Resend email id).
 * Send status only moves "up" (sent < delivered < failed < bounced = suppressed < complained) so out-of-order events
 * never undo a bounce/complaint. Permanent bounces, suppressions and complaints suppress the contact — also for
 * non-campaign emails (e.g. a confirmation mail) when the address is a known contact. Events tagged for another site
 * (crm_site) are ignored: several environments may share one Resend account.
 */
class WebhookProcessor
{
    private const RANK = ['pending' => 0, 'queued' => 0, 'sent' => 1, 'delivered' => 2, 'failed' => 3, 'bounced' => 4, 'suppressed' => 4, 'complained' => 5];

    public function __construct(private SafetyBreaker $breaker, private CampaignRunner $runner)
    {
    }

    /** @return string what happened (for logs/tests) */
    public function handle(string $providerId, array $payload): string
    {
        $type = (string) ($payload['type'] ?? '');
        $data = (array) ($payload['data'] ?? []);
        $tags = $this->tags($data['tags'] ?? []);
        if (isset($tags['crm_site']) && $tags['crm_site'] !== MessageBuilder::siteTag()) {
            return 'other site';
        }
        if (! str_starts_with($type, 'email.')) {
            return 'ignored';
        }
        $short = substr($type, 6);
        $at = $this->time($payload['created_at'] ?? null);
        $emailId = (string) ($data['email_id'] ?? '');

        $send = null;
        if (isset($tags['crm_send']) && ctype_digit($tags['crm_send'])) {
            $send = CampaignSend::find((int) $tags['crm_send']);
        }
        if (! $send && $emailId !== '') {
            $send = CampaignSend::where('resend_id', $emailId)->first();
        }

        try {
            CrmEvent::create([
                'provider_id' => $providerId,
                'type' => $short,
                'resend_id' => $emailId ?: null,
                'send_id' => $send?->id,
                'contact_id' => $send?->contact_id,
                'data' => array_filter([
                    'bounce' => $data['bounce'] ?? null,
                    'suppressed' => $data['suppressed'] ?? null,
                    'failed' => $data['failed'] ?? null,
                    'link' => $data['click']['link'] ?? null,
                ]),
                'occurred_at' => $at,
            ]);
        } catch (QueryException $e) {
            if (CrmEvent::where('provider_id', $providerId)->exists()) {
                return 'duplicate';
            }
            throw $e;
        }

        $permanentBounce = $short === 'bounced' && strcasecmp((string) ($data['bounce']['type'] ?? 'Permanent'), 'Transient') !== 0;
        $contact = $send?->contact;
        if (! $contact && in_array($short, ['bounced', 'complained', 'suppressed'], true) && count((array) ($data['to'] ?? [])) === 1) {
            $contact = Contact::where('email', Contact::normalizeEmail((string) $data['to'][0]))->first();
        }

        if ($send) {
            match ($short) {
                'delivered' => $this->advance($send, 'delivered', ['delivered_at' => $at]),
                'delivery_delayed' => $send->update(['delayed_at' => $send->delayed_at ?? $at]),
                'bounced' => $permanentBounce
                    ? $this->advance($send, 'bounced', ['bounced_at' => $at])
                    : $send->update(['delayed_at' => $send->delayed_at ?? $at]),
                'complained' => $this->advance($send, 'complained', ['complained_at' => $at]),
                'suppressed' => $this->advance($send, 'suppressed', ['bounced_at' => $at]),
                'failed' => $this->advance($send, 'failed', ['error' => mb_substr((string) ($data['failed']['reason'] ?? 'failed'), 0, 250)]),
                'opened' => $send->update(['opened_at' => $send->opened_at ?? $at]),
                'clicked' => $send->update(['clicked_at' => $send->clicked_at ?? $at, 'opened_at' => $send->opened_at ?? $at]),
                default => null,
            };
        }

        if ($contact) {
            if ($permanentBounce) {
                $contact->suppress(Contact::BOUNCED, 'bounced');
            } elseif ($short === 'suppressed') {
                $contact->suppress(Contact::BOUNCED, 'suppressed');
            } elseif ($short === 'complained') {
                $contact->suppress(Contact::COMPLAINED, 'complained');
            } elseif ($send) {
                $contact->forceFill(['last_event' => $short === 'bounced' ? 'soft_bounce' : $short, 'last_event_at' => $at])->save();
            }
        }

        if ($send && in_array($short, ['bounced', 'complained', 'suppressed'], true)) {
            $campaign = $send->campaign;
            if ($campaign && $campaign->status === Campaign::SENDING && ($reason = $this->breaker->check($campaign))) {
                $this->runner->pause($campaign, $reason);
            }
        }

        return $send ? 'applied' : 'stored';
    }

    private function advance(CampaignSend $send, string $status, array $extra): void
    {
        $extra = array_filter($extra, fn ($v, $k) => $send->{$k} === null, ARRAY_FILTER_USE_BOTH);
        if ((self::RANK[$status] ?? 0) > (self::RANK[$send->status] ?? 0)) {
            $extra['status'] = $status;
        }
        if ($extra) {
            $send->update($extra);
        }
    }

    /** Webhook tags arrive as {name: value}; accept [{name, value}] too. */
    private function tags(mixed $tags): array
    {
        $out = [];
        foreach ((array) $tags as $k => $v) {
            if (is_array($v) && isset($v['name'])) {
                $out[(string) $v['name']] = (string) ($v['value'] ?? '');
            } elseif (is_string($k)) {
                $out[$k] = (string) $v;
            }
        }

        return $out;
    }

    private function time(mixed $value): Carbon
    {
        try {
            return $value ? Carbon::parse((string) $value)->utc() : now();
        } catch (\Throwable) {
            return now();
        }
    }
}
