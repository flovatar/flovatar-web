@extends('sol-market.layout')
@section('title', 'Market')
@section('content')
<div class="sm-market" x-data="solMarket">
    <section class="si-hero sm-hero">
        <p class="si-kicker">The other side · Flovatar on Solana</p>
        <h1 class="si-h1">The ĐUST Market</h1>
        <p class="si-lead">Buy and sell Flovatars, Flobits and every Flovatar item for ĐUST or SOL. Sellers keep the full price; every sale pays the 5% creator royalty.</p>
        <div class="si-row">
            <a class="si-btn si-btn--cta si-btn--big" href="/market/me" data-test="cta-sell">Sell an item</a>
            <a class="si-btn si-btn--ghost" href="/get-dust">Get ĐUST</a>
        </div>
    </section>

    <section class="si-panel" data-test="floors">
        <div class="si-panel-head"><h2 class="si-h2">Floor</h2><small class="si-muted" x-show="updatedAt" x-text="'Read from Solana ' + new Date(updatedAt * 1000).toLocaleTimeString()"></small></div>
        <div class="sm-floors">
            <template x-for="k in kinds" :key="k.id">
                <button type="button" class="sm-floor" :class="{'is-on': kind === k.id}" @click="kind = kind === k.id ? 'all' : k.id">
                    <b x-text="k.label"></b>
                    <span><small>ĐUST</small> <span x-text="floorOf(k.id, 'dust')"></span></span>
                    <span><small>SOL</small> <span x-text="floorOf(k.id, 'sol')"></span></span>
                    <small class="si-muted" x-text="k.count + ' listed'"></small>
                </button>
            </template>
            <p class="si-empty" x-show="!loading && !kinds.length">Nothing is listed yet.</p>
        </div>
    </section>

    <section class="si-panel">
        <div class="si-panel-head sm-filters">
            <div class="si-filter" role="group" aria-label="Kind">
                <button type="button" class="si-chip" :class="{'is-on': kind === 'all'}" @click="kind = 'all'">All</button>
                <template x-for="k in kinds" :key="k.id">
                    <button type="button" class="si-chip" :class="{'is-on': kind === k.id}" @click="kind = k.id" x-text="k.label"></button>
                </template>
            </div>
            <div class="si-filter" role="group" aria-label="Currency">
                <template x-for="c in [['all', 'Any price'], ['dust', 'ĐUST'], ['sol', 'SOL']]" :key="c[0]">
                    <button type="button" class="si-chip" :class="{'is-on': currency === c[0]}" @click="currency = c[0]" x-text="c[1]" :data-currency="c[0]"></button>
                </template>
            </div>
            <input class="si-input sm-search" type="search" x-model="q" placeholder="Search name or trait" aria-label="Search name or trait">
            <select class="si-input sm-sort" x-model="sort" aria-label="Sort">
                <option value="price">Price: low to high</option>
                <option value="price-desc">Price: high to low</option>
                <option value="name">Name</option>
            </select>
        </div>
        <p class="si-muted" x-show="loading">Reading the market from Solana…</p>
        <p class="si-error" x-show="error" x-text="error"></p>
        <div class="si-grid" data-test="listings">
            <template x-for="l in shown" :key="l.asset">
                <a class="si-card sm-card" :href="itemUrl(l.asset)" :data-asset="l.asset">
                    <span class="si-card-art sm-art"><img :src="art(l)" :class="{'is-template': l.kind === 'flobit'}" :alt="l.name" loading="lazy" x-on:error="artFallback($event, l.asset)"></span>
                    <span class="si-card-meta">
                        <b x-text="l.name"></b>
                        <span class="sm-price" :class="l.currency ? 'is-dust' : 'is-sol'" x-text="price(l.amount, l.currency)"></span>
                        <small x-text="kindLabel(l.kind) + (isMine(l) ? ' · yours' : '')"></small>
                    </span>
                    <span class="sm-venue" :class="'is-' + l.venue" x-text="l.venue === 'flovatar' ? 'Flovatar' : 'Tensor'"></span>
                </a>
            </template>
        </div>
        <p class="si-empty" x-show="!loading && !error && listings.length && !shown.length">No listing matches these filters.</p>
        <p class="si-empty" x-show="!loading && !error && !listings.length">No item is listed yet. <a href="/market/me">List one of yours</a>.</p>
    </section>
</div>
@endsection
