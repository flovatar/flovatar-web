<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** What the Solana webhook / backfill saw (app/Chain/Solana, docs/SOLANA-SITE.md §F2) */
class SolEvent extends Model
{
    protected $table = 'sol_events';

    protected $guarded = ['id'];

    protected $casts = ['data' => 'array', 'block_time' => 'datetime'];
}
