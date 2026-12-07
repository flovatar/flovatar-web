<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Solana Core asset of our collections; (kind, flow_id) = the flow_id <-> mint map (app/Chain/Solana, docs/SOLANA-SITE.md §F2) */
class SolAsset extends Model
{
    protected $table = 'sol_assets';

    protected $guarded = ['id'];

    protected $casts = ['attrs' => 'array', 'burnt' => 'boolean', 'chain_seen_at' => 'datetime'];

    public function equips()
    {
        return $this->hasMany(SolEquip::class, 'host_address', 'address');
    }
}
