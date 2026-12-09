<x-guest-layout>
{{-- Asteroid Island page (ISLANDS_MODE; KB notes/islands-build.md, round 4). Island-level data only (edge-cacheable); owner
     tools, the collection box (pick-and-place, one transaction per Save), the layer tools (Change <mutable layer>, one-time Choose
     display) and live resident checks run in the browser (resources/js/app/islands.js islandPage). --}}
@if($island)
@push('og')
    <meta property="og:title" content="{{ $island->display_name }} · {{ $island->designation }} · Flovatar Asteroid Islands" />
    <meta property="og:description" content="{{ \Illuminate\Support\Str::limit($island->description ?: ucfirst($island->rarity).' Asteroid Island in the Kaax belt with '.$island->residents_count.' resident'.($island->residents_count == 1 ? '' : 's').'.', 200) }}" />
    <meta property="og:url" content="{{ \App\Support\Islands::url((int) $island->flow_id) }}" />
    <meta property="og:site_name" content="Flovatar" />
    <meta property="og:image" content="{{ $og['url'] }}" />
    <meta property="og:image:width" content="{{ $og['width'] }}" />
    <meta property="og:image:height" content="{{ $og['height'] }}" />
    <meta name="twitter:card" content="summary_large_image" />
    <meta name="twitter:image" content="{{ $og['url'] }}" />
@endpush
@endif
@include('islands.partials.page', ['ispSol' => false, 'ispComponent' => 'islandPage', 'ispDesignation' => \App\Support\Islands::designation((int) $id)])
</x-guest-layout>
