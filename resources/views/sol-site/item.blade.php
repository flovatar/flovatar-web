{{--
    Item page of the Solana host (App\Http\Controllers\Solana\ItemController, docs/SOLANA-SITE.md §F2/F4).
    On Solana: art with the Flobits worn on Solana, slots, traits, owner; the owner's actions (equip / swap / unequip /
    gift) are rendered by resources/js/sol-site into [data-sol-owner] once the connected wallet is the owner.
    Still on Flow: "On Flow" card with the Flow page and the Portal.
--}}
@php
    $labels = ['flovatar' => 'Flovatar', 'flobot' => 'Flobot', 'flobit' => 'Flobit'];
    $label = $labels[$kind];
    $slotNames = ['accessory' => 'Accessory', 'hat' => 'Hat', 'eyeglasses' => 'Eyeglasses', 'background' => 'Background', 'other' => 'Other'];
    $hostSlots = $kind === 'flovatar' ? ['accessory', 'hat', 'eyeglasses', 'background'] : ($kind === 'flobot' ? ['background'] : []);
    $tname = fn ($tid) => ($templates[(int) $tid] ?? '') !== '' ? $templates[(int) $tid] : 'Template #'.$tid;
    $title = $item && $item['name'] !== '' && ! str_contains($item['name'], '#') ? $item['name'] : (($flow->name ?? '') !== '' ? $flow->name : '');
