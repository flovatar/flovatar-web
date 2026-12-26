{{-- Flobit Upgrader loader (Luca 26 Dec): the upgrade icon, not spinning: the arrows fly into the circle, the circle pops. CSS: scss/v2/_upg-loader.scss --}}
<svg class="upg-loader" viewBox="0 0 68 68" width="72" height="72" fill="none" stroke="currentColor" stroke-width="5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">
    <circle class="upg-loader__ring" cx="48" cy="20" r="12" stroke-width="3"/>
    <circle class="upg-loader__dot" cx="48" cy="20" r="12"/>
@foreach([0, -45, -90] as $angle)
    <g transform="translate(48 20) rotate({{ $angle }})"><path class="upg-loader__arrow" d="M-37 0H-20M-27 -7L-20 0L-27 7"/></g>
@endforeach
</svg>
