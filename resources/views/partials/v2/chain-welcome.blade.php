{{--
    First visit of the Solana host (App\Support\CrossChain::welcome, docs/SOLANA-SITE.md §Between the hosts): a thin
    banner under the navigation, dismissed once per browser (localStorage). Static-safe: hidden until JS decides, so an
    edge-cached page never shows it to someone who closed it. Used by layouts/guest and sol-islands/layout.
--}}
<div class="sol-welcome" x-data="{ show: false }" x-init="show = (() => { try { return !localStorage.getItem('flovatar.sol-welcome.v1') } catch (e) { return false } })()" x-show="show" x-cloak hidden x-bind:hidden="!show" role="region" aria-label="About this site" data-sol-welcome>
    <p class="sol-welcome__text"><span class="sol-welcome__glyph" aria-hidden="true">&#9670;</span> You're on <b>Flovatar Solana</b>. Sign in with Phantom, Solflare, Backpack{{ config('solana_wallet.email', true) && \App\Support\PortalPrivy::boot() !== null ? ' or your email' : ' or another Solana wallet' }}. Items still on Flow? Bring them over with the <a href="{{ \App\Support\Chain::portalUrl() }}">Portal</a>, or visit the <a href="{{ \App\Support\Chain::samePageOnFlow() }}">Flow site</a>.</p>
    <button type="button" class="sol-welcome__close" x-on:click="show = false; (() => { try { localStorage.setItem('flovatar.sol-welcome.v1', '1') } catch (e) {} })()" data-sol-welcome="close">Got it</button>
</div>