@endphp
<x-guest-layout>
    @include('sol-site.partials.assets')
    <section class="v2-sec sol-item" data-sol-page="item" data-kind="{{ $kind }}" data-flow-id="{{ $id }}" data-chain="{{ $item ? 'solana' : 'flow' }}">
        <div class="v2-wrap sol-item__grid">
            <div class="sol-item__art">
                <img src="{{ $image }}" alt="{{ $label }} #{{ $id }}" width="600" height="600" data-sol-art>
            </div>
            <div class="sol-item__info">
                <p class="v2-kicker"><a href="/{{ $kind === 'flobit' ? 'showroom' : ($kind === 'flobot' ? 'showroom/flobot' : 'showroom') }}">{{ $label }}s</a></p>
                <h1 class="v2-giant sol-item__title">#{{ $id }}@if($title !== '') <span class="sol-item__name">{{ $title }}</span>@endif</h1>
                <p class="sol-item__badges">
                    @include('sol-site.partials.badge', ['chain' => $item ? 'solana' : 'flow'])
                    @if($item && ($item['listing'] ?? null))<span class="v2-tag v2-tag--new" data-sol-listed>Listed for sale</span>@endif
                </p>
                @if($item && ($item['listing'] ?? null))
                    <div class="v2-card sol-listing" data-sol-listing>
                        <p class="sol-listing__price">{{ \App\Chain\Solana\SolSite::price($item['listing']['amount'], $item['listing']['currency']) }}</p>
                        <p class="sol-note">Listed on the Tensor Marketplace. Its worn Flobits stay on it while it is listed and go to the buyer with it.</p>
                        @if(\App\Chain\Solana\SolSite::marketEnabled())<p><a class="v2-btn" href="/market/item/{{ $item['address'] }}" data-sol-market-link>Buy or manage on the market</a></p>@endif
                    </div>
                @elseif($item && \App\Chain\Solana\SolSite::marketEnabled() && ! ($item['worn_by'] ?? null))
                    <p class="sol-market-cta"><a class="v2-lnk" href="/market/item/{{ $item['address'] }}" data-sol-market-link>Sell it on the market</a></p>
                @endif

                @if($item)
                    <dl class="sol-facts">
                        <dt>Owner</dt>
                        <dd>
                            @if(($item['worn_by'] ?? null))
                                Worn by <a href="/{{ $item['worn_by']->host_kind === 'flobot' ? 'flobots' : 'flovatars' }}/{{ $item['worn_by']->host_flow_id }}">{{ ucfirst($item['worn_by']->host_kind) }} #{{ $item['worn_by']->host_flow_id }}</a>
                            @elseif($item['listing'] ?? null)
                                <a href="/collection/{{ $item['listing']['seller'] }}" data-sol-owner-link>{{ \App\Chain\Solana\SolSite::short($item['listing']['seller']) }}</a> (listed)
                            @else
                                <a href="/collection/{{ $item['owner'] }}" data-sol-owner-link>{{ \App\Chain\Solana\SolSite::short($item['owner']) }}</a>
                            @endif
                        </dd>
                        <dt>Solana asset</dt>
                        <dd><a href="{{ \App\Chain\Solana\SolSite::explorer('address', $item['address']) }}" target="_blank" rel="noopener">{{ \App\Chain\Solana\SolSite::short($item['address']) }}</a></dd>
                        @if($kind === 'flobit' && $item['template_id'])
                            <dt>Template</dt><dd>{{ $tname($item['template_id']) }}</dd>
                            <dt>Slot</dt><dd>{{ $slotNames[$slotOf($item['template_id']) ?? 'other'] ?? 'Not wearable' }}</dd>
                        @endif
                        @if($item['series'])<dt>Series</dt><dd>{{ $item['series'] }}</dd>@endif
                    </dl>

                    @if($hostSlots)
                        <h2 class="sol-h2">Worn Flobits</h2>
                        <ul class="sol-slots" data-sol-slots>
                            @foreach($hostSlots as $slot)
                                @php($s = $item['slots'][$slot] ?? null)
                                <li class="sol-slot{{ $s ? '' : ' is-empty' }}" data-slot="{{ $slot }}"@if($s) data-flobit="{{ $s['flobit_id'] }}" data-template="{{ $s['template_id'] }}"@endif>
                                    <span class="sol-slot__img">@if($s)<img src="{{ \App\Chain\Solana\Art::templateImage($s['template_id']) }}" alt="" loading="lazy">@endif</span>
                                    <span class="sol-slot__label">{{ $slotNames[$slot] }}</span>
                                    <span class="sol-slot__value">@if($s)<a href="/components/{{ $s['flobit_id'] }}">{{ $tname($s['template_id']) }}</a>@else Empty @endif</span>
                                </li>
                            @endforeach
                        </ul>
                    @endif

                    {{-- owner tools (resources/js/sol-site): filled client-side when the connected wallet owns this item --}}
                    <div class="sol-owner" data-sol-owner hidden></div>
                    <p class="sol-owner-cta" data-sol-owner-cta>
                        <button type="button" class="v2-btn v2-btn--ghost sol-btn-sm" data-sol-connect>Owner? Connect your Solana wallet</button>
                    </p>

                    @php($traits = array_filter(['body', 'hair', 'facial_hair', 'eyes', 'nose', 'mouth', 'clothing'], fn ($k) => isset($item['attributes'][$k]) && (int) $item['attributes'][$k] > 0))
                    @if($traits)
                        <h2 class="sol-h2">Traits</h2>
                        <dl class="sol-facts sol-facts--traits">
                            @foreach($traits as $k)
                                <dt>{{ ucfirst(str_replace('_', ' ', $k)) }}</dt><dd>{{ $tname($item['attributes'][$k]) }}</dd>
                            @endforeach
                            @foreach(['rare', 'epic', 'legendary'] as $r)
                                @if((int) ($item['attributes'][$r] ?? 0) > 0)<dt>{{ ucfirst($r) }} boosters</dt><dd>{{ (int) $item['attributes'][$r] }}</dd>@endif
                            @endforeach
                        </dl>
                    @endif
                @else
                    <div class="v2-card sol-onflow" data-sol-onflow>
                        <p>This {{ strtolower($label) }} lives on <strong>Flow</strong>@if($flow && $flow->flow_address) (owner <span class="sol-mono">{{ $flow->flow_address }}</span>)@endif. Its owner can bring it to Solana through the Portal; its Flobits travel with it.</p>
                        <p class="sol-onflow__ctas">
                            <a class="v2-btn" href="{{ $flowUrl }}" data-flow-link>Open it on Flow</a>
                            <a class="v2-btn v2-btn--ghost" href="{{ $portalUrl }}">Bring it to Solana</a>
                        </p>
                    </div>
                @endif
            </div>
        </div>
    </section>
</x-guest-layout>
