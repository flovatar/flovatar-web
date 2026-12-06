{{-- FUB on Solana: public runtime config + the page script (registers Alpine components before app.js starts Alpine) --}}
@push('head-scripts')
    <script>window.SOLFUB = @json($boot);</script>
    <link rel="stylesheet" href="{{ mix('css/solfub.css') }}">
    <script src="{{ mix('js/solfub.js') }}" defer></script>
@endpush
