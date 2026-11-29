<?php

namespace App\Services\Crm;

use App\Jobs\Crm\SendCampaignBatch;
use App\Models\Crm\Campaign;
use App\Models\Crm\CampaignSend;
use App\Models\Crm\Contact;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Campaign lifecycle + the scheduler tick (crm:tick, every minute):
 *  - scheduled campaigns whose time has come start (recipients materialised into crm_sends, subscribed only, deduped);
 *  - every sending campaign is checked by the safety breaker, then gets at most one batch per pacing interval:
 *    batch = min(100, rate/60) emails, interval = batch × 3600 / rate seconds (600/h → 10 per minute);
 *  - a claimed batch is sent by SendCampaignBatch on the queue (Idempotency-Key per batch, backoff on 429/5xx);
 *  - batches stuck in "queued" (lost job) are dispatched again with the same key; a campaign with nothing left is sent.
 * All state lives in the database, so deploys/worker restarts never lose or duplicate a batch.
 */
class CampaignRunner
{
    public const STALE_BATCH_MINUTES = 30;

    public function __construct(private MessageBuilder $builder, private ResendClient $client, private SafetyBreaker $breaker)
    {
    }

    /** @return list<string> */
    public function problems(Campaign $campaign): array
    {
        return $this->builder->problems($campaign);
    }

    public function schedule(Campaign $campaign, CarbonInterface $at): void
    {
        $this->assertSendable($campaign);
        if (! in_array($campaign->status, [Campaign::DRAFT, Campaign::SCHEDULED, Campaign::PAUSED], true) || $campaign->started_at) {
            throw new RuntimeException('Only a draft that has not started can be scheduled.');
        }
        $campaign->update(['status' => Campaign::SCHEDULED, 'scheduled_at' => $at, 'paused_reason' => null]);
    }

    public function unschedule(Campaign $campaign): void
    {
        if ($campaign->status === Campaign::SCHEDULED) {
            $campaign->update(['status' => Campaign::DRAFT]);
        }
    }

    /** Start sending now: materialise the audience (idempotent). */
    public function start(Campaign $campaign): void
    {
        if (in_array($campaign->status, [Campaign::SENT, Campaign::CANCELLED], true)) {
            throw new RuntimeException("Campaign is {$campaign->status}.");
        }
        if ($campaign->status === Campaign::SENDING && $campaign->sends()->exists()) {
            return;
        }
        $this->assertSendable($campaign);
        $now = now();
        $campaign->audienceQuery()->select(['id', 'email'])->chunkById(1000, function ($contacts) use ($campaign, $now) {
            CampaignSend::insertOrIgnore($contacts->map(fn (Contact $c) => [
                'campaign_id' => $campaign->id, 'contact_id' => $c->id, 'email' => $c->email, 'status' => 'pending',
                'created_at' => $now, 'updated_at' => $now,
            ])->all());
        });
        $campaign->update([
            'status' => Campaign::SENDING,
            'started_at' => $campaign->started_at ?? $now,
            'recipients_count' => $campaign->sends()->count(),
            'paused_reason' => null,
            'last_batch_at' => null,
        ]);
        Log::info("crm: campaign {$campaign->id} started, {$campaign->recipients_count} recipients");
    }

    public function pause(Campaign $campaign, string $reason = 'Paused by an admin.'): void
    {
        if (in_array($campaign->status, [Campaign::SENDING, Campaign::SCHEDULED], true)) {
            $campaign->update(['status' => Campaign::PAUSED, 'paused_reason' => mb_substr($reason, 0, 250)]);
            Log::warning("crm: campaign {$campaign->id} paused: {$reason}");
        }
    }

    /** Resume a paused campaign. Emails that failed (never accepted by the provider) are retried. */
    public function resume(Campaign $campaign, bool $disableBreaker = false): void
    {
        if ($campaign->status !== Campaign::PAUSED) {
            return;
        }
        if ($disableBreaker) {
            $campaign->breaker_enabled = false;
        }
        if ($campaign->sends()->exists()) {
            $this->assertSendable($campaign);
            $campaign->sends()->where('status', 'failed')->update(['status' => 'pending', 'batch_key' => null, 'error' => null, 'updated_at' => now()]);
            $campaign->status = Campaign::SENDING;
        } else {
            $campaign->status = $campaign->scheduled_at ? Campaign::SCHEDULED : Campaign::DRAFT;
        }
        $campaign->paused_reason = null;
        $campaign->save();
    }

    public function cancel(Campaign $campaign): void
    {
        if (in_array($campaign->status, [Campaign::SENT, Campaign::CANCELLED], true)) {
            return;
        }
        $campaign->update(['status' => Campaign::CANCELLED, 'finished_at' => now()]);
        $campaign->sends()->whereIn('status', ['pending', 'queued'])->update(['status' => 'cancelled', 'updated_at' => now()]);
    }

