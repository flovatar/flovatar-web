@extends('sol-market.layout')
@section('content')
<div class="sm-getdust" x-data="solGetDust">
    <header class="sm-head">
        <p class="v2-kicker">SOL → ĐUST</p>
        <h1 class="v2-giant">Get ĐUST</h1>
        <p class="v2-lede">Swap SOL (or any token) for ĐUST. The swap runs through Jupiter, which routes the ĐUST/SOL pool. Flovatar takes no fee on swaps.</p>
    </header>
    <section class="v2-card sm-panel" data-test="mint">
        <p class="sm-label">The only real ĐUST mint</p>
        <p><span class="sol-mono" x-text="mint"></span> <button type="button" class="v2-lnk" @click="$store.sol.copy(mint)">Copy</button> · <a :href="explorerAddr(mint)" target="_blank" rel="noopener">View on Solana</a></p>
        <p class="sol-note">Look-alike tokens can copy the name and logo, never this address. Check it before you swap anywhere else.</p>
    </section>
@if($boot['jupiter'])
    <section class="v2-card sm-panel sm-jup">
        <div id="jupiter-swap" class="sm-jup-target" data-test="jupiter"></div>
        <p class="sol-status is-err" x-show="error" x-text="error"></p>
        <p class="sol-note">Jupiter asks this page to sign with your connected Solana wallet; Jupiter sends the swap.</p>
    </section>
@else
    <section class="v2-card sm-panel" data-test="devnet-note">
        <h2 class="sol-h3">Not on devnet</h2>
        <p>Jupiter only runs on Solana mainnet, so the swap box appears here at launch. On devnet, ĐUST comes through <a href="{{ $boot['portalUrl'] }}">the Portal</a> (cross your Flow ĐUST).</p>
        <p class="sol-note">Already in a wallet app? Phantom, Solflare and Backpack can swap SOL to ĐUST inside the app with the mint above.</p>
    </section>
@endif
</div>
@endsection
