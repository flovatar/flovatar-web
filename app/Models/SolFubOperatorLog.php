<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SolFubOperatorLog extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['ok' => 'boolean'];
    }
}
