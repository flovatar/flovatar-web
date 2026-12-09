{{-- Site v2 transaction loader "The Transtator" (resources/js/tx-loader, styles resources/scss/v2/_tx-loader.scss).
     Only a mount point: the module builds its own markup, client-side, so the same partial works in server-rendered
     pages and in headless shells. Replaces the v1 loading overlay + .loader-widget while SiteV2 is active.
     Minimized by default (a toast that never blocks the page); the visitor opens the full view by clicking it. --}}
@php
    try {
        $txlScript = (string) mix('js/tx-loader.js');
    } catch (\Throwable $e) {
        $txlScript = '/js/tx-loader.js'; // manifest without the entry (deploy in progress): never take the page down
    }
@endphp
    <div id="tx-loader" data-net="{{ (string) config('services.flow.network') === 'testnet' ? 'testnet' : 'mainnet' }}" data-picks="{{ implode(',', \App\Support\SiteV2::loaderPicks()) }}"></div>
    <script src="{{ $txlScript }}" defer></script>
