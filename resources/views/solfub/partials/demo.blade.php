@if($mock)
    {{-- ?mock=1: everything below is a demo (resources/js/solfub/mock.mjs). Nothing is signed or sent. --}}
    <p class="sf-demo" data-solfub-demo role="note"><b>Demo</b> Nothing here is real: a demo wallet and a demo chain in your browser. Nothing is signed or sent. <a href="{{ url()->current() }}">Leave the demo</a></p>
@endif
