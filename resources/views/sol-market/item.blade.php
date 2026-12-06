@extends('sol-market.layout')
@section('title', 'Item')
@section('content')
<div class="sm-item" x-data="solMarketItem">
    <p><a class="si-link" href="/market">← Market</a></p>
    <p class="si-muted" x-show="loading">Reading the item from Solana…</p>
    <p class="si-error" x-show="error" x-text="error"></p>
    <template x-if="item">
        <div class="sm-item-grid">
            <div class="sm-item-art si-panel"><img :src="art(item)" :class="{'is-template': item.kind === 'flobit'}" :alt="item.name" x-on:error="artFallback($event, asset)"></div>
            <div class="sm-item-side">
                <p class="si-kicker" x-text="kindLabel(item.kind)"></p>
                <h1 class="si-h1 sm-item-name" x-text="item.name" data-test="item-name"></h1>
                <p class="si-muted">
                    <span x-show="!listing">Held by <a :href="explorerAddr(item.holder)" target="_blank" rel="noopener" x-text="short(item.holder)"></a></span>
                    <span x-show="listing">Listed by <a :href="explorerAddr(item.holder)" target="_blank" rel="noopener" x-text="short(item.holder)"></a> · <span x-text="listing && venueLabel(listing.venue)"></span></span>
                    <span x-show="mine"> (you)</span>
                </p>

                {{-- BUY --}}
                <section class="si-panel sm-buy" x-show="listing && !mine" data-test="buy-panel">
                    <p class="sm-big-price" x-text="listing && price(listing.amount, listing.currency)"></p>
                    <dl class="sm-quote" x-show="quote">
                        <dt>Price</dt><dd x-text="quote && price(quote.price, listing.currency)"></dd>
                        <dt>Creator royalty (<span x-text="(item.royaltyBps / 100) + '%'"></span>)</dt><dd x-text="quote && price(quote.royalty, listing.currency)"></dd>
                        <dt>Marketplace fee (2%)</dt><dd x-text="quote && price(quote.takerFee, listing.currency)"></dd>
                        <dt><b>You pay</b></dt><dd><b data-test="total" x-text="quote && price(quote.total, listing.currency)"></b></dd>
                    </dl>
                    <p class="si-note" x-show="$store.sol.connected && canAfford === false">Not enough <span x-text="listing && listing.currency ? 'ĐUST' : 'SOL'"></span> in this account. <a href="/get-dust" x-show="listing && listing.currency">Get ĐUST</a></p>
                    <p class="si-note" x-show="listing && listing.expired">This listing has expired.</p>
                    <template x-if="trading">
                        <button type="button" class="si-btn si-btn--cta si-btn--big" data-test="buy" @click="buy()" :disabled="busy || (listing && listing.expired)" x-text="$store.sol.connected ? 'Buy for ' + (quote ? price(quote.total, listing.currency) : '') : 'Connect to buy'"></button>
                    </template>
                    <p class="si-small si-muted" x-show="listing && listing.currency">You also need a little SOL for the network fee (and ≈ 0.002 SOL if the seller has never held ĐUST).</p>
                </section>

                {{-- MY LISTING: edit / delist --}}
                <section class="si-panel" x-show="listing && mine" data-test="my-listing">
                    <p class="sm-big-price" x-text="listing && price(listing.amount, listing.currency)"></p>
                    <p class="si-muted si-small">Buyers pay this price + the royalty + 2%. You receive the full price.</p>
                    <div class="si-row" x-show="!editing">
                        <button type="button" class="si-btn" data-test="edit" @click="startEdit()" :disabled="busy">Change price</button>
                        <button type="button" class="si-btn si-btn--ghost" data-test="delist" @click="delist()" :disabled="busy">Delist</button>
                    </div>
                    <form class="si-stack" x-show="editing" @submit.prevent="saveEdit()">
                        @include('sol-market.price-form')
                        <div class="si-row">
                            <button class="si-btn si-btn--cta" data-test="save-edit" :disabled="busy">Save the new price</button>
                            <button type="button" class="si-link" @click="editing = false">Cancel</button>
                        </div>
                    </form>
                </section>

                {{-- LIST --}}
                <section class="si-panel" x-show="!listing && mine && trading" data-test="list-panel">
                    <h2 class="si-h2">Sell it</h2>
                    <form class="si-stack" @submit.prevent="list()">
                        @include('sol-market.price-form')
                        <button class="si-btn si-btn--cta si-btn--big" data-test="list" :disabled="busy">List for sale</button>
                        <p class="si-small si-muted">Your item waits in the marketplace escrow until it sells or you delist it (free, any time). While listed you cannot equip it or move it.</p>
                    </form>
                </section>

                <section class="si-panel" x-show="!listing && !mine">
                    <p class="si-muted">Not for sale right now.</p>
                </section>

                <p class="si-status" role="status" x-show="busy && stage" x-text="stageText(stage)"></p>
                <p class="si-ok" role="status" x-show="okText"><span x-text="okText"></span> <a x-show="lastSig" :href="explorerTx(lastSig)" target="_blank" rel="noopener">View the transaction</a></p>
                <p class="si-error" role="alert" x-show="txError" x-text="txError" data-test="tx-error"></p>

                <section class="si-panel" x-show="Object.keys(item.attributes || {}).length">
                    <h2 class="si-h2">Traits</h2>
                    <dl class="sm-traits">
                        <template x-for="[k, v] in Object.entries(item.attributes || {})" :key="k"><div><dt x-text="k"></dt><dd x-text="v"></dd></div></template>
                    </dl>
                </section>
                <p class="si-small">
                    <a :href="explorerAddr(asset)" target="_blank" rel="noopener">View on Solana</a>
                    <template x-if="tensorUrl(asset)"><span> · <a :href="tensorUrl(asset)" target="_blank" rel="noopener">Tensor</a> · <a :href="meUrl(asset)" target="_blank" rel="noopener">Magic Eden</a></span></template>
                </p>
            </div>
        </div>
    </template>
</div>
@endsection
