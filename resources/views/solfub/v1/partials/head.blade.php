{{-- FUB on Solana, testnet FUB v1 UI (resources/views/solfub/v1): public runtime config + the page script.
     window.SOLFUB_ASSISTANT = SolFubAssistant::bootstrap() (public API base only; no token) when Desiglicious is on here. --}}
@push('head-scripts')
    <script>window.SOLFUB = @json($boot);@if(!empty($assistant)) window.SOLFUB_ASSISTANT = @json($assistant);@endif</script>
    <link rel="stylesheet" href="{{ mix('css/solfub.css') }}">
    <script src="{{ mix('js/solfub.js') }}" defer></script>
@endpush
