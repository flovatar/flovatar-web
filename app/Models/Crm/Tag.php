<?php

namespace App\Models\Crm;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/** Free-form contact label (e.g. the source system's group). Segments filter on tags. */
class Tag extends Model
{
    protected $table = 'crm_tags';

    protected $guarded = ['id'];

    public function contacts(): BelongsToMany
    {
        return $this->belongsToMany(Contact::class, 'crm_contact_tag', 'tag_id', 'contact_id');
    }
}
