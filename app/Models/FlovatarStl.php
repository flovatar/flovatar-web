<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Latest 3D-printable STL of a Flovatar on R2 (App\Services\Stl\FlovatarStlBuilder). */
class FlovatarStl extends Model
{
    protected $guarded = [];

    protected $casts = [
        'template_ids' => 'array',
        'parts' => 'array',
        'missing' => 'array',
        'generated_at' => 'datetime',
    ];
}
