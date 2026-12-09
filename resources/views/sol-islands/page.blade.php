{{--
    Island page on the Solana site host: /islands/{serial} (SolanaIslandsController::show, docs/SOLANA-ISLANDS.md §Island
    page). The Flow testnet island page (same markup: islands/partials/page, same component: resources/js/islands/page.mjs)
    in the site layout, wired to the Solana islands program by js/sol-island.js (window.FlovatarWallet signs,
    /islands/api/send relays), plus the island's FUB (sol-islands/partials/fub). Styles: css/sol-island.css (the Flow
    islands + FUB v1 rules, as on testnet where the "i" and "u" bundles style this page).
--}}
<x-guest-layout>
    @push('og')
        <meta property="og:title" content="{{ $designation }}{{ $islandName !== '' ? ' · '.$islandName : '' }} · Flovatar Asteroid Islands" />
        <meta property="og:description" content="{{ $ogDescription }}" />
        <meta property="og:url" content="{{ url('/islands/'.$serial) }}" />
        <meta property="og:site_name" content="Flovatar" />
        <meta property="og:image" content="{{ url('/islands/'.$serial.'/scene.svg') }}" />
    @endpush
    @push('head-scripts')
        <link rel="stylesheet" href="{{ mix('css/sol-island.css') }}">
        <script>window.SOL_ISLAND = @json($boot);</script>
        <script src="{{ mix('js/sol-island.js') }}" defer></script>
    @endpush
@include('islands.partials.page', ['id' => $serial, 'ispSol' => true, 'ispComponent' => 'solIslandPage', 'ispDesignation' => $designation, 'fub' => $fub, 'fubHere' => $fubHere, 'fubCreatorUrl' => $fubCreatorUrl])
</x-guest-layout>
