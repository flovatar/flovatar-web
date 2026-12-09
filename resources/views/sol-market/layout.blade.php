{{--
    Flovatar market on Solana: shared frame of /market, /market/item/{asset}, /market/me, /market/activity and /get-dust
    (config/solana_market.php, docs/SOLANA-MARKET.md), inside the site's v2 layout (navigation, footer, chain pill and the
    site wallet window.FlovatarWallet: the market has no wallet of its own). Styles: css/sol-site.css + css/sol-market.css;
    everything dynamic is Alpine (js/sol-market.js, registered on the site's Alpine before app.js starts it).
--}}
@php($page = $boot['page'] ?? '')
<x-guest-layout>
    @push('head-scripts')
        <link rel="stylesheet" href="{{ \App\Chain\Solana\SolSite::asset('css/sol-site.css') }}">
        <link rel="stylesheet" href="{{ \App\Chain\Solana\SolSite::asset('css/sol-market.css') }}">
        <script>window.SOL_MARKET = @json($boot);</script>
        <script src="{{ \App\Chain\Solana\SolSite::asset('js/sol-market.js') }}" defer></script>
    @endpush
    <section class="v2-sec sm-page" data-sm-page="{{ $page }}">
        <div class="v2-wrap">
            <nav class="sol-tabs sm-tabs" aria-label="Market">
                <a href="/market" class="sol-tab{{ in_array($page, ['market', 'item'], true) ? ' is-on' : '' }}">Market</a>
                <a href="/market/me" class="sol-tab{{ $page === 'me' ? ' is-on' : '' }}">My items</a>
                <a href="/market/activity" class="sol-tab{{ $page === 'activity' ? ' is-on' : '' }}">Activity</a>
                <a href="/get-dust" class="sol-tab{{ $page === 'get-dust' ? ' is-on' : '' }}">Get ĐUST</a>
            </nav>
            <div class="sm-mock" x-data x-cloak x-show="$store.sol.mock" role="note">Demo mode: nothing is signed or sent. <a href="?">Leave the demo</a></div>
            <p class="sol-status is-err" x-data x-cloak x-show="$store.sol.error" x-text="$store.sol.error" role="alert"></p>
            @yield('content')
            <p class="sm-foot sol-note">Trades run on Tensor's open-source, audited Marketplace program (<a href="https://github.com/tensor-foundation/marketplace" target="_blank" rel="noopener">source</a>): a listed item waits in its escrow until it is sold or you delist it, and a listed Flovatar keeps its Flobits. Listings made here also show on Tensor. Buyers pay the price + the 5% creator royalty + a 2% marketplace fee; the seller receives the full price.</p>
        </div>
    </section>
</x-guest-layout>
