@extends('sol-market.layout')
@section('title', 'Get ĐUST')
@section('content')
<div class="sm-getdust" x-data="solGetDust">
    <section class="si-hero sm-hero">
        <p class="si-kicker">SOL → ĐUST</p>
        <h1 class="si-h1">Get ĐUST</h1>
        <p class="si-lead">Swap SOL (or any token) for ĐUST. The swap runs through Jupiter, which routes the ĐUST/SOL pool. Flovatar takes no fee on swaps.</p>
    </section>
    <section class="si-panel" data-test="mint">
        <p class="si-label">The only real ĐUST mint</p>
        <p class="si-addr"><code x-text="mint"></code> <button type="button" class="si-link" @click="$store.sol.copy(mint)">Copy</button> · <a :href="explorerAddr(mint)" target="_blank" rel="noopener">View on Solana</a></p>
        <p class="si-small si-muted">Look-alike tokens can copy the name and logo, never this address. Check it before you swap anywhere else.</p>
    </section>
@if($boot['jupiter'])
    <section class="si-panel sm-jup">
        <div id="jupiter-swap" class="sm-jup-target" data-test="jupiter"></div>
        <p class="si-error" x-show="error" x-text="error"></p>
        <p class="si-small si-muted" x-show="$store.sol.isFace">Swapping with your Solana account: Jupiter asks this page to sign, your account signs, Jupiter sends.</p>
    </section>
@else
    <section class="si-panel" data-test="devnet-note">
        <h2 class="si-h2">Not on devnet</h2>
        <p>Jupiter only runs on Solana mainnet, so the swap box appears here at launch. On devnet, ĐUST comes through <a href="{{ $boot['portalUrl'] }}">the Portal</a> (cross your Flow ĐUST).</p>
        <p class="si-muted si-small">Already in a wallet app? Phantom, Solflare and Backpack can swap SOL to ĐUST inside the app with the mint above.</p>
    </section>
@endif
</div>
@endsection
