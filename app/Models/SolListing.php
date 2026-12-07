<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Tensor Marketplace (TCMP) listing of one of our assets (app/Chain/Solana, docs/SOLANA-SITE.md §F2) */
class SolListing extends Model
{
    protected $table = 'sol_listings';

    protected $guarded = ['id'];

    protected $casts = ['expiry' => 'datetime', 'chain_seen_at' => 'datetime', 'data' => 'array'];
}
