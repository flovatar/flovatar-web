<?php

namespace App\Models\Crm;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * Audience: a static list (explicit members) or a segment (rules over all contacts: tags any/none, sources,
 * created after). Either way only SUBSCRIBED contacts are ever sent to (Campaign::audienceQuery()).
 *
 * filters (segment): {tags_any: [tag ids], tags_none: [tag ids], sources: [strings], created_after: 'Y-m-d'}
 */
class ContactList extends Model
{
    public const STATIC = 'static';

    public const SEGMENT = 'segment';

    protected $table = 'crm_lists';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['filters' => 'array'];
    }

    public function contacts(): BelongsToMany
    {
        return $this->belongsToMany(Contact::class, 'crm_contact_list', 'list_id', 'contact_id');
    }

    /** All contacts in this audience, any status (callers add the status filter). */
    public function memberQuery(): Builder
    {
        if ($this->type !== self::SEGMENT) {
            return Contact::query()->whereIn('id', fn ($q) => $q->select('contact_id')->from('crm_contact_list')->where('list_id', $this->id));
        }
        $f = (array) $this->filters;
        $q = Contact::query();
        if ($any = array_filter((array) ($f['tags_any'] ?? []))) {
            $q->whereIn('id', fn ($s) => $s->select('contact_id')->from('crm_contact_tag')->whereIn('tag_id', $any));
        }
        if ($none = array_filter((array) ($f['tags_none'] ?? []))) {
            $q->whereNotIn('id', fn ($s) => $s->select('contact_id')->from('crm_contact_tag')->whereIn('tag_id', $none));
        }
        if ($sources = array_filter((array) ($f['sources'] ?? []))) {
            $q->whereIn('source', $sources);
        }
        if (! empty($f['created_after'])) {
            $q->where('created_at', '>=', $f['created_after']);
        }

        return $q;
    }

    public function subscribedCount(): int
    {
        return $this->memberQuery()->where('status', Contact::SUBSCRIBED)->count();
    }
}
