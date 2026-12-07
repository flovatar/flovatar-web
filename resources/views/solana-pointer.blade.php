{{-- Flow host, SOLANA_POINTERS (App\Support\SolanaPointers, App\Http\Middleware\SolanaPointerPage): /islands and /fub (and
     their sub-pages) now live on the other side, on Solana. Same layout + navigation; old links land here. --}}
@php
    $spIslands = $feature === 'islands';
    $spTitle = $spIslands ? 'Asteroid Islands now live on the other side.' : 'The Flovatar Universe Builder now lives on the other side.';
    $spCta = $spIslands ? 'Terraform your island on Solana' : 'Build on Solana';
    $spHref = \App\Support\SolanaPointers::url($spIslands ? '/islands' : '/fub');
    // these routes draw the navigation over the page (layouts/guest: header-transparent)
    $spUnderNav = request()->routeIs('islands.index', 'fub', 'fub.studio.draft', 'fub.show');
@endphp
<x-guest-layout>
    <section class="sp-moved{{ $spUnderNav ? ' sp-moved--under-nav' : '' }}" data-solana-pointer="{{ $feature }}">
        <div class="container">
            <div class="sp-moved__panel">
                <p class="sp-moved__kicker">The other side</p>
                <h1 class="sp-moved__title">{{ $spTitle }}</h1>
                <p class="sp-moved__body">The Portal is the wormhole to Solana. Your Flovatars cross with you.</p>
                <div class="sp-moved__ctas">
                    <a class="btn" href="{{ $spHref }}" data-solana-pointer-cta><span class="inner">{{ $spCta }} &rarr;</span></a>
                    <a class="sp-moved__link" href="{{ \App\Support\SolanaPointers::portalUrl() }}" data-chain-portal>Visit the Portal</a>
                </div>
            </div>
        </div>
    </section>
</x-guest-layout>
