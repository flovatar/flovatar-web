{{-- Site v2 homepage (SITE_V2_MODE, App\Support\SiteV2): the stage (Flovatars of the Week, particle teleport + layer
     reassembly) and the sections below it. Design source: the approved mockup "Stage Transmitter".
     Static-safe: nothing user-specific; the picks are the same for every visitor (HomeController::v2Picks).
     Styles: resources/scss/v2/_home.scss (all under .site-v2 .hv). Script: resources/js/home-v2 (own bundle, this page only). --}}
@php
    $hvOn = [
        'passkey' => \App\Support\PasskeyLogin::enabled(),
        'market' => \App\Support\DustMarket::enabled(),
        'quests' => \App\Support\DustQuests::enabled(),
        'swap' => \App\Support\DustSwap::enabled(),
        'rewind' => \App\Support\PackRewind::enabled(),
        'islands' => \App\Support\Islands::enabled(),
        'fub' => \App\Support\Fub::enabled(),
        'terrakit' => \App\Support\TerrakitCheck::enabled(),
    ];
    $hvTestnet = (string) config('services.flow.network') === 'testnet';
    $hvSubmit = (string) config('site_v2.fotw_submit_url');
    $hvFirst = $lineup ? $picks[$lineup[0]] : null;
    // Solana host (App\Support\Chain, SOLANA_HOME_V2): the page leads with the Portal (Flow -> Solana) instead of the builder
    $hvSolana = \App\Support\Chain::isSolana();
    $hvPortal = $hvSolana && config('portal.enabled');
    try {
        $hvScript = (string) mix('js/home-v2.js');
    } catch (\Throwable $e) {
        $hvScript = '/js/home-v2.js'; // manifest without the entry (deploy in progress): never take the page down
    }
@endphp
<x-guest-layout>
    <div class="hv" id="hv">
        @include('partials.v2.home-icons')
        @include('partials.v2.home-hero')
@if($hvPortal)
        @include('partials.v2.home-portal')
@endif
@if($hvSolana && \App\Support\SolanaData::enabled())
        @include('partials.v2.home-solana')
@endif
@unless($hvSolana)
        @include('partials.v2.home-live')
@endunless
        {{-- Solana host: no "What's live now" section (Luca, 7 Dec), so the numbered sections start at 01 --}}
        @include('partials.v2.home-wall', ['hvIdx' => $hvSolana ? '01' : '02'])
        @include('partials.v2.home-series', ['hvIdx' => $hvSolana ? '02' : '03'])
        @if($hvOn['terrakit'])
            @include('partials.v2.home-terrakit')
        @endif
        @include('partials.v2.home-outro')
        <script type="application/json" id="hv-data">@json(['items' => $picks, 'rail' => $lineup])</script>
    </div>
    <script src="{{ $hvScript }}" defer></script>
</x-guest-layout>
