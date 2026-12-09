{{-- Solana collection page: "Still on Flow" for the Flow address the visitor names (?flow=0x…, remembered per browser by
     resources/js/sol-site), in the Flow page's info-box style. Crossed items sit in the Portal vault on Flow. --}}
                {{-- the form (no ?flow= yet) only for the wallet's owner; a named Flow address shows to everyone --}}
                <div class="info-box-hold" data-sol-page="collection" data-address="{{ $address }}" data-sol-stillflow @if(! ($solFlow ?? null)) x-show="isCollectionOwner()" x-cloak @endif>
                    <div class="info-box no-wrap">
                        <div class="panel-left">
                            <div>
                                <strong class="title">Still on Flow</strong>
                                <div>
@if($solFlow ?? null)
@if($solFlow['total'] > 0)
                                    <p>{{ number_format($solFlow['total']) }} item{{ $solFlow['total'] === 1 ? '' : 's' }} at <span class="sol-mono">{{ $solFlow['address'] }}</span> ({{ collect(['flovatar' => 'Flovatars', 'flobit' => 'Flobits', 'flobot' => 'Flobots', 'collectible' => 'Collectibles'])->filter(fn ($l, $k) => $solFlow[$k] > 0)->map(fn ($l, $k) => $solFlow[$k].' '.$l)->implode(', ') }}). <a class="underline" href="{{ $solFlowUrl }}/collection/{{ $solFlow['address'] }}">See them on Flow</a></p>
@else
                                    <p>Nothing left on Flow at <span class="sol-mono">{{ $solFlow['address'] }}</span>. Everything is here.</p>
@endif
@else
                                    <form method="get" class="sol-stillflow__form" data-sol-flow-form>
                                        <label for="sol-flow">Still have items on Flow? Your Flow address:</label>
                                        <div class="input-wrap"><div><input id="sol-flow" name="flow" placeholder="0x…" pattern="0x[0-9a-fA-F]{16}" maxlength="18" autocomplete="off"></div></div>
                                        <button class="btn btn-sm grey" type="submit"><span class="inner">Check</span></button>
                                    </form>
@endif
                                </div>
                            </div>
                        </div>
@if(($solFlow['total'] ?? 0) > 0)
                        <div class="panel-end">
                            <div class="panel-button">
                                <a href="{{ $solPortalUrl }}" class="btn pink-alt"><span class="inner"><span class="short-label">PORTAL</span><span class="long-label">BRING THEM OVER</span></span></a>
                            </div>
                        </div>
@endif
                    </div>
                </div>
