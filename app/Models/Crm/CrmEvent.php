<?php

namespace App\Models\Crm;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Provider event (Resend webhook) or local event (unsubscribe, confirm). provider_id = svix-id (dedupe of retries). */
class CrmEvent extends Model
{
    protected $table = 'crm_events';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['data' => 'array', 'occurred_at' => 'datetime'];
    }

    public function send(): BelongsTo
    {
        return $this->belongsTo(CampaignSend::class, 'send_id');
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class, 'contact_id');
    }
}
