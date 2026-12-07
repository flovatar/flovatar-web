{{--
    Showroom of the Solana host (App\Http\Controllers\Solana\ShowroomController, docs/SOLANA-SITE.md §F2): the whole
    collection (Luca Q4 a), each card with its chain badge; chain filter, search, sort, pages. Plain links + a GET form:
    works without JavaScript and every URL renders the same HTML for everyone (cacheable).
--}}
@php
    $qs = fn (array $over) => '?'.http_build_query(array_filter(array_merge(['chain' => $chain, 'q' => $q, 'sort' => $sort], $over), fn ($v) => $v !== '' && $v !== null && $v !== 'all' && $v !== 'newest' && $v !== 1));
@endphp
<x-guest-layout>
    @include('sol-site.partials.assets')
    <section class="v2-sec sol-showroom" data-sol-page="showroom" data-kind="{{ $kind }}">
        <div class="v2-wrap">
            <p class="v2-kicker"><span aria-hidden="true">&#9670;</span> Showroom</p>
            <h1 class="v2-giant">{{ $kinds[$kind]['label'] }}</h1>
            <p class="v2-lede">Every {{ strtolower(rtrim($kinds[$kind]['label'], 's')) }} ever made, on both chains. The badge tells you where each one lives now: items brought over through the Portal live on Solana.</p>

            <nav class="sol-tabs" aria-label="Collections">
                @foreach($kinds as $k => $def)
                    <a href="/{{ $def['path'] }}" class="sol-tab{{ $k === $kind ? ' is-on' : '' }}"@if($k === $kind) aria-current="page"@endif>{{ $def['label'] }}</a>
                @endforeach
            </nav>

            <form class="sol-filters" method="get" action="{{ $path }}" role="search">
                <div class="sol-chainfilter" role="group" aria-label="Chain">
                    @foreach(['all' => 'All', 'solana' => 'Solana', 'flow' => 'Flow'] as $c => $label)
                        <a href="{{ $path }}{{ $qs(['chain' => $c, 'page' => null]) }}" class="sol-chip sol-chip--{{ $c }}{{ $chain === $c ? ' is-on' : '' }}" data-chain-filter="{{ $c }}"@if($chain === $c) aria-current="true"@endif>{{ $label }} <span class="sol-chip__n">{{ number_format($counts[$c]) }}</span></a>
                    @endforeach
                </div>
                <input type="hidden" name="chain" value="{{ $chain }}">
                <label class="sol-visually-hidden" for="sol-q">Search by number or name</label>
                <input id="sol-q" class="sol-input" type="search" name="q" value="{{ $q }}" placeholder="# number or name" maxlength="64">
                <label class="sol-visually-hidden" for="sol-sort">Sort</label>
                <select id="sol-sort" class="sol-input sol-input--select" name="sort">
                    <option value="newest" @selected($sort === 'newest')>Newest</option>
                    <option value="oldest" @selected($sort === 'oldest')>Oldest</option>
                    @if($kind !== 'flobot')<option value="rarity" @selected($sort === 'rarity')>Rarity</option>@endif
                </select>
                <button class="v2-btn sol-btn-sm" type="submit">Search</button>
            </form>

            @if(! $items)
                <div class="v2-card sol-empty">
                    <p>Nothing here{{ $q !== '' ? ' for “'.$q.'”' : '' }}{{ $chain === 'solana' ? ' on Solana yet' : '' }}.</p>
                    @if($chain === 'solana')<p><a class="v2-btn" href="{{ \App\Support\Chain::portalUrl() }}">Bring yours through the Portal</a></p>@endif
                </div>
            @else
                <ul class="sol-grid" data-sol-grid>
                    @foreach($items as $it)
                        <li class="sol-card sol-card--{{ $it['rarity'] }}" data-chain="{{ $it['chain'] }}" data-flow-id="{{ $it['flow_id'] }}">
                            <a href="{{ $it['url'] }}" class="sol-card__link">
                                <span class="sol-card__img"><img src="{{ $it['image'] }}" alt="{{ $kinds[$kind]['label'] }} #{{ $it['flow_id'] }}" loading="lazy" width="300" height="300"></span>
                                <span class="sol-card__body">
                                    <span class="sol-card__title">#{{ $it['flow_id'] }}@if($it['name'] !== '' && ! str_contains($it['name'], '#')) · {{ \Illuminate\Support\Str::limit($it['name'], 24) }}@endif</span>
                                    <span class="sol-card__meta">
                                        @include('sol-site.partials.badge', ['chain' => $it['chain']])
                                        @if($it['listed'])<span class="v2-tag v2-tag--new">Listed</span>@endif
                                        @if($it['rarity'] !== 'common')<span class="sol-rarity sol-rarity--{{ $it['rarity'] }}">{{ ucfirst($it['rarity']) }}</span>@endif
                                    </span>
                                </span>
                            </a>
                        </li>
                    @endforeach
                </ul>
                @if($pages > 1)
                    <nav class="sol-pages" aria-label="Pages">
                        @if($page > 1)<a class="v2-btn v2-btn--ghost sol-btn-sm" href="{{ $path }}{{ $qs(['page' => $page - 1]) }}" rel="prev">&larr; Prev</a>@endif
                        <span class="sol-pages__n">Page {{ $page }} of {{ number_format($pages) }}</span>
                        @if($page < $pages)<a class="v2-btn v2-btn--ghost sol-btn-sm" href="{{ $path }}{{ $qs(['page' => $page + 1]) }}" rel="next">Next &rarr;</a>@endif
                    </nav>
                @endif
            @endif
        </div>
    </section>
</x-guest-layout>
