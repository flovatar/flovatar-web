{{--
    Asteroid builder on the Solana host: /builder/asteroid (SolanaIslandsController::builder, docs/SOLANA-ISLANDS.md
    §Builder). The Flow testnet's Islands builder v2 (same markup: islands/partials/builder, same component:
    resources/js/islands/builder.mjs) in the site layout, wired to the Solana islands program by js/sol-asteroid.js
    (window.FlovatarWallet signs, /islands/api/send relays). Styles: the builder's own sheet (css/sol-asteroid.css =
    layouts/_islands-builder.scss, the Flow fx bundle "i" rules). No size figures for users.
--}}
<x-guest-layout>
    @push('head-scripts')
        <link rel="stylesheet" href="{{ \App\Support\SolanaLogin::asset('css/sol-asteroid.css') }}">
        <script>window.SOL_ASTEROID = @json($boot);</script>
        <script src="{{ \App\Support\SolanaLogin::asset('js/sol-asteroid.js') }}" defer></script>
    @endpush
@include('islands.partials.builder', ['isbSol' => true, 'isbPortal' => $boot['portalUrl']])
</x-guest-layout>
