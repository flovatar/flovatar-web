@extends('sol-market.layout')
@section('content')
<div class="sm-item" x-data="solMarketItem">
    <p class="sol-note" x-show="loading">Reading the item from Solana…</p>
    <p class="sol-status is-err" x-show="error" x-text="error"></p>
    <template x-if="item">
        <div class="sol-item__grid">
            <div class="sol-item__art" :class="{'sm-art--tpl': item.kind === 'flobit'}"><img :src="art(item)" :alt="item.name" x-on:error="artFallback($event, asset)"></div>
            <div class="sol-item__info">
                <p class="v2-kicker" x-text="kindLabel(item.kind)"></p>
                <h1 class="v2-giant sol-item__title" x-text="item.name" data-test="item-name"></h1>
                <p class="sol-note">
                    <span x-show="!listing">Held by <a :href="explorerAddr(item.holder)" target="_blank" rel="noopener" x-text="short(item.holder)"></a></span>
                    <span x-show="listing">Listed by <a :href="explorerAddr(item.holder)" target="_blank" rel="noopener" x-text="short(item.holder)"></a> · <span x-text="listing && venueLabel(listing.venue)"></span></span>
                    <span x-show="mine"> (you)</span>
                    <template x-if="item.flowId && itemPage(item)"><span> · <a :href="itemPage(item)">Item page</a></span></template>
                </p>

                {{-- BUY --}}
                <section class="v2-card sm-panel sm-buy" x-show="listing && !mine" data-test="buy-panel">
                    <p class="sm-big-price" x-text="listing && price(listing.amount, listing.currency)"></p>
                    <dl class="sol-facts" x-show="quote">
                        <dt>Price</dt><dd x-text="quote && price(quote.price, listing.currency)"></dd>
                        <dt>Creator royalty (<span x-text="(item.royaltyBps / 100) + '%'"></span>)</dt><dd x-text="quote && price(quote.royalty, listing.currency)"></dd>
                        <dt>Marketplace fee (2%)</dt><dd x-text="quote && price(quote.takerFee, listing.currency)"></dd>
                        <dt>You pay</dt><dd><b data-test="total" x-text="quote && price(quote.total, listing.currency)"></b></dd>
                    </dl>
                    <p class="sol-status is-err" x-show="$store.sol.connected && canAfford === false">Not enough <span x-text="listing && listing.currency ? 'ĐUST' : 'SOL'"></span> in this account. <a href="/get-dust" x-show="listing && listing.currency">Get ĐUST</a></p>
                    <p class="sol-note" x-show="listing && listing.expired">This listing has expired.</p>
                    <template x-if="trading">
                        <button type="button" class="v2-btn" data-test="buy" @click="buy()" :disabled="busy || (listing && listing.expired)" x-text="$store.sol.connected ? 'Buy for ' + (quote ? price(quote.total, listing.currency) : '') : 'Connect to buy'"></button>
                    </template>
                    <p class="sol-note" x-show="listing && listing.currency">You also need a little SOL for the network fee (and ≈ 0.002 SOL if the seller has never held ĐUST).</p>
                </section>

                {{-- MY LISTING: edit / delist --}}
                <section class="v2-card sm-panel" x-show="listing && mine" data-test="my-listing">
                    <p class="sm-big-price" x-text="listing && price(listing.amount, listing.currency)"></p>
                    <p class="sol-note">Buyers pay this price + the royalty + 2%. You receive the full price.</p>
                    <div class="sol-row" x-show="!editing">
                        <button type="button" class="v2-btn v2-btn--ghost sol-btn-sm" data-test="edit" @click="startEdit()" :disabled="busy">Change price</button>
                        <button type="button" class="v2-btn v2-btn--ghost sol-btn-sm" data-test="delist" @click="delist()" :disabled="busy">Delist</button>
                    </div>
                    <form class="sm-stack" x-show="editing" @submit.prevent="saveEdit()">
                        @include('sol-market.price-form')
                        <div class="sol-row">
                            <button class="v2-btn sol-btn-sm" data-test="save-edit" :disabled="busy">Save the new price</button>
                            <button type="button" class="v2-lnk" @click="editing = false">Cancel</button>
                        </div>
                    </form>
                </section>

                {{-- LIST --}}
                <section class="v2-card sm-panel" x-show="!listing && mine && trading" data-test="list-panel">
                    <h2 class="sol-h3">Sell it</h2>
                    <form class="sm-stack" @submit.prevent="list()">
                        @include('sol-market.price-form')
                        <button class="v2-btn" data-test="list" :disabled="busy">List for sale</button>
                        <p class="sol-note">Your item waits in the marketplace escrow until it sells or you delist it (free, any time). A listed Flovatar keeps its Flobits; while listed you cannot equip or move it.</p>
                    </form>
                </section>

                <section class="v2-card sm-panel" x-show="!listing && !mine">
                    <p class="sol-note">Not for sale right now.</p>
                    <p x-show="!$store.sol.connected"><button type="button" class="v2-btn v2-btn--ghost sol-btn-sm" @click="$store.sol.connect()" data-test="connect">Owner? Connect your wallet</button></p>
                </section>

                <p class="sol-status" role="status" x-show="busy && stage" x-text="stageText(stage)"></p>
                <p class="sol-status is-ok" role="status" x-show="okText"><span x-text="okText"></span> <a x-show="lastSig" :href="explorerTx(lastSig)" target="_blank" rel="noopener">View the transaction</a></p>
                <p class="sol-status is-err" role="alert" x-show="txError" x-text="txError" data-test="tx-error"></p>

                <template x-if="Object.keys(item.attributes || {}).length">
                    <div>
                        <h2 class="sol-h2">Traits</h2>
                        <dl class="sol-facts sol-facts--traits">
                            <template x-for="[k, v] in Object.entries(item.attributes || {})" :key="k"><div class="sm-trait"><dt x-text="k"></dt><dd x-text="v"></dd></div></template>
                        </dl>
                    </div>
                </template>
                <p class="sol-note">
                    <a :href="explorerAddr(asset)" target="_blank" rel="noopener">View on Solana</a>
                    <template x-if="tensorUrl(asset)"><span> · <a :href="tensorUrl(asset)" target="_blank" rel="noopener">Tensor</a> · <a :href="meUrl(asset)" target="_blank" rel="noopener">Magic Eden</a></span></template>
                </p>
            </div>
        </div>
    </template>
</div>
@endsection
