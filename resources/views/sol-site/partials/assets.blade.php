{{-- Assets of the Solana data pages (stylesheet + page script; config in window.SOL_SITE, no RPC URL / key) --}}
@push('head-scripts')
    <link rel="stylesheet" href="{{ \App\Chain\Solana\SolSite::asset('css/sol-site.css') }}">
    <script>window.SOL_SITE = @json($client ?? \App\Chain\Solana\SolSite::clientConfig());</script>
    <script src="{{ \App\Chain\Solana\SolSite::asset('js/sol-site.js') }}" defer></script>
@endpush
