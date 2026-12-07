{{--
    v2 homepage on the Solana host (SOLANA_HOME_V2 + SOLANA_SITE_DATA; App\Support\SolanaData, docs/SOLANA-SITE.md
    §Solana home): live numbers from the Solana index, the featured Flovatar on Solana (one of the rarest, a new one each
    day), the latest arrivals through the Portal and a Portal call to action. Empty index = friendly empty states.
    Static-safe: the same HTML for every visitor (cached server data, no wallet state).
--}}
@php
    $swStats = \App\Support\SolanaData::stats();
    $swFeatured = \App\Support\SolanaData::featured();
    $swArrivals = \App\Support\SolanaData::recentArrivals(8);
    $swPortal = \App\Support\Chain::portalUrl();
@endphp
@push('head-scripts')
    <link rel="stylesheet" href="{{ \App\Support\SolanaLogin::asset('css/sol-site.css') }}">
    <link rel="stylesheet" href="{{ \App\Support\SolanaLogin::asset('css/sol-w1.css') }}">
@endpush
<section class="hv-sec sw-home" id="hv-solana" data-sol-home>
    <div class="hv-wrap">
        <header class="hv-sh">
            <span class="hv-sh__idx">◆</span><p class="hv-sh__kicker">Straight from the chain.</p>
            <h2 class="hv-sh__title">Flovatar on <em>Solana</em></h2>
        </header>
        <div class="sw-home__stats" data-sol-stats>
            <div class="v2-card sw-stat"><span class="sw-stat__label">Flovatars on Solana</span><b class="sw-stat__value">{{ number_format($swStats['flovatar']) }}</b></div>
            <div class="v2-card sw-stat"><span class="sw-stat__label">Flobits on Solana</span><b class="sw-stat__value">{{ number_format($swStats['flobit']) }}</b></div>
            <div class="v2-card sw-stat"><span class="sw-stat__label">Arrived via the Portal</span><b class="sw-stat__value">{{ number_format($swStats['arrivals']) }}</b></div>
            <div class="v2-card sw-stat"><span class="sw-stat__label">ĐUST on Solana</span><b class="sw-stat__value">{{ $swStats['dust_supply_e8'] !== null ? \App\Support\SolanaData::formatDust($swStats['dust_supply_e8'], 0) : '—' }}</b></div>
        </div>

        <div class="sw-home__row">
            <article class="v2-card sw-home__featured" data-sol-featured>
                <span class="hv-tag hv-tag--new">Featured on Solana</span>
@if($swFeatured)
                <a href="{{ $swFeatured['url'] }}" class="sw-home__feat">
                    @if($swFeatured['image'] !== '')<img src="{{ $swFeatured['image'] }}" alt="Flovatar #{{ $swFeatured['flow_id'] }}" width="320" height="320" loading="lazy">@endif
                    <span><b>Flovatar #{{ $swFeatured['flow_id'] }}</b>@if($swFeatured['name'] !== '' && ! str_contains($swFeatured['name'], '#')) · {{ $swFeatured['name'] }}@endif</span>
                    <small class="sol-note">Rarity score {{ number_format($swFeatured['score'], 2) }} · {{ $swFeatured['legendary'] }} legendary · {{ $swFeatured['epic'] }} epic · {{ $swFeatured['rare'] }} rare</small>
                </a>
@else
                <p class="sol-note" data-empty="featured">The first Flovatars are crossing over now. Yours could be the first one featured here.</p>
@endif
            </article>
            <article class="v2-card sw-home__portal" data-sol-portal>
                <h3 class="hv-card__title">Bring yours <em>over.</em></h3>
                <p class="hv-card__body">Your Flovatars, Flobits and ĐUST keep their ids on Solana. The Portal moves them in a few minutes; sign in with a Solana wallet or your email.</p>
                <p><a class="hv-btn" href="{{ $swPortal }}" data-portal-cta="solana-home">Open the Portal<svg class="hv-ico"><use href="#hv-i-arrow"/></svg></a></p>
                <p class="sw-home__links"><a href="/dust">Your ĐUST</a> · <a href="/rankings">Rankings</a> · <a href="/transactions">Activity</a></p>
            </article>
        </div>

        <h2 class="sol-h2">Latest arrivals</h2>
@if($swArrivals)
        @include('sol-w1.arrivals', ['items' => $swArrivals])
@else
        <div class="v2-card sol-empty" data-empty="arrivals"><p>Nothing has crossed over yet. Be the first: open the <a href="{{ $swPortal }}">Portal</a>.</p></div>
@endif
    </div>
</section>
