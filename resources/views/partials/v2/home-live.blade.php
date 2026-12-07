{{-- v2 homepage, section 01 "What's live now". Every block is shown only while its feature is visible to this request
     (same App\Support\*::enabled() checks as the nav and the feature pages), so nothing links to a hidden page. --}}
@php
    $hvDust = array_keys(array_filter(['Market' => $hvOn['market'], 'Quests' => $hvOn['quests'], 'Swap' => $hvOn['swap']]));
    $hvDustBody = [];
    if ($hvOn['quests']) { $hvDustBody[] = 'Earn ĐUST on quests.'; }
    if ($hvOn['market']) { $hvDustBody[] = 'Buy and sell Flovatars and Flobits with it.'; }
    if ($hvOn['swap']) { $hvDustBody[] = 'Swap it with FLOW in one transaction.'; }
    $hvArt = collect($picks)->firstWhere('id', 741) ?? ($picks[count($picks) > 9 ? 9 : count($picks) - 1] ?? null);
@endphp
<section class="hv-sec hv-live" id="hv-live">
    <div class="hv-wrap">
        <header class="hv-sh">
            <span class="hv-sh__idx">01</span><p class="hv-sh__kicker">No roadmap talk. This all works today.</p>
            <h2 class="hv-sh__title">What’s <em>live</em> now</h2>
        </header>
        <div class="hv-live__grid">
            <article class="hv-card hv-passkey">
@if($hvOn['passkey'])
                <span class="hv-tag hv-tag--new" style="align-self:flex-start">New · no wallet needed</span>
                <h3 class="hv-card__title">Sign up with <em>your face.</em></h3>
                <p class="hv-card__body">Or your fingerprint. A passkey gets you in with no wallet and no seed phrase. Bring Flow Wallet or Dapper along later if you like.</p>
                <div class="hv-passkey__row" x-show="!loggedIn()">
                    <button type="button" class="hv-btn" x-on:click.prevent.stop="$dispatch('open-signin', { step: 'passkey' })"><svg class="hv-ico"><use href="#hv-i-key"/></svg>Sign up with a passkey</button>
                    <a class="hv-lnk" href="{{ route('getstarted') }}">Connect Flow Wallet or Dapper<svg class="hv-ico"><use href="#hv-i-arrow"/></svg></a>
                </div>
@else
@if(\App\Support\Chain::isSolana())
                <span class="hv-tag hv-tag--new" style="align-self:flex-start">Phantom · Solflare · Backpack · email</span>
                <h3 class="hv-card__title">Bring your <em>wallet.</em></h3>
                <p class="hv-card__body">Connect a Solana wallet or sign in with your email and you’re in. New here? The guide takes two minutes.</p>
                <div class="hv-passkey__row" x-data="{ solIn: false }" x-init="solIn = !!window.solUser" x-on:sol-wallet-change.window="solIn = !!($event.detail && $event.detail.address)" x-show="!solIn">
                    <a class="hv-btn" href="{{ route('getstarted') }}">Get started</a>
                    <a class="hv-lnk" href="#" x-on:click.prevent.stop="window.FlovatarWallet && window.FlovatarWallet.connect().catch(() => null)" data-sol-wallet="home-connect">Connect Solana wallet<svg class="hv-ico"><use href="#hv-i-arrow"/></svg></a>
                </div>
@else
                <span class="hv-tag hv-tag--new" style="align-self:flex-start">Flow Wallet · Dapper</span>
                <h3 class="hv-card__title">Bring your <em>wallet.</em></h3>
                <p class="hv-card__body">Connect Flow Wallet or Dapper and you’re in. New here? The guide takes two minutes.</p>
                <div class="hv-passkey__row" x-show="!loggedIn()">
                    <a class="hv-btn" href="{{ route('getstarted') }}">Get started</a>
                    <a class="hv-lnk" href="#" x-on:click.prevent.stop="fcl.authenticate()">Connect wallet<svg class="hv-ico"><use href="#hv-i-arrow"/></svg></a>
                </div>
@endif
@endif
                <div class="hv-passkey__row" x-show="loggedIn()" x-cloak>
                    <a class="hv-btn" href="{{ route('builder') }}">Create your Flovatar</a>
                    <a class="hv-lnk" href="#" x-bind:href="name() ? '/collection/' + name() : '/collection/' + address()">My collection<svg class="hv-ico"><use href="#hv-i-arrow"/></svg></a>
                </div>
@if($hvArt)
                <div class="hv-passkey__art" aria-hidden="true"><img src="{{ $hvArt['thumb'] }}" data-fb="{{ $hvArt['svg'] }}" onerror="if(this.dataset.fb&&this.src.indexOf(this.dataset.fb)<0){this.src=this.dataset.fb}" alt="" width="380" height="380" loading="lazy" decoding="async"></div>
