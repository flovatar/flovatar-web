<x-guest-layout>
@include('solfub.partials.head')
{{-- FUB on Solana: directory (FUBs read from the program) + the creator's drafts. Data is loaded in the browser (solfubHome). --}}
<section class="isl fub sf" x-data="solfubHome" data-solfub="home">
    @include('solfub.partials.demo')
    <div class="sf-page">
        <div class="widget-frame"><div class="widget-content sf-hero">
            <p class="isl-crumbs"><span>FUB</span> · <span x-text="'Solana ' + (BOOT.cluster || '')"></span></p>
            <h1>Flovatar Universe Builder</h1>
            <p>Creators turn FUB vouchers into their own collection: layers of art, one building on their island. Collectors pick one item per layer and mint a unique F.U.N. with ĐUST.</p>
            <p class="fub-row"><a class="fub-btn" :href="'/builder/fub' + (MOCK ? '?mock=1' : '')" data-solfub="open-studio">Open your studio</a></p>
        </div></div>

        <template x-if="drafts && drafts.length">
            <div class="widget-frame"><div class="widget-content">
                <h2>Your drafts</h2>
                <ul class="sf-list"><template x-for="d in drafts" :key="d.id"><li><a :href="'/builder/fub/' + d.id" x-text="d.name"></a> <span class="fub-badge" x-text="d.status"></span> <span class="muted" x-text="d.items + ' items'"></span></li></template></ul>
            </div></div>
        </template>

        <div class="widget-frame"><div class="widget-content">
            <h2>FUBs on chain</h2>
            <p class="muted" x-show="loading">Reading the FUB program…</p>
            <p class="isl-notice isl-error" x-show="error" x-text="error" role="alert" x-cloak></p>
            <p class="muted" x-show="!loading && !error && !fubs.length" data-solfub="no-fubs" x-cloak>No FUB has been committed on this cluster yet.</p>
            <div class="sf-cards">
                <template x-for="f in fubs" :key="f.address">
                    <a class="sf-card" :href="'/fub/' + f.id + (MOCK ? '?mock=1' : '')" data-solfub="fub-card">
                        <b x-text="'#' + f.id + ' ' + f.name"></b>
                        <span class="fub-badge" x-text="statusLabel(f.status)"></span>
                        <small x-text="f.tier + ' · ' + f.layers + ' layers · ' + f.items + ' items · ' + f.minted + ' / ' + f.maxSupply + ' minted'"></small>
                    </a>
                </template>
            </div>
            <p class="muted sf-small" x-show="config" x-text="config ? ('Program ' + short(BOOT.programId) + ' · ' + String(config.fubCount) + ' FUB(s) · ' + config.operators.length + ' operator(s) registered') : ''"></p>
        </div></div>
    </div>
</section>
</x-guest-layout>
