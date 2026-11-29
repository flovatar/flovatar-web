<?php

namespace App\Models\Crm;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Email campaign. Lifecycle: draft → scheduled → sending → sent, with paused (manual or safety breaker) and cancelled.
 * Recipients are materialised into crm_sends when sending starts (one row per contact: dedupe by construction).
 *
 * @property int $id
 * @property string $status
 */
class Campaign extends Model
{
    public const DRAFT = 'draft';

    public const SCHEDULED = 'scheduled';

    public const SENDING = 'sending';

    public const SENT = 'sent';

    public const PAUSED = 'paused';

    public const CANCELLED = 'cancelled';

    public const STATUSES = [self::DRAFT, self::SCHEDULED, self::SENDING, self::PAUSED, self::SENT, self::CANCELLED];

    protected $table = 'crm_campaigns';

    protected $guarded = ['id'];

    protected $attributes = ['status' => self::DRAFT, 'breaker_enabled' => true, 'recipients_count' => 0];

    protected function casts(): array
    {
        return [
            'scheduled_at' => 'datetime',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'last_batch_at' => 'datetime',
            'breaker_enabled' => 'boolean',
        ];
    }

    public function list(): BelongsTo
    {
        return $this->belongsTo(ContactList::class, 'list_id');
    }

    public function sends(): HasMany
    {
        return $this->hasMany(CampaignSend::class, 'campaign_id');
    }

    /** Subscribed contacts of the audience (the list/segment, or every subscribed contact when none is set). */
    public function audienceQuery(): Builder
    {
        $q = $this->list ? $this->list->memberQuery() : Contact::query();

        return $q->where('status', Contact::SUBSCRIBED);
    }

    public function ratePerHour(): int
    {
        return max(1, (int) ($this->rate_per_hour ?: config('crm.rate_per_hour', 600)));
    }

    public function fromHeader(): string
    {
        $address = $this->from_address ?: (string) config('crm.from_address');
        $name = $this->from_name ?: (string) config('crm.from_name');
        $name = trim(str_replace(['"', "\r", "\n", '<', '>'], '', $name));

        return $name !== '' ? "{$name} <{$address}>" : $address;
    }

    public function replyTo(): ?string
    {
        return $this->reply_to ?: (config('crm.reply_to') ?: null);
    }

    public function isEditable(): bool
    {
        return in_array($this->status, [self::DRAFT, self::SCHEDULED, self::PAUSED], true);
    }

    /**
     * Counters by send status plus engagement timestamps.
     *
     * @return array{recipients:int, pending:int, queued:int, sent:int, delivered:int, bounced:int, complained:int,
     *               suppressed:int, failed:int, skipped:int, cancelled:int, opened:int, clicked:int, accepted:int}
     */
    public function stats(bool $fresh = false): array
    {
        if ($this->statsMemo !== null && ! $fresh) {
            return $this->statsMemo;
        }
        $by = $this->sends()->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status')->map(fn ($n) => (int) $n);
        $s = ['recipients' => (int) $by->sum()];
        foreach (CampaignSend::STATUSES as $status) {
            $s[$status] = (int) ($by[$status] ?? 0);
        }
        $s['opened'] = $this->sends()->whereNotNull('opened_at')->count();
        $s['clicked'] = $this->sends()->whereNotNull('clicked_at')->count();
        // accepted by the provider (has an email id): the denominator of the breaker rates
        $s['accepted'] = $s['sent'] + $s['delivered'] + $s['bounced'] + $s['complained'] + $s['suppressed'];

        return $this->statsMemo = $s;
    }

    /** @var array<string, int>|null per-instance memo (a page render reads the counters many times) */
    private ?array $statsMemo = null;
}
