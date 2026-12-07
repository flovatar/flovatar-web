<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Casts\AsCollection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Sale extends Model
{
    use HasFactory;

    protected $casts = [
        'completed_at' => 'datetime'
    ];

    protected $guarded = [];

    /**
     * Hide sales where a blocklisted address (2026-11-16 incident) is buyer or seller.
     */
    public function scopeNotBlocked($query)
    {
        $addresses = \App\Support\Blocklist::addresses();
        if (count($addresses) > 0) {
            $query->where(function ($q) use ($addresses) {
                $q->whereNull('sales.flow_buyer_address')->orWhereNotIn('sales.flow_buyer_address', $addresses);
            })->where(function ($q) use ($addresses) {
                $q->whereNull('sales.flow_seller_address')->orWhereNotIn('sales.flow_seller_address', $addresses);
            });
        }
        return $query;
    }

    public function item()
    {
        return $this->morphTo();
    }

    /** ĐUST rows (testnet, from the removed Flow ĐUST market) never show in the FLOW/Dapper lists. */
    public function scopeNotDust($query){
        $table = $this->getTable();
        return $query->where(function ($q) use ($table) {
            $q->whereNull($table.'.currency')->orWhere($table.'.currency', '!=', \App\Support\DustMarket::CURRENCY);
        });
    }

    /** Public lists (legacy callers): FLOW/Dapper rows only, whatever currency was asked for. */
    public function scopeCurrencyFilter($query, $currency = null, $dapper = false){
        return $this->scopeNotDust($query);
    }

    /** Public lists that show every currency: FLOW/Dapper rows only. */
    public function scopeMarketVisible($query){
        return $this->scopeNotDust($query);
    }

    /** Currency code for the API/UI (legacy rows without the column: is_dapper → DUC, else FLOW). */
    public function getCurrencyCodeAttribute(){
        return \App\Support\DustMarket::currencyOf($this);
    }
}
