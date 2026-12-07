@extends('sol-market.layout')
@section('content')
<div class="sm-market" x-data="solMarket">
    <header class="sm-head">
        <p class="v2-kicker"><span aria-hidden="true">&#9670;</span> Flovatar on Solana</p>
        <h1 class="v2-giant">The ĐUST Market</h1>
        <p class="v2-lede">Buy and sell Flovatars, Flobits and every Flovatar item for ĐUST or SOL. Sellers keep the full price; every sale pays the 5% creator royalty.</p>
        <p class="sol-row">
            <a class="v2-btn" href="/market/me" data-test="cta-sell">Sell an item</a>
            <a class="v2-btn v2-btn--ghost" href="/get-dust">Get ĐUST</a>
        </p>
    </header>

    <section class="v2-card sm-panel" data-test="floors">
        <div class="sm-panel-head"><h2 class="sol-h3">Floor</h2><small class="sol-note" x-show="updatedAt" x-text="'Read from Solana ' + new Date(updatedAt * 1000).toLocaleTimeString()"></small></div>
        <div class="sm-floors">
            <template x-for="k in kinds" :key="k.id">
                <button type="button" class="sm-floor" :class="{'is-on': kind === k.id}" @click="kind = kind === k.id ? 'all' : k.id">
                    <b x-text="k.label"></b>
                    <span><small>ĐUST</small> <span x-text="floorOf(k.id, 'dust')"></span></span>
                    <span><small>SOL</small> <span x-text="floorOf(k.id, 'sol')"></span></span>
                    <small x-text="k.count + ' listed'"></small>
                </button>
            </template>
            <p class="sol-note" x-show="!loading && !kinds.length">Nothing is listed yet.</p>
        </div>
    </section>

    <div class="sol-filters sm-filters">
        <div class="sol-chainfilter" role="group" aria-label="Kind">
            <button type="button" class="sol-chip" :class="{'is-on': kind === 'all'}" @click="kind = 'all'">All</button>
            <template x-for="k in kinds" :key="k.id">
                <button type="button" class="sol-chip" :class="{'is-on': kind === k.id}" @click="kind = k.id" x-text="k.label"></button>
            </template>
        </div>
        <div class="sol-chainfilter" role="group" aria-label="Currency">
            <template x-for="c in [['all', 'Any price'], ['dust', 'ĐUST'], ['sol', 'SOL']]" :key="c[0]">
                <button type="button" class="sol-chip" :class="{'is-on': currency === c[0]}" @click="currency = c[0]" x-text="c[1]" :data-currency="c[0]"></button>
            </template>
        </div>
        <input class="sol-input" type="search" x-model="q" placeholder="Search name or trait" aria-label="Search name or trait">
        <select class="sol-input" x-model="sort" aria-label="Sort">
            <option value="price">Price: low to high</option>
            <option value="price-desc">Price: high to low</option>
            <option value="name">Name</option>
        </select>
    </div>
    <p class="sol-note" x-show="loading">Reading the market from Solana…</p>
    <p class="sol-status is-err" x-show="error" x-text="error"></p>
    <ul class="sol-grid" data-test="listings">
        <template x-for="l in shown" :key="l.asset">
            <li class="sol-card" data-chain="solana">
                <a class="sol-card__link" :href="itemUrl(l.asset)" :data-asset="l.asset">
                    <span class="sol-card__img" :class="{'sol-card__img--tpl': l.kind === 'flobit'}"><img :src="art(l)" :alt="l.name" loading="lazy" x-on:error="artFallback($event, l.asset)"></span>
                    <span class="sol-card__body">
                        <span class="sol-card__title" x-text="l.name"></span>
                        <span class="sm-price" :class="l.currency ? 'is-dust' : 'is-sol'" x-text="price(l.amount, l.currency)"></span>
                        <span class="sol-card__meta"><span class="v2-tag v2-tag--muted" x-text="kindLabel(l.kind) + (isMine(l) ? ' · yours' : '')"></span><span class="sm-venue" :class="'is-' + l.venue" x-text="l.venue === 'flovatar' ? 'Flovatar' : 'Tensor'"></span></span>
                    </span>
                </a>
            </li>
        </template>
    </ul>
    <p class="sol-note" x-show="!loading && !error && listings.length && !shown.length">No listing matches these filters.</p>
    <p class="sol-note" x-show="!loading && !error && !listings.length">No item is listed yet. <a href="/market/me">List one of yours</a>.</p>
</div>
@endsection
