<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A Flobit worn by a Solana host (slot from the on-chain category map) (app/Chain/Solana, docs/SOLANA-SITE.md §F2) */
class SolEquip extends Model
{
    protected $table = 'sol_equips';

    protected $guarded = ['id'];
}
