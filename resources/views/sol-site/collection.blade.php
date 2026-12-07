{{--
    A Solana wallet's collection (App\Http\Controllers\Solana\CollectionController, docs/SOLANA-SITE.md §F2): live chain
    read, grouped by kind, hosts with their worn Flobits; "Still on Flow: N → Portal" for the Flow address the visitor
    names (?flow=0x…; resources/js/sol-site remembers it per browser and fills it in).
--}}
<x-guest-layout>
    @include('sol-site.partials.assets')
    <section class="v2-sec sol-collection" data-sol-page="collection" data-address="{{ $address }}">
        <div class="v2-wrap">
            <p class="v2-kicker"><span aria-hidden="true">&#9670;</span> Collection on Solana</p>
            <h1 class="v2-giant sol-collection__title"><span class="sol-mono">{{ \App\Chain\Solana\SolSite::short($address) }}</span></h1>
            <p class="v2-lede"><a href="{{ \App\Chain\Solana\SolSite::explorer('address', $address) }}" target="_blank" rel="noopener" class="sol-mono sol-addr">{{ $address }}</a></p>

            @if($error)
                <div class="v2-card sol-empty" role="alert"><p>{{ $error }}</p></div>
            @endif

            <div class="v2-card sol-stillflow" data-sol-stillflow>
                @if($flow)
                    @if($flow['total'] > 0)
                        <p><strong>Still on Flow: {{ number_format($flow['total']) }}</strong> item{{ $flow['total'] === 1 ? '' : 's' }} at <span class="sol-mono">{{ $flow['address'] }}</span>
                            ({{ collect(['flovatar' => 'Flovatars', 'flobit' => 'Flobits', 'flobot' => 'Flobots', 'collectible' => 'Collectibles'])->filter(fn ($l, $k) => $flow[$k] > 0)->map(fn ($l, $k) => $flow[$k].' '.$l)->implode(', ') }}).</p>
                        <p><a class="v2-btn" href="{{ $portalUrl }}">Bring them over &rarr; Portal</a> <a class="v2-lnk" href="{{ $flowUrl }}/collection/{{ $flow['address'] }}">See them on Flow</a></p>
                    @else
                        <p>Nothing left on Flow at <span class="sol-mono">{{ $flow['address'] }}</span>. Everything is here.</p>
                    @endif
                @else
                    <form method="get" class="sol-stillflow__form" data-sol-flow-form>
                        <label for="sol-flow">Still have items on Flow? Your Flow address:</label>
                        <input id="sol-flow" class="sol-input" name="flow" placeholder="0x…" pattern="0x[0-9a-fA-F]{16}" maxlength="18" autocomplete="off">
                        <button class="v2-btn v2-btn--ghost sol-btn-sm" type="submit">Check</button>
                    </form>
                @endif
            </div>

            @if(! $error && ! $wallet['count'])
                <div class="v2-card sol-empty"><p>No Flovatar items in this wallet on Solana yet.</p><p><a class="v2-btn" href="{{ $portalUrl }}">Bring yours through the Portal</a></p></div>
            @endif

            @foreach(['flovatar', 'flobot', 'flobit', 'collectible', 'pack'] as $kind)
                @if(! empty($wallet['items'][$kind]))
                    <h2 class="sol-h2">{{ $labels[$kind] ?? ucfirst($kind) }} <span class="sol-chip__n">{{ count($wallet['items'][$kind]) }}</span></h2>
                    <ul class="sol-grid" data-kind="{{ $kind }}">
                        @foreach($wallet['items'][$kind] as $a)
                            <li class="sol-card" data-chain="solana" data-flow-id="{{ $a['flow_id'] }}">
                                <a href="{{ $a['url'] }}" class="sol-card__link">
                                    <span class="sol-card__img{{ $kind === 'flobit' ? ' sol-card__img--tpl' : '' }}"><img src="{{ $a['image'] }}" alt="" loading="lazy" width="300" height="300"></span>
                                    <span class="sol-card__body">
                                        <span class="sol-card__title">#{{ $a['flow_id'] }}</span>
                                        <span class="sol-card__meta">
                                            @include('sol-site.partials.badge', ['chain' => 'solana'])
                                            @if(! empty($a['slots']))<span class="v2-tag v2-tag--muted">{{ count($a['slots']) }} worn</span>@endif
                                        </span>
                                    </span>
                                </a>
                            </li>
                        @endforeach
                    </ul>
                @endif
            @endforeach

            @if(! empty($wallet['listed']))
                <h2 class="sol-h2">Listed for sale <span class="sol-chip__n">{{ count($wallet['listed']) }}</span></h2>
                <ul class="sol-list">
                    @foreach($wallet['listed'] as $l)
                        <li><a href="/{{ ['flovatar' => 'flovatars', 'flobot' => 'flobots', 'flobit' => 'components', 'collectible' => 'collectibles'][$l['kind']] ?? 'flovatars' }}/{{ $l['flow_id'] }}">{{ ucfirst((string) $l['kind']) }} #{{ $l['flow_id'] }}</a></li>
                    @endforeach
                </ul>
            @endif
        </div>
    </section>
</x-guest-layout>
