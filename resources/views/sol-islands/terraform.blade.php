@extends('sol-islands.layout')
@section('title', 'Terraform an island')
@section('content')
<div class="si-build" x-data="solIslandsBuild">
    <div class="si-build-grid">
        {{-- preview --}}
        <section class="si-stage" aria-label="Preview">
            <div class="si-stage-art" :class="'is-' + (rarity || 'common')">
                <img x-show="preview" :src="preview" alt="Preview of your island" data-test="preview">
                <span class="si-stage-badge si-rarity" :class="'is-' + rarity" x-show="rarity" x-text="label(rarity)"></span>
                <span class="si-stage-burn" x-show="picked.length" x-text="'You will burn ' + picked.length + ' TerraKit' + (picked.length > 1 ? 's' : '')"></span>
                <span class="si-spin" x-show="previewBusy" aria-hidden="true"></span>
            </div>
            <div class="si-row si-stage-tools">
                <button type="button" class="si-btn si-btn--ghost" @click="randomize()" :disabled="!cfg">Randomize</button>
                <button type="button" class="si-btn si-btn--cta si-btn--big" data-test="cta-review" @click="openReview()" :class="{'is-off': !canReview}" x-text="ctaText"></button>
            </div>
            <p class="si-muted si-small" x-show="!$store.sol.connected">You can design without an account. Connect to see your TerraKits.</p>
        </section>

        {{-- builder --}}
        <section class="si-builder" aria-label="Builder">
            <p class="si-error" x-show="error" x-text="error"></p>
            <div class="si-tabs" role="tablist">
                <template x-for="t in tabs" :key="t">
                    <button type="button" role="tab" class="si-tab" :class="{'is-on': tab === t, 'is-done': t !== 'kits' && (t === 'tint' ? !!tint : !!layers[t])}" :aria-selected="tab === t" :data-tab="t" @click="tab = t">
                        <span x-text="tabLabel(t)"></span><i x-show="t !== 'kits' && t !== 'tint' && required(t)" title="Required">*</i>
                    </button>
                </template>
            </div>

            {{-- TerraKits --}}
            <div class="si-pane" x-show="tab === 'kits'">
                <div class="si-row si-mode" role="group" aria-label="How many TerraKits">
                    <button type="button" class="si-chip" :class="{'is-on': mode === 1}" @click="setMode(1)" data-test="mode-1">1 TerraKit → same rarity</button>
                    <button type="button" class="si-chip" :class="{'is-on': mode === 5}" @click="setMode(5)" data-test="mode-5">Fuse 5 → next tier</button>
                </div>
                <template x-if="!$store.sol.connected">
                    <div class="si-empty">
                        <p>Connect the Solana account that holds your Asteroid TerraKits.</p>
                        <button type="button" class="si-btn si-btn--cta" @click="$store.sol.open = true">Connect</button>
                        <div class="si-row si-design-only">
                            <span class="si-muted">Or just design:</span>
                            <template x-for="r in ['common', 'epic', 'legendary']" :key="r">
                                <button type="button" class="si-chip" :class="{'is-on': designRarity === r}" @click="designRarity = r; fillDefaults(); render()" x-text="label(r)"></button>
                            </template>
                        </div>
                    </div>
                </template>
                <template x-if="$store.sol.connected">
                    <div>
                        <p class="si-muted" x-show="$store.sol.loading">Reading your TerraKits…</p>
                        <p class="si-empty" x-show="!$store.sol.loading && !kits.length">This account holds no Asteroid TerraKit yet. They arrive with your crossings through <a href="{{ $boot['portalUrl'] }}">the Portal</a>.</p>
                        <template x-for="r in ['common', 'epic', 'legendary']" :key="r">
                            <div class="si-kitgroup" x-show="kitsOf(r).length">
                                <div class="si-kitgroup-head">
                                    <b class="si-rarity" :class="'is-' + r" x-text="label(r)"></b>
                                    <span class="si-muted" x-text="kitsOf(r).length + ' TerraKit' + (kitsOf(r).length > 1 ? 's' : '')"></span>
                                    <button type="button" class="si-link" x-show="r !== 'legendary' && kitsOf(r).length >= 5" @click="fuseQuick(r)" x-text="'Fuse 5 → ' + label(r === 'common' ? 'epic' : 'legendary')"></button>
                                </div>
                                <div class="si-kits-list">
                                    <template x-for="k in kitsOf(r)" :key="k.asset">
                                        <button type="button" class="si-kit" :class="['is-' + r, {'is-on': picked.includes(k.asset), 'is-dim': mode === 5 && r === 'legendary'}]" :disabled="mode === 5 && r === 'legendary'" @click="toggleKit(k)" :data-asset="k.asset">
                                            <span class="si-kit-art" aria-hidden="true"></span>
                                            <span class="si-kit-name">TerraKit</span>
                                            <small x-text="'#' + k.flowId"></small>
                                            <em class="si-test" x-show="k.test">TEST</em>
                                        </button>
                                    </template>
                                </div>
                            </div>
                        </template>
                    </div>
                </template>
            </div>

            {{-- layers --}}
            <template x-for="l in tabs.filter((t) => t !== 'kits' && t !== 'tint')" :key="l">
                <div class="si-pane" x-show="tab === l">
                    <p class="si-note" x-show="mutable(l)" x-text="'You can change the ' + (l === 'fx' ? 'effect' : l) + ' any time after terraforming.'"></p>
                    <p class="si-note" x-show="l === 'display'">The display shows your other NFTs on your island.</p>
                    <p class="si-note" x-show="!mutable(l) && l !== 'display'">Fixed once the island is terraformed.</p>
                    <div class="si-opts">
                        <button type="button" class="si-opt si-opt--none" x-show="!required(l)" :class="{'is-on': !layers[l]}" @click="choose(l, 0)"><span>None</span></button>
                        <template x-for="t in options(l)" :key="t.id">
                            <button type="button" class="si-opt" :class="{'is-on': layers[l] === t.id}" @click="choose(l, t.id)" :title="t.name" :data-template="t.id">
                                <img :src="thumb(t.id)" :alt="t.name" loading="lazy">
                                <span x-text="t.name"></span>
                            </button>
                        </template>
                    </div>
                </div>
            </template>

            {{-- tint --}}
            <div class="si-pane" x-show="tab === 'tint'">
                <p class="si-note">Epic and legendary islands can carry a tint colour.</p>
                <div class="si-row si-tints">
                    <button type="button" class="si-chip" :class="{'is-on': !tint}" @click="tint = ''; render()">No tint</button>
                    <template x-for="c in tints" :key="c">
                        <button type="button" class="si-swatch" :class="{'is-on': tint === c}" :style="'background:' + c" @click="setTint(c)" :aria-label="'Tint ' + c"></button>
                    </template>
                </div>
            </div>
        </section>
    </div>

    {{-- review --}}
    <div class="si-sheet" x-cloak x-show="review" role="dialog" aria-modal="true" aria-labelledby="si-review-title" @keydown.escape.window="if (!busy) review = false">
        <div class="si-sheet-back" @click="if (!busy && !done) review = false"></div>
        <div class="si-sheet-card si-review">
            <template x-if="!done">
                <div>
                    <h2 id="si-review-title" class="si-h2">Terraform a <span x-text="label(rarity)"></span> island</h2>
                    <img class="si-review-art" :src="preview" alt="">
                    <ul class="si-parts">
                        <template x-for="l in Object.keys(layers)" :key="l">
                            <li><span x-text="tabLabel(l)"></span> <b x-text="(info(layers[l]) || {}).name"></b> <em x-show="mutable(l)">change any time</em></li>
                        </template>
                        <li x-show="tint"><span>Tint</span> <b x-text="tint"></b></li>
                    </ul>
                    <div class="si-burn">
                        <p><b x-text="picked.length === 1 ? 'This TerraKit will be BURNED' : 'These ' + picked.length + ' TerraKits will be BURNED'"></b></p>
                        <div class="si-row"><template x-for="k in pickedKits" :key="k.asset"><span class="si-chip" :class="'is-' + k.rarity" x-text="'#' + k.flowId"></span></template></div>
                        <label class="si-check"><input type="checkbox" x-model="burnOk" data-test="burn-ok"> I understand: the TerraKit<span x-show="picked.length > 1">s</span> will be burned and the island is created in this account. Only the sky and the effect can change later.</label>
                    </div>
                    <p class="si-muted si-small">Free: you pay only the Solana network fee and the island's storage (about 0.005 SOL on devnet).</p>
                    <p class="si-stage-text" x-show="stage" x-text="stageText(stage)" data-test="tx-stage"></p>
                    <p class="si-error" x-show="txError" x-text="txError" data-test="tx-error"></p>
                    <div class="si-row">
                        <button type="button" class="si-btn si-btn--ghost" @click="review = false" :disabled="busy">Back</button>
                        <button type="button" class="si-btn si-btn--cta" data-test="terraform" @click="terraform()" :disabled="!burnOk || busy" x-text="busy ? 'Terraforming…' : 'Burn & terraform'"></button>
                    </div>
                </div>
            </template>
            <template x-if="done">
                <div class="si-done" data-test="done">
                    <p class="si-kicker">Congratulations</p>
                    <h2 class="si-h1" x-text="done.designation || 'Your island'"></h2>
                    <img class="si-review-art" :src="preview" alt="">
                    <p>A new island joined the Kaax belt.</p>
                    <p x-show="done.sig"><a class="si-link" :href="explorerTx(done.sig)" target="_blank" rel="noopener">See the transaction on Solana</a></p>
                    <div class="si-row">
                        <a class="si-btn si-btn--cta" :href="done.serial ? '/islands/' + done.serial + '?new=1' + ($store.sol.mock ? '&mock=1' : '') : '/islands'" data-test="go-island">Go check it out</a>
                        <button type="button" class="si-btn si-btn--ghost" @click="done = null; review = false; tab = 'kits'">Terraform another</button>
                    </div>
                </div>
            </template>
        </div>
    </div>
</div>
@endsection
