<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SolFubDraftLayer extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['required' => 'boolean'];
    }
}
