@extends('sol-market.layout')
@section('content')
<div class="sm-me" x-data="solMarketMe">
    <header class="sm-head">
        <h1 class="v2-giant">My items</h1>
        <p class="v2-lede" x-show="!$store.sol.connected">Connect your Solana wallet to list your Flovatars and items for ĐUST or SOL.</p>
        <button type="button" class="v2-btn" x-show="!$store.sol.connected" @click="$store.sol.connect()" data-test="connect">Connect wallet</button>
    </header>
    <template x-if="$store.sol.connected">
        <div>
            <section data-test="my-listings">
                <h2 class="sol-h2">For sale <span class="sol-chip__n" x-text="listings.length"></span></h2>
                <ul class="sol-grid">
                    <template x-for="l in listings" :key="l.asset">
                        <li class="sol-card" data-chain="solana">
                            <a class="sol-card__link" :href="itemUrl(l.asset)" :data-asset="l.asset">
                                <span class="sol-card__img" :class="{'sol-card__img--tpl': l.kind === 'flobit'}"><img :src="art(l)" :alt="l.name" loading="lazy" x-on:error="artFallback($event, l.asset)"></span>
                                <span class="sol-card__body"><span class="sol-card__title" x-text="l.name"></span><span class="sm-price" :class="l.currency ? 'is-dust' : 'is-sol'" x-text="price(l.amount, l.currency)"></span><small class="sol-note">Change price or delist →</small></span>
                            </a>
                        </li>
                    </template>
                </ul>
                <p class="sol-note" x-show="!$store.sol.loading && !listings.length">Nothing listed.</p>
            </section>
            <section data-test="my-items">
                <h2 class="sol-h2">In your wallet <span class="sol-chip__n" x-text="items.length"></span></h2>
                <p class="sol-note" x-show="$store.sol.loading">Reading your wallet…</p>
                <ul class="sol-grid">
                    <template x-for="i in items" :key="i.asset">
                        <li class="sol-card" data-chain="solana">
                            <a class="sol-card__link" :href="itemUrl(i.asset)" :data-asset="i.asset">
                                <span class="sol-card__img" :class="{'sol-card__img--tpl': i.kind === 'flobit'}"><img :src="art(i)" :alt="i.name" loading="lazy" x-on:error="artFallback($event, i.asset)"></span>
                                <span class="sol-card__body"><span class="sol-card__title" x-text="i.name"></span><small class="sol-note" x-text="kindLabel(i.kind) + ' · Sell →'"></small></span>
                            </a>
                        </li>
                    </template>
                </ul>
                <p class="sol-note" x-show="!$store.sol.loading && !items.length">No Flovatar item in this wallet. Bring yours through <a href="{{ $boot['portalUrl'] }}">the Portal</a>.</p>
            </section>
        </div>
    </template>
</div>
@endsection
