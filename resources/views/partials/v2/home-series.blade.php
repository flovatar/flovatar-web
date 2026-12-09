{{-- v2 homepage, section 03: the animated series (block as approved in the mockup; title spelled "A Dust Odyssey"). --}}
<section class="hv-sec hv-series" id="hv-series">
    <div class="hv-wrap hv-series__grid">
        <a class="hv-frame" href="{{ config('site_v2.series_url') }}" target="_blank" rel="noopener" aria-label="A Dust Odyssey, Episode 1: watch on YouTube">
            <span class="hv-frame__ep" aria-hidden="true">EP.01</span>
            <p class="hv-frame__bar"><span>A Dust Odyssey</span><b>Episode 1</b></p>
            <span class="hv-frame__play"><svg class="hv-ico hv-ico--fill"><use href="#hv-i-play"/></svg></span>
        </a>
        <div>
            <header class="hv-sh">
                <span class="hv-sh__idx">{{ $hvNum['series'] ?? '03' }}</span><p class="hv-sh__kicker">The animated series</p>
                <h2 class="hv-sh__title">A Dust <em>Odyssey</em></h2>
            </header>
@if(($hvSeriesHead = (string) config('site_v2.series_headline', '')) !== '')
            <p class="hv-series__date">@if(($hvSeriesKick = (string) config('site_v2.series_kicker', '')) !== '')<small>{{ $hvSeriesKick }}</small>@endif{{ $hvSeriesHead }}</p>
@endif
            <div class="hv-series__act">
                <a class="hv-btn hv-btn--ghost" href="{{ config('site_v2.series_url') }}" target="_blank" rel="noopener">Watch on YouTube<svg class="hv-ico"><use href="#hv-i-arrow"/></svg></a>
                <a class="hv-lnk" href="{{ route('story') }}">Read the story<svg class="hv-ico"><use href="#hv-i-arrow"/></svg></a>
            </div>
        </div>
    </div>
</section>
