@extends('sol-market.layout')
@section('title', 'My items')
@section('content')
<div class="sm-me" x-data="solMarketMe">
    <section class="si-hero sm-hero">
        <h1 class="si-h1">My items</h1>
        <p class="si-lead" x-show="!$store.sol.connected">Connect your Solana account to list your Flovatars and items for ĐUST or SOL.</p>
        <button type="button" class="si-btn si-btn--cta" x-show="!$store.sol.connected" @click="$store.sol.open = true">Connect</button>
    </section>
    <template x-if="$store.sol.connected">
        <div>
            <section class="si-panel" data-test="my-listings">
                <div class="si-panel-head"><h2 class="si-h2">For sale <small class="si-muted" x-text="listings.length"></small></h2></div>
                <div class="si-grid">
                    <template x-for="l in listings" :key="l.asset">
                        <a class="si-card sm-card" :href="itemUrl(l.asset)" :data-asset="l.asset">
                            <span class="si-card-art sm-art"><img :src="art(l)" :class="{'is-template': l.kind === 'flobit'}" :alt="l.name" loading="lazy" x-on:error="artFallback($event, l.asset)"></span>
                            <span class="si-card-meta"><b x-text="l.name"></b><span class="sm-price" :class="l.currency ? 'is-dust' : 'is-sol'" x-text="price(l.amount, l.currency)"></span><small>Change price or delist →</small></span>
                        </a>
                    </template>
                </div>
                <p class="si-empty" x-show="!$store.sol.loading && !listings.length">Nothing listed.</p>
            </section>
            <section class="si-panel" data-test="my-items">
                <div class="si-panel-head"><h2 class="si-h2">In your account <small class="si-muted" x-text="items.length"></small></h2><p class="si-muted" x-show="$store.sol.loading">Reading your account…</p></div>
                <div class="si-grid">
                    <template x-for="i in items" :key="i.asset">
                        <a class="si-card sm-card" :href="itemUrl(i.asset)" :data-asset="i.asset">
                            <span class="si-card-art sm-art"><img :src="art(i)" :class="{'is-template': i.kind === 'flobit'}" :alt="i.name" loading="lazy" x-on:error="artFallback($event, i.asset)"></span>
                            <span class="si-card-meta"><b x-text="i.name"></b><small x-text="kindLabel(i.kind) + ' · Sell →'"></small></span>
                        </a>
                    </template>
                </div>
                <p class="si-empty" x-show="!$store.sol.loading && !items.length">No Flovatar item in this account. Bring yours through <a href="{{ $boot['portalUrl'] }}">the Portal</a>.</p>
            </section>
        </div>
    </template>
</div>
@endsection
