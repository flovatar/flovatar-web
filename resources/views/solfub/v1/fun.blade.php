<x-guest-layout>
@include('solfub.v1.partials.head')
{{-- /fub/{id|address}/fun/{serial} on the Solana host: one F.U.N. (testnet resources/views/fub-v1/fun.blade.php), read
     from the chain in the browser (solfubFun): the Core asset ["fun", fub, serial], its owner and its picks. --}}
<section class="isl fub sf" x-data="solfubFun(@js($ref), {{ (int) $serial }})" data-fub="fun">
    <div class="container">
        <p class="isl-crumbs"><a href="/fub">FUB</a> › <a :href="'/fub/' + ref" x-text="fubName || ('#' + ref)"></a> › <span x-text="'F.U.N. #' + serial"></span></p>
        <h1 x-text="name || ((fubName || 'F.U.N.') + ' #' + serial)"></h1>
        <p x-show="loading">Reading the F.U.N. on Solana…</p>
        <p class="isl-notice isl-error" x-show="error" x-text="error" x-cloak role="alert" data-fub="error"></p>
        <div class="fub-grid" x-show="owner" x-cloak>
            <div class="fub-canvas"><img x-show="img" :src="img" :alt="'F.U.N. #' + serial" data-fub="fun-image"></div>
            <div class="isl-panel">
                <p>Owner: <a class="mono" :href="explorerAddr(owner)" target="_blank" rel="noopener" x-text="owner" data-fub="owner"></a></p>
                <p>On Solana <span x-text="BOOT.cluster"></span> · <a class="isl-link" :href="explorerAddr(asset)" x-show="explorerAddr(asset)" target="_blank" rel="noopener">view the asset</a><span x-show="license" x-text="' · licence ' + license"></span><span x-show="ai"> · AI-assisted</span></p>
                <h3>Traits</h3>
                <ul data-fub="traits">
                    <template x-for="t in traits" :key="t.layer"><li><span x-text="t.layer + ': '"></span><b x-text="t.name"></b> <span class="muted" x-show="t.rarity" x-text="'(' + t.rarity + ')'"></span></li></template>
                </ul>
                <p><a :href="'/fub/' + ref">Build your own</a></p>
            </div>
        </div>
    </div>
</section>
</x-guest-layout>