@endif
            </article>
            <div class="hv-rows">
@if($hvDust)
                <article class="hv-row hv-row--lead">
                    <span class="hv-tag">Live</span>
                    <div><h3 class="hv-row__title">@foreach($hvDust as $k => $label)<span>{{ $k === 0 ? 'ĐUST '.strtolower($label) : $label }}{{ $k < count($hvDust) - 1 ? ' ·' : '' }}</span> @endforeach</h3>
                        <p class="hv-row__body">{{ implode(' ', $hvDustBody) }}</p>
                        <p class="hv-row__chips">
                            @if($hvOn['market'])<a class="hv-tag" href="{{ \App\Support\Chain::isSolana() && \App\Support\CrossChain::marketHere() ? '/market' : route('marketplace') }}">Market</a>@endif
                            @if($hvOn['quests'])<a class="hv-tag" href="/quests">Quests</a>@endif
                            @if($hvOn['swap'])<a class="hv-tag" href="#swap">Swap</a>@endif
                        </p></div>
                    <a class="hv-row__go hv-row__link" href="{{ route('dust') }}" aria-label="Open ĐUST"><svg class="hv-ico"><use href="#hv-i-arrow"/></svg></a>
                </article>
@else
                <article class="hv-row hv-row--lead">
                    <span class="hv-tag">Live</span>
                    <div><h3 class="hv-row__title">ĐUST</h3>
                        <p class="hv-row__body">The token of the Megaverse. See what it does and where it goes.</p></div>
                    <a class="hv-row__go hv-row__link" href="{{ route('dust') }}" aria-label="Open ĐUST"><svg class="hv-ico"><use href="#hv-i-arrow"/></svg></a>
                </article>
@endif
@if($hvOn['rewind'])
                <article class="hv-row">
                    <span class="hv-tag hv-tag--hot">Testnet</span>
                    <div><h3 class="hv-row__title">Pack Rewind</h3><p class="hv-row__body">Classic packs, back for another rip. Testnet only, so nothing to lose.</p></div>
                    <a class="hv-row__go hv-row__link" href="/pack-rewind" aria-label="Open Pack Rewind"><svg class="hv-ico"><use href="#hv-i-arrow"/></svg></a>
                </article>
@endif
@if($hvOn['islands'])
                <article class="hv-row">
                    <span class="hv-tag {{ $hvTestnet ? 'hv-tag--hot' : 'hv-tag--new' }}">{{ $hvTestnet ? 'Testnet' : 'New' }}</span>
                    <div><h3 class="hv-row__title">Asteroid Islands{{ $hvOn['fub'] ? ' + FUB' : '' }}</h3><p class="hv-row__body">{{ $hvOn['fub'] ? 'Explore the Islands and try FUB.' : 'Explore the Islands.' }}{{ $hvTestnet ? ' It’s testnet, so go ahead and break things.' : '' }}</p></div>
                    <a class="hv-row__go hv-row__link" href="/islands" aria-label="Open Asteroid Islands"><svg class="hv-ico"><use href="#hv-i-arrow"/></svg></a>
                </article>
@endif
                <article class="hv-row">
                    <span class="hv-tag">Live</span>
                    <div><h3 class="hv-row__title">Flobits</h3><p class="hv-row__body">Hats, shades, sidekicks. Dress your Flovatar all over again.</p></div>
                    <a class="hv-row__go hv-row__link" href="{{ \App\Support\Chain::isSolana() && \App\Support\CrossChain::marketHere() ? '/market' : route('marketplace') }}" aria-label="Open Flobits on the marketplace"><svg class="hv-ico"><use href="#hv-i-arrow"/></svg></a>
                </article>
            </div>
        </div>
@if($hvOn['swap'])
        {{-- The real ĐUST ⇄ FLOW swap widget (same partial + JS as /dust, untouched). It hides itself for Dapper sessions;
             the band follows it (:has in _home.scss). --}}
        <div class="hv-swap">
            <div class="hv-swap__intro">
                <span class="hv-tag">Live</span>
                <h3 class="hv-card__title">ĐUST <em>⇄</em> FLOW</h3>
                <p class="hv-card__body">Quote it right here, both ways. One transaction on the ĐUST/FLOW pool, and nothing moves if the price slips past your limit.</p>
                <a class="hv-lnk" href="{{ route('dust') }}">All about ĐUST<svg class="hv-ico"><use href="#hv-i-arrow"/></svg></a>
            </div>
            <div class="hv-swap__widget">
@include('partials.dust-swap-widget')
            </div>
        </div>
@endif
    </div>
</section>
