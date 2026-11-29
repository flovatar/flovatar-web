<?php

namespace App\Models\Crm;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One campaign email to one contact. status: pending (not claimed yet) → queued (in a batch job) → sent (accepted by
 * Resend, resend_id set) → delivered | bounced | complained | suppressed; or failed / skipped (contact no longer
 * subscribed at send time) / cancelled. Opens/clicks/delays are timestamps.
 */
class CampaignSend extends Model
{
    public const STATUSES = ['pending', 'queued', 'sent', 'delivered', 'bounced', 'complained', 'suppressed', 'failed', 'skipped', 'cancelled'];

    protected $table = 'crm_sends';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'queued_at' => 'datetime',
            'sent_at' => 'datetime',
            'delivered_at' => 'datetime',
            'delayed_at' => 'datetime',
            'bounced_at' => 'datetime',
            'complained_at' => 'datetime',
            'opened_at' => 'datetime',
            'clicked_at' => 'datetime',
        ];
    }

    public function campaign(): BelongsTo
    {
        return $this->belongsTo(Campaign::class, 'campaign_id');
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class, 'contact_id');
    }
}
