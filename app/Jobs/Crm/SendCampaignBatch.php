<?php

namespace App\Jobs\Crm;

use App\Models\Crm\Campaign;
use App\Models\Crm\CampaignSend;
use App\Services\Crm\CampaignRunner;
use App\Services\Crm\MessageBuilder;
use App\Services\Crm\ResendClient;
use App\Services\Crm\ResendException;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Sends one claimed batch (crm_sends rows with this batch_key, status queued) through POST /emails/batch.
 * Idempotency-Key "crm-c{campaign}-{batch}" is the same on every attempt, so a retry after a timeout never sends twice
 * (Resend keeps keys 24 h). 429/5xx/connection errors: release with Retry-After or exponential backoff (30 s … 15 min).
 * Other errors: the batch fails and the campaign pauses with the reason. Paused campaign: the batch goes back to pending;
 * cancelled: the rows are cancelled. Only ids are serialised, so the job survives deploys and worker restarts.
 */
class SendCampaignBatch implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 10;

    public int $timeout = 120;

    public function __construct(public int $campaignId, public string $batchKey)
    {
    }

    public function handle(ResendClient $client, MessageBuilder $builder): void
    {
        $lock = Cache::lock('crm-batch-'.$this->batchKey, 150);
        if (! $lock->get()) {
            $this->release(30);

            return;
        }
        try {
            $this->send($client, $builder);
        } finally {
            $lock->release();
        }
    }

    private function send(ResendClient $client, MessageBuilder $builder): void
    {
        $campaign = Campaign::find($this->campaignId);
        $sends = CampaignSend::with('contact')->where('campaign_id', $this->campaignId)
            ->where('batch_key', $this->batchKey)->where('status', 'queued')->orderBy('id')->get();
        if (! $campaign || $sends->isEmpty()) {
            return;
        }
        if ($campaign->status === Campaign::CANCELLED) {
            CampaignSend::whereIn('id', $sends->pluck('id'))->update(['status' => 'cancelled', 'updated_at' => now()]);

            return;
        }
        if ($campaign->status !== Campaign::SENDING) {
            CampaignSend::whereIn('id', $sends->pluck('id'))->update(['status' => 'pending', 'batch_key' => null, 'queued_at' => null, 'updated_at' => now()]);

            return;
        }
        $sends = $sends->filter(fn (CampaignSend $s) => $s->contact !== null)->values();
        $payloads = $sends->map(fn (CampaignSend $s) => $builder->build($campaign, $s->contact, $s))->all();

        try {
            $ids = $client->batch($payloads, 'crm-c'.$campaign->id.'-'.$this->batchKey);
        } catch (ResendException $e) {
            if ($e->retryable) {
                $delay = $e->retryAfter ?: min(900, 30 * 2 ** max(0, $this->attempts() - 1));
                CampaignSend::whereIn('id', $sends->pluck('id'))->update(['queued_at' => now(), 'error' => mb_substr($e->getMessage(), 0, 250)]);
                Log::warning("crm: campaign {$campaign->id} batch {$this->batchKey} retry in {$delay}s: {$e->getMessage()}");
                $this->release($delay);

                return;
            }
            CampaignSend::whereIn('id', $sends->pluck('id'))->update(['status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 250), 'updated_at' => now()]);
            app(CampaignRunner::class)->pause($campaign, 'Resend rejected a batch: '.$e->getMessage());

            return;
        }

        $now = now();
        foreach ($sends as $i => $send) {
            $send->forceFill(['status' => 'sent', 'resend_id' => $ids[$i], 'sent_at' => $now, 'error' => null])->save();
        }
    }

    /** Attempts exhausted: give the rows back and pause, so an admin sees it and nothing is lost. */
    public function failed(?Throwable $e): void
    {
        CampaignSend::where('campaign_id', $this->campaignId)->where('batch_key', $this->batchKey)->where('status', 'queued')
            ->update(['status' => 'pending', 'batch_key' => null, 'queued_at' => null, 'updated_at' => now()]);
        if ($campaign = Campaign::find($this->campaignId)) {
            app(CampaignRunner::class)->pause($campaign, 'Sending kept failing (provider errors); paused automatically. '.mb_substr((string) $e?->getMessage(), 0, 120));
        }
    }
}
