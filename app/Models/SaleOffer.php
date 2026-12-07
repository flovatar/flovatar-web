<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\AsCollection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class SaleOffer extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected $casts = [
        'flow_metadata' => AsCollection::class
    ];

    public function item()
    {
        return $this->morphTo();
    }
    public function flovatar()
    {
        return $this->belongsTo(Flovatar::class, 'item_id')
            ->whereItemType(Flovatar::class);
    }
    public function dustCollectible()
    {
        return $this->belongsTo(DustCollectible::class, 'item_id')
            ->whereItemType(DustCollectible::class);
    }
    public function component()
    {
        return $this->belongsTo(FlovatarComponent::class, 'item_id')
            ->whereItemType(FlovatarComponent::class);
    }

    public function scopeIsFlovatar($query){
        return $query->whereItemType('App\Models\Flovatar');
    }
    public function scopeIsComponent($query){
        return $query->whereItemType('App\Models\FlovatarComponent');
    }
    /**
     * Hide listings of blocklisted sellers and flagged NFTs (2026-11-16 incident).
     */
    public function scopeNotBlocked($query){
        $addresses = \App\Support\Blocklist::addresses();
        if(count($addresses) > 0){
            $query->whereNotIn('sale_offers.flow_address', $addresses);
        }
        return $query->whereNotExists(function ($q) {
            $q->selectRaw('1')->from('flagged_items')
                ->whereColumn('flagged_items.item_type', 'sale_offers.item_type')
                ->whereColumn('flagged_items.flow_id', 'sale_offers.flow_id');
        });
    }

    public function scopeIsDustCollectible($query){
        return $query->whereItemType('App\Models\DustCollectible');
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
