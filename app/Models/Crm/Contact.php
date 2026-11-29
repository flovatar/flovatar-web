<?php

namespace App\Models\Crm;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * CRM contact. Only status "subscribed" is ever mailed. Suppressed statuses (unsubscribed, bounced, complained) are
 * sticky: imports and the newsletter form never turn them back into "subscribed" (only a double opt-in confirmation
 * by the person can, and never for bounced/complained).
 *
 * @property int $id
 * @property string $email
 * @property string $status
 */
class Contact extends Model
{
    public const SUBSCRIBED = 'subscribed';

    public const UNSUBSCRIBED = 'unsubscribed';

    public const BOUNCED = 'bounced';

    public const COMPLAINED = 'complained';

    public const PENDING = 'pending';

    public const STATUSES = [self::SUBSCRIBED, self::PENDING, self::UNSUBSCRIBED, self::BOUNCED, self::COMPLAINED];

    /** Higher = stronger suppression; an import may only move a contact up this ladder (or pending → subscribed). */
    public const SUPPRESSION_RANK = [self::PENDING => 0, self::SUBSCRIBED => 1, self::UNSUBSCRIBED => 2, self::BOUNCED => 3, self::COMPLAINED => 4];

    protected $table = 'crm_contacts';

    protected $guarded = ['id'];

    protected $hidden = ['unsubscribe_token', 'confirm_token'];

    protected function casts(): array
    {
        return [
            'consent_at' => 'datetime',
            'confirm_sent_at' => 'datetime',
            'confirmed_at' => 'datetime',
            'unsubscribed_at' => 'datetime',
            'last_event_at' => 'datetime',
            'meta' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (Contact $c) {
            $c->email = self::normalizeEmail($c->email);
            $c->unsubscribe_token ??= self::newToken();
            $c->status ??= self::PENDING;
        });
        static::updating(function (Contact $c) {
            if ($c->isDirty('email')) {
                $c->email = self::normalizeEmail($c->email);
            }
        });
    }

    public static function normalizeEmail(?string $email): string
    {
        return strtolower(trim((string) $email));
    }

    public static function newToken(): string
    {
        return Str::random(40);
    }

    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(Tag::class, 'crm_contact_tag', 'contact_id', 'tag_id');
    }

    public function lists(): BelongsToMany
    {
        return $this->belongsToMany(ContactList::class, 'crm_contact_list', 'contact_id', 'list_id');
    }

    public function sends(): HasMany
    {
        return $this->hasMany(CampaignSend::class, 'contact_id');
    }

    public function scopeSubscribed(Builder $q): Builder
    {
        return $q->where('status', self::SUBSCRIBED);
    }

    public function isSuppressed(): bool
    {
        return in_array($this->status, [self::UNSUBSCRIBED, self::BOUNCED, self::COMPLAINED], true);
    }

    /** Move to a suppressed status (never "downgrades" e.g. complained → unsubscribed). */
    public function suppress(string $status, string $event): void
    {
        if ((self::SUPPRESSION_RANK[$status] ?? 0) > (self::SUPPRESSION_RANK[$this->status] ?? 0)) {
            $this->status = $status;
        }
        if ($status === self::UNSUBSCRIBED && ! $this->unsubscribed_at) {
            $this->unsubscribed_at = now();
        }
        $this->last_event = $event;
        $this->last_event_at = now();
        $this->save();
    }

    public function unsubscribeUrl(?int $campaignId = null): string
    {
        return rtrim((string) config('crm.public_url'), '/').'/api/crm/unsubscribe/'.$this->unsubscribe_token
            .($campaignId ? '?c='.$campaignId : '');
    }

    public function displayName(): string
    {
        return trim(($this->first_name ?? '').' '.($this->last_name ?? ''));
    }
}
