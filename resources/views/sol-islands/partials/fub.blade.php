{{-- The island's FUB on the Solana site host (islands/partials/page, $fub = App\Services\SolanaIslands\IslandFub summary or null).
     Published: the FUB card (name, art, F.U.N.s minted / supply, price, creator, Visit the FUB + its newest F.U.N.s).
     Committed, not published yet: "under construction" for visitors; its creator (site wallet = the FUB's creator) gets it
     open here with the way to publish (the studio, /builder/fub/{draft}). No FUB: the owner's "Build a FUB here" sits in
     the owner tools. Client-side parts are Alpine (solIslandFub, resources/js/sol-island): the page stays cacheable. --}}
@if(!empty($fub) && $fub['published'])
        <div class="isl-panel fub-act sif-fub{{ $fub['image'] ? '' : ' sif-fub--noart' }}" id="fub" data-islands="fub-link">
            <div class="fub-act-head">
                <span class="fub-act-kicker">🏗️ This island hosts the FUB</span>
                <h2>{{ $fub['name'] }}</h2>
                <span class="fub-badge">FUB #{{ $fub['id'] }}</span>
                <span class="fub-badge sif-cap">{{ $fub['tier'] }}</span>
@if($fub['status'] !== 'open')
                <span class="fub-badge sif-cap">{{ $fub['status'] === 'paused' ? 'minting paused' : 'minting closed' }}</span>
@endif
            </div>
            <div class="fub-act-body sif-fub-body">
@if($fub['image'])
                <a class="fub-act-preview" href="{{ $fub['url'] }}" aria-label="Visit the FUB {{ $fub['name'] }}">
                    <img src="{{ $fub['image'] }}" alt="{{ $fub['name'] }}" loading="lazy" data-islands="fub-image">
                </a>
@endif
                <div class="sif-fub-side">
                    <p class="sif-fub-line">This island hosts the FUB <b>{{ $fub['name'] }}</b> ({{ number_format($fub['minted']) }} F.U.N.{{ $fub['minted'] === 1 ? '' : 's' }} minted).</p>
@if($fub['description'] !== '')
                    <p class="isl-desc">{{ $fub['description'] }}</p>
@endif
                    <dl class="isl-summary">
                        <div><dt>F.U.N.s minted</dt><dd data-islands="fub-minted">{{ number_format($fub['minted']) }} / {{ number_format($fub['maxSupply']) }}</dd></div>
@if($fub['priceFrom'] !== null)
                        <div><dt>Price</dt><dd data-islands="fub-price">{{ $fub['priceFrom'] == $fub['priceTo'] ? 'Đ'.$fub['priceFrom'] : 'Đ'.$fub['priceFrom'].' – Đ'.$fub['priceTo'] }} <small>per item</small></dd></div>
@endif
                        <div><dt>Items</dt><dd>{{ $fub['items'] }} in {{ $fub['layers'] }} layer{{ $fub['layers'] === 1 ? '' : 's' }}</dd></div>
                        <div><dt>Creator</dt><dd><a class="mono" href="{{ $fubCreatorUrl }}" title="{{ $fub['creator'] }}">{{ substr($fub['creator'], 0, 4) }}…{{ substr($fub['creator'], -4) }}</a></dd></div>
                    </dl>
                    <div class="fub-row"><a class="fub-btn" href="{{ $fub['url'] }}" data-islands="visit-fub">Visit the FUB</a></div>
@if($fub['funs'])
                    <p class="sif-funs-title">Newest F.U.N.s</p>
                    <ul class="sif-funs" data-islands="fub-funs">
@foreach($fub['funs'] as $fun)
                        <li><a href="{{ $fun['url'] }}">F.U.N. #{{ $fun['serial'] }}</a></li>
@endforeach
                    </ul>
@endif
                </div>
            </div>
        </div>
@elseif(!empty($fub))
        <div id="fub" x-data="solIslandFub(@js(['creator' => $fub['creator'], 'draftId' => $fub['draftId']]))" data-islands="fub-creator">
            <div class="isl-panel isl-fub-link" data-islands="fub-building" x-show="!isCreator"><p>🏗️ A FUB is under construction on this island. Its builder opens here when the creator publishes it.</p></div>
            <template x-if="isCreator">
                <div class="isl-panel fub-act" data-fub="island-activate">
                    <div class="fub-act-head">
                        <span class="fub-act-kicker">Your FUB on this island</span>
                        <h2>{{ $fub['name'] }}</h2>
                        <span class="fub-badge">FUB #{{ $fub['id'] }}</span>
                    </div>
                    <div class="fub-act-body">
                        <div class="fub-act-preview">
@if($fub['image'])
                            <img src="{{ $fub['image'] }}" alt="{{ $fub['name'] }}">
@endif
                        </div>
                        <div class="fub-act-side">
                            <ol class="fub-act-steps">
                                <li class="done"><b>Committed</b><small>Vouchers burned, building placed on this island.</small></li>
                                <li class="{{ $fub['items'] > 0 ? 'done' : 'now' }}"><b>Items on chain</b><small>{{ $fub['items'] > 0 ? $fub['items'].' item'.($fub['items'] === 1 ? '' : 's').' in '.$fub['layers'].' layer'.($fub['layers'] === 1 ? '' : 's').', written.' : 'Your items are being written to Solana. The studio shows the progress.' }}</small></li>
                                <li class="{{ $fub['items'] > 0 ? 'now' : '' }}"><b>Publish</b><small>Opens your F.U.N. builder to everyone. Final: items, prices and supply rules can't change afterwards.</small></li>
                            </ol>
                            <div class="fub-row">
                                <a class="fub-btn" :href="studioUrl" data-islands="open-studio">Publish in the studio</a>
                            </div>
                        </div>
                    </div>
                </div>
            </template>
        </div>
@endif
