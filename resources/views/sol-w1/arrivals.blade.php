{{-- Grid of recent Solana arrivals (App\Support\SolanaData::recentArrivals): Portal claims and new mints. --}}
<ul class="sol-grid sw-arrivals" data-sol-arrivals>
    @foreach($items as $it)
        <li class="sol-card" data-kind="{{ $it['kind'] }}" data-flow-id="{{ $it['flow_id'] }}">
            <a href="{{ $it['url'] }}" class="sol-card__link">
                <span class="sol-card__img">@if($it['image'] !== '')<img src="{{ $it['image'] }}" alt="{{ $it['name'] }}" loading="lazy" width="300" height="300">@endif</span>
                <span class="sol-card__body">
                    <span class="sol-card__title">{{ \Illuminate\Support\Str::limit($it['name'], 28) }}</span>
                    <span class="sol-card__meta"><span class="sol-badge sol-badge--solana">{{ $it['type'] === 'claim' ? 'Via Portal' : 'New mint' }}</span>@if($it['at'])<span class="sol-note">{{ \Illuminate\Support\Carbon::parse($it['at'])->diffForHumans() }}</span>@endif</span>
                </span>
            </a>
        </li>
    @endforeach
</ul>