    /** Send the campaign to one address now ([TEST] subject, inert unsubscribe link); records nothing. */
    public function testSend(Campaign $campaign, string $email): string
    {
        $email = Contact::normalizeEmail($email);
        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException('Not a valid email address.');
        }
        $contact = new Contact(['email' => $email, 'first_name' => 'Test', 'last_name' => 'Recipient']);

        return $this->client->send($this->builder->build($campaign, $contact, null, test: true));
    }

    /** @return array<int, string> campaign id => what happened */
    public function tick(): array
    {
        if (! config('crm.enabled')) {
            return [];
        }
        $done = [];
        foreach (Campaign::where('status', Campaign::SCHEDULED)->where('scheduled_at', '<=', now())->get() as $campaign) {
            try {
                $this->start($campaign);
                $done[$campaign->id] = 'started';
            } catch (RuntimeException $e) {
                $this->pause($campaign, 'Could not start: '.$e->getMessage());
                $done[$campaign->id] = 'start failed';
            }
        }
        foreach (Campaign::where('status', Campaign::SENDING)->get() as $campaign) {
            $done[$campaign->id] = $this->advance($campaign);
        }

        return $done;
    }

    public function batchSize(Campaign $campaign): int
    {
        return max(1, min((int) config('crm.resend.batch_size', 100), intdiv($campaign->ratePerHour(), 60)));
    }

    public function intervalSeconds(Campaign $campaign): int
    {
        return (int) ceil($this->batchSize($campaign) * 3600 / $campaign->ratePerHour());
    }

    private function advance(Campaign $campaign): string
    {
        if ($reason = $this->breaker->check($campaign)) {
            $this->pause($campaign, $reason);

            return 'paused by breaker';
        }
        $this->redispatchStale($campaign);

        $left = $campaign->sends()->whereIn('status', ['pending', 'queued'])->count();
        if ($left === 0) {
            $campaign->update(['status' => Campaign::SENT, 'finished_at' => now()]);
            Log::info("crm: campaign {$campaign->id} finished");

            return 'finished';
        }
        if ($campaign->last_batch_at && now()->lt($campaign->last_batch_at->copy()->addSeconds(max(0, $this->intervalSeconds($campaign) - 5)))) {
            return 'waiting';
        }

        $key = $this->claim($campaign);
        if ($key === null) {
            return 'in flight';
        }
        $campaign->update(['last_batch_at' => now()]);
        SendCampaignBatch::dispatch($campaign->id, $key)->onQueue((string) config('crm.queue', 'default'));

        return 'batch dispatched';
    }

    /** Claim the next pending sends into a new batch; contacts no longer subscribed are skipped here (once). */
    private function claim(Campaign $campaign): ?string
    {
        $key = (string) Str::uuid();
        $claimed = DB::transaction(function () use ($campaign, $key) {
            $sends = $campaign->sends()->where('status', 'pending')->orderBy('id')
                ->limit($this->batchSize($campaign))->lockForUpdate()->with('contact:id,status')->get();
            if ($sends->isEmpty()) {
                return 0;
            }
            [$ok, $gone] = $sends->partition(fn (CampaignSend $s) => $s->contact && $s->contact->status === Contact::SUBSCRIBED);
            if ($gone->isNotEmpty()) {
                CampaignSend::whereIn('id', $gone->pluck('id'))->update(['status' => 'skipped', 'updated_at' => now()]);
            }
            if ($ok->isEmpty()) {
                return -1;
            }
            CampaignSend::whereIn('id', $ok->pluck('id'))->where('status', 'pending')
                ->update(['status' => 'queued', 'batch_key' => $key, 'queued_at' => now(), 'updated_at' => now()]);

            return $ok->count();
        });
        if ($claimed === -1) {
            return $this->claim($campaign); // the whole slice was skipped: take the next one
        }

        return $claimed > 0 ? $key : null;
    }

    /** A batch "queued" for too long lost its job (e.g. a flushed queue): dispatch it again with the same key. */
    private function redispatchStale(Campaign $campaign): void
    {
        $stale = $campaign->sends()->where('status', 'queued')->where('queued_at', '<', now()->subMinutes(self::STALE_BATCH_MINUTES))
            ->distinct()->pluck('batch_key');
        foreach ($stale as $key) {
            $campaign->sends()->where('batch_key', $key)->where('status', 'queued')->update(['queued_at' => now()]);
            SendCampaignBatch::dispatch($campaign->id, (string) $key)->onQueue((string) config('crm.queue', 'default'));
            Log::warning("crm: campaign {$campaign->id} batch {$key} re-dispatched (stale)");
        }
    }

    private function assertSendable(Campaign $campaign): void
    {
        if ($problems = $this->problems($campaign)) {
            throw new RuntimeException(implode(' ', $problems));
        }
    }
}
