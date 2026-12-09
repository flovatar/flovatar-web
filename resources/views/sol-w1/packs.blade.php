{{--
    Packs on the Solana host (SolanaPagesController::packs, App\Support\SolanaPacks, docs/SOLANA-SITE.md §Packs): the
    visitor's sealed packs with "Open" (open_pack, flovatar program) and, with SOLANA_BUILDERS, the pack sales of the
    builders program (buy_pack). Wallet parts are filled in by js/sol-packs.js; the markup is the same for everyone.
--}}
<x-guest-layout>
    @push('head-scripts')
        <link rel="stylesheet" href="{{ \App\Support\SolanaLogin::asset('css/sol-site.css') }}">
        <link rel="stylesheet" href="{{ \App\Support\SolanaLogin::asset('css/sol-w1.css') }}">
        <script>window.SOL_PACKS = @json(['program' => (string) config('solana_chain.flovatar_program'), 'buy' => $buy]);</script>
        <script src="{{ \App\Support\SolanaLogin::asset('js/sol-packs.js') }}" defer></script>
    @endpush
    <section class="v2-sec sw-packs" x-data="solPacks" data-sol-page="packs">
        <div class="v2-wrap">
            <p class="v2-kicker"><span aria-hidden="true">&#9670;</span> Flovatar on Solana</p>
            <h1 class="v2-giant">Packs</h1>
            <p class="v2-lede">Packs you brought over with the <a href="{{ \App\Support\Chain::portalUrl() }}">Portal</a> stay sealed until you open them here. Opening burns the pack and puts its Flobits in your wallet, in one transaction you sign.</p>

            <h2 class="sol-h2">Your packs</h2>
            <p class="sol-note" x-show="!address">
                <button type="button" class="v2-btn sol-btn-sm" x-on:click="connect()" data-sol-packs="connect">Connect Solana wallet</button>
                to see your packs.
            </p>
            <p class="sol-note" x-show="address && loading" x-cloak>Reading your packs…</p>
            <p class="sw-error" x-show="error" x-text="error" role="alert" x-cloak></p>
            <template x-if="packs && packs.length === 0 && Object.keys(opened).length === 0">
                <div class="v2-card sol-empty" data-empty="packs">
                    <p>No sealed packs in this wallet on Solana. Packs still on Flow cross with the <a href="{{ \App\Support\Chain::portalUrl() }}">Portal</a>.</p>
                </div>
            </template>
            <ul class="sw-packs__grid" x-show="packs && packs.length" x-cloak data-sol-packs="owned">
                <template x-for="p in packs" :key="p.flow_id">
                    <li class="v2-card sw-pack">
                        <img :src="p.image" alt="" width="160" height="160" loading="lazy">
                        <b x-text="p.name"></b>
                        <span class="sol-note" x-text="(p.items || '?') + ' Flobits inside'"></span>
                        <button type="button" class="v2-btn sol-btn-sm" x-on:click="open(p)" :disabled="!!busy || !!opened[p.flow_id]"
                            x-text="busy === 'open:' + p.flow_id ? 'Opening…' : 'Open'" data-sol-packs="open"></button>
                    </li>
                </template>
            </ul>
            <template x-for="(o, id) in opened" :key="id">
                <div class="v2-card sw-opened" data-sol-packs="opened">
                    <p><b x-text="'Pack #' + id + ' opened.'"></b> <a :href="explorer(o.sig)" target="_blank" rel="noopener">See the transaction</a></p>
                    <ul class="sw-opened__items">
                        <template x-for="f in o.show" :key="f.flow_id">
                            <li><a :href="f.url"><img :src="f.image" alt="" width="72" height="72" loading="lazy"><span x-text="'Flobit #' + f.flow_id"></span></a></li>
                        </template>
                    </ul>
                </div>
            </template>

@if($buy)
            <h2 class="sol-h2">Buy packs</h2>
            <p class="sol-note" x-show="sales === null">Reading the pack sales…</p>
            <template x-if="sales && sales.sales.length === 0">
                <div class="v2-card sol-empty" data-empty="sales"><p>No pack sale is open on Solana right now.</p></div>
            </template>
            <ul class="sw-packs__grid" x-show="sales && sales.sales.length" x-cloak data-sol-packs="sales">
                <template x-for="s in (sales ? sales.sales : [])" :key="s.sale_id">
                    <li class="v2-card sw-pack">
                        <img :src="s.packs.length ? s.packs[0].image : '/images/pack-standard.png'" alt="" width="160" height="160" loading="lazy">
                        <b x-text="s.packs.length ? s.packs[0].name.replace(/#\d+$/, '').trim() : 'Pack sale ' + s.sale_id"></b>
                        <span class="sw-pack__price" x-text="price(s)"></span>
                        <span class="sol-note" x-text="s.packs.length + ' left · ' + s.sold + ' sold'"></span>
                        <span class="sol-note" x-show="s.reservation && !s.reservable">Reserved sale: opens on the sale page.</span>
                        <span class="sol-note" x-show="s.reservable">The site picks your pack and holds it for you for a few minutes.</span>
                        <button type="button" class="v2-btn sol-btn-sm" x-on:click="buy(s)" :disabled="!!busy || !canBuy(s)"
                            x-text="busy === 'buy:' + s.sale_id ? 'Buying…' : (s.paused ? 'Paused' : (s.packs.length ? 'Buy for ' + price(s) : 'Sold out'))" data-sol-packs="buy"></button>
                    </li>
                </template>
            </ul>
            <template x-for="(sig, id) in bought" :key="id">
                <p class="sol-note" data-sol-packs="bought"><span x-text="'Pack #' + id + ' is yours.'"></span> <a :href="explorer(sig)" target="_blank" rel="noopener">See the transaction</a></p>
            </template>
            <p class="sol-note sw-small">You pay exactly the price shown: if it changes before your transaction lands, the sale refuses it and nothing is charged.</p>
@endif
        </div>
    </section>
</x-guest-layout>
