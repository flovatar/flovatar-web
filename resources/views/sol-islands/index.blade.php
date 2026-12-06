@extends('sol-islands.layout')
@section('title', 'Asteroid Islands')
@section('content')
<div class="si-home" x-data="solIslandsHome">
    <section class="si-hero">
        <div class="si-hero-text">
            <p class="si-kicker">The other side · Kaax Asteroid Belt · Sector K313</p>
            <h1 class="si-h1">Asteroid Islands</h1>
            <p class="si-lead">The lost Terraforming expedition found a new habitable home beyond the wormhole. Burn a TerraKit to terraform your own island, design its sky, its buildings and its display, then bring your Flovatars to live there.</p>
            <div class="si-row">
                <a class="si-btn si-btn--cta si-btn--big" href="/islands/terraform" data-test="cta-terraform">Terraform an island</a>
                <a class="si-btn si-btn--ghost" href="{{ $boot['portalUrl'] }}">Cross the Portal first</a>
            </div>
        </div>
    </section>

    <section class="si-panel" x-show="$store.sol.connected" x-cloak>
        <div class="si-panel-head">
            <h2 class="si-h2">Your islands</h2>
            <p class="si-muted" x-show="$store.sol.loading">Reading your account…</p>
        </div>
        <div class="si-kits" data-test="my-kits">
            <span class="si-muted">Your Asteroid TerraKits:</span>
            <template x-for="r in ['common', 'epic', 'legendary']" :key="r">
                <span class="si-chip" :class="'is-' + r"><b x-text="kitCount(r)"></b> <span x-text="label(r)"></span></span>
            </template>
            <a class="si-link" href="/islands/terraform" x-show="kits.length">Terraform →</a>
        </div>
        <div class="si-grid" data-test="my-islands">
            <template x-for="i in mine" :key="i.serial">
                <a class="si-card" :href="'/islands/' + i.serial + ($store.sol.mock ? '?mock=1' : '')" x-init="mockThumb(i)">
                    <span class="si-card-art"><img :src="$store.sol.mock ? mockThumbs[i.serial] : thumb(i)" :alt="i.designation" loading="lazy"></span>
                    <span class="si-card-meta"><b x-text="i.designation"></b><small x-text="i.name || label(i.rarity)"></small></span>
                    <span class="si-rarity" :class="'is-' + i.rarity" x-text="label(i.rarity)"></span>
                </a>
            </template>
        </div>
        <p class="si-empty" x-show="!$store.sol.loading && !mine.length">No island yet. <span x-show="kits.length">You hold TerraKits: <a href="/islands/terraform">terraform one</a>.</span><span x-show="!kits.length">Bring a TerraKit through <a href="{{ $boot['portalUrl'] }}">the Portal</a>.</span></p>
    </section>

    <section class="si-panel">
        <div class="si-panel-head">
            <h2 class="si-h2">The belt <small class="si-muted" x-text="islands.length ? islands.length + ' islands' : ''"></small></h2>
            <div class="si-filter" role="group" aria-label="Rarity">
                <template x-for="f in ['all', 'common', 'epic', 'legendary']" :key="f">
                    <button type="button" class="si-chip" :class="{'is-on': filter === f}" @click="filter = f" x-text="f === 'all' ? 'All' : label(f)"></button>
                </template>
            </div>
        </div>
        <p class="si-muted" x-show="loading">Reading the belt…</p>
        <p class="si-error" x-show="error" x-text="error"></p>
        <div class="si-grid" data-test="all-islands">
            <template x-for="i in shown" :key="i.serial">
                <a class="si-card" :href="'/islands/' + i.serial + ($store.sol.mock ? '?mock=1' : '')" x-init="mockThumb(i)">
                    <span class="si-card-art"><img :src="$store.sol.mock ? mockThumbs[i.serial] : thumb(i)" :alt="i.designation" loading="lazy"></span>
                    <span class="si-card-meta"><b x-text="i.designation"></b><small x-text="i.name || ('Owner ' + short(i.owner))"></small></span>
                    <span class="si-rarity" :class="'is-' + i.rarity" x-text="label(i.rarity)"></span>
                </a>
            </template>
        </div>
        <p class="si-empty" x-show="!loading && !error && !islands.length">No island has been terraformed yet. Be the first.</p>
    </section>
</div>
@endsection
