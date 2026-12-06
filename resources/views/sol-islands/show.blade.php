@extends('sol-islands.layout')
@section('title', 'Island #'.$serial)
@section('og', url('/islands/'.$serial.'/scene.svg'))
@section('content')
<div class="si-show" x-data="solIslandsShow">
    <p class="si-muted" x-show="loading">Reading the island from Solana…</p>
    <div class="si-empty" x-show="error" x-cloak><p x-text="error"></p><a class="si-btn" href="/islands">Back to the belt</a></div>

    <template x-if="island">
        <div class="si-show-grid">
            <section class="si-scene" aria-label="Island scene">
                <div class="si-scene-art" :class="'is-' + island.rarity">
                    <img :src="scene" :alt="island.designation" data-test="scene">
                    {{-- premium slot hotspots (owner editing) --}}
                    <template x-if="tool === 'residents'">
                        <svg class="si-hot" viewBox="0 0 3025.27 4033.12" preserveAspectRatio="xMidYMid meet" aria-hidden="true">
                            <template x-for="s in pSlots" :key="s">
                                <g :class="{'is-sel': selected === s, 'is-full': !!slotItem(s)}" @click="selectSlot(s)">
                                    <circle :cx="(anchors[s] || [0])[0]" :cy="(anchors[s] || [0, 0])[1] - 180" r="110"></circle>
                                    <text :x="(anchors[s] || [0])[0]" :y="(anchors[s] || [0, 0])[1] - 150" x-text="s"></text>
                                </g>
                            </template>
                        </svg>
                    </template>
                    <span class="si-spin" x-show="sceneBusy" aria-hidden="true"></span>
                </div>
            </section>

            <section class="si-details">
                <p class="si-kicker" x-show="isNew">Welcome to your new island</p>
                <h1 class="si-h1" data-test="designation" x-text="island.designation"></h1>
                <p class="si-sub"><span class="si-rarity" :class="'is-' + island.rarity" x-text="label(island.rarity)"></span> <span x-show="island.name" x-text="island.name" class="si-name"></span> <span class="si-muted" x-show="island.fused">fused from 5 TerraKits</span></p>
                <dl class="si-facts">
                    <div><dt>Owner</dt><dd><a :href="explorerAddr(island.owner)" target="_blank" rel="noopener"><code x-text="short(island.owner)"></code></a> <b x-show="isOwner">(you)</b></dd></div>
                    <div><dt>Asset</dt><dd><a :href="explorerAddr(island.asset)" target="_blank" rel="noopener"><code x-text="short(island.asset)"></code></a></dd></div>
                    <template x-for="l in ['sky', 'base', 'structure', 'fub', 'foreground', 'fx', 'display']" :key="l">
                        <div x-show="island.layers[l]"><dt x-text="{sky: 'Sky', base: 'Base', structure: 'Structure', fub: 'FUB lot', foreground: 'Foreground', fx: 'Effect', display: 'Display'}[l]"></dt><dd x-text="layerName(l)"></dd></div>
                    </template>
                    <div x-show="island.tint"><dt>Tint</dt><dd><span class="si-swatch is-small" :style="'background:' + island.tint"></span> <span x-text="island.tint"></span></dd></div>
                    <div><dt>Residents</dt><dd x-text="(island.residentsList || []).filter((r) => r.valid).length + ' / ' + capacity"></dd></div>
                </dl>

                <div class="si-ok" x-show="okText" data-test="ok"><span x-text="okText"></span> <a x-show="lastSig" class="si-link" :href="explorerTx(lastSig)" target="_blank" rel="noopener">Transaction</a></div>
                <p class="si-stage-text" x-show="stage" x-text="stageText(stage)" data-test="tx-stage"></p>
                <p class="si-error" x-show="txError" x-text="txError" data-test="tx-error"></p>

                {{-- owner tools --}}
                <div class="si-tools" x-show="isOwner">
                    <template x-for="l in mutableLayers" :key="l">
                        <button type="button" class="si-btn" :class="{'is-on': tool === 'layer:' + l}" :data-test="'tool-' + l" @click="openTool('layer:' + l)" x-text="'Change ' + noun(l)"></button>
                    </template>
                    <button type="button" class="si-btn" :class="{'is-on': tool === 'residents'}" data-test="tool-residents" @click="openTool('residents')">Residents</button>
                    <button type="button" class="si-btn" :class="{'is-on': tool === 'name'}" data-test="tool-name" @click="openTool('name')">Name</button>
                </div>
                <p class="si-muted si-small" x-show="!isOwner && $store.sol.connected">You are visiting. Only the owner can change this island.</p>

                {{-- change sky / effect --}}
                <template x-for="l in mutableLayers" :key="'pick-' + l">
                    <div class="si-tool" x-show="tool === 'layer:' + l">
                        <h3 class="si-h3" x-text="'Change ' + noun(l)"></h3>
                        <div class="si-opts si-opts--small">
                            <button type="button" class="si-opt si-opt--none" x-show="!required(l)" :class="{'is-on': !layerPick}" @click="previewLayer(l, 0)"><span x-text="'No ' + noun(l)"></span></button>
                            <template x-for="t in layerOptions(l)" :key="t.id">
                                <button type="button" class="si-opt" :class="{'is-on': layerPick === t.id}" @click="previewLayer(l, t.id)" :data-template="t.id" :title="t.name">
                                    <img :src="thumb(t.id)" :alt="t.name" loading="lazy"><span x-text="t.name"></span>
                                </button>
                            </template>
                        </div>
                        <div class="si-row">
                            <button type="button" class="si-btn si-btn--ghost" @click="openTool('layer:' + l)" :disabled="busy">Cancel</button>
                            <button type="button" class="si-btn si-btn--cta" data-test="save-layer" @click="saveLayer(l)" :disabled="busy" x-text="busy ? 'Saving…' : 'Save (one approval)'"></button>
                        </div>
                    </div>
                </template>

                {{-- name --}}
                <form class="si-tool" x-show="tool === 'name'" @submit.prevent="saveName()">
                    <h3 class="si-h3">Name your island</h3>
                    <input class="si-input" maxlength="32" x-model="nameDraft" placeholder="e.g. Kaax Outpost" data-test="name-input">
                    <div class="si-row"><button class="si-btn si-btn--cta" :disabled="busy" data-test="save-name" x-text="busy ? 'Saving…' : 'Save name'"></button></div>
                </form>

                {{-- residents --}}
                <div class="si-tool si-res" x-show="tool === 'residents'">
                    <h3 class="si-h3">Residents</h3>
                    <p class="si-muted si-small">Big slots (P) stand in the scene and are for Flovatars. Display slots (S) take any NFT; the first one shows on the display. Pick a slot, then an NFT, or just tap an NFT.</p>
                    <div class="si-slots" data-test="slots">
                        <template x-for="s in [...pSlots, ...sSlots.slice(0, Math.max(6, sSlots.filter((x) => slotItem(x)).length + 2))]" :key="s">
                            <div class="si-slot" :class="{'is-sel': selected === s, 'is-p': s.startsWith('P'), 'is-bad': slotItem(s) && slotItem(s).valid === false}" @click="selectSlot(s)" :data-slot="s">
                                <b x-text="s"></b>
                                <template x-if="slotItem(s)">
                                    <span class="si-slot-item">
                                        <img :src="artUrl(slotItem(s).asset)" alt="" loading="lazy">
                                        <small x-text="slotItem(s).name"></small>
                                        <em x-show="slotItem(s).status && slotItem(s).status !== 'valid'" x-text="statusText(slotItem(s).status)"></em>
                                        <button type="button" class="si-x si-x--small" @click.stop="removeSlot(s)" aria-label="Remove">×</button>
                                    </span>
                                </template>
                                <small class="si-muted" x-show="!slotItem(s)">empty</small>
                            </div>
                        </template>
                    </div>
                    <div class="si-box">
                        <div class="si-row si-box-tabs">
                            <button type="button" class="si-chip" :class="{'is-on': boxTab === 'flovatars'}" @click="boxTab = 'flovatars'" x-text="'Flovatars (' + flovatars.length + ')'"></button>
                            <button type="button" class="si-chip" :class="{'is-on': boxTab === 'others'}" @click="boxTab = 'others'" x-text="'Other NFTs (' + others.length + ')'"></button>
                        </div>
                        <p class="si-muted" x-show="$store.sol.loading">Reading your NFTs…</p>
                        <div class="si-box-list" x-show="boxTab === 'flovatars'" data-test="box-flovatars">
                            <template x-for="f in flovatars" :key="f.asset">
                                <button type="button" class="si-nft" :class="{'is-placed': placedSlot(f.asset)}" @click="place(f, 'flovatar')" :data-asset="f.asset" :title="f.name">
                                    <img :src="artUrl(f.asset)" alt="" loading="lazy"><small x-text="f.name.replace(/^Flovatar /, '')"></small>
                                    <em x-show="placedSlot(f.asset)" x-text="placedSlot(f.asset)"></em>
                                </button>
                            </template>
                            <p class="si-empty" x-show="!flovatars.length">No Flovatar in this account yet: they come through <a href="{{ $boot['portalUrl'] }}">the Portal</a>.</p>
                        </div>
                        <div class="si-box-list" x-show="boxTab === 'others'">
                            <template x-for="o in others.filter((x) => x.standard)" :key="o.asset">
                                <button type="button" class="si-nft" :class="{'is-placed': placedSlot(o.asset)}" @click="place(o, 'other')" :data-asset="o.asset" :title="o.name">
                                    <img :src="artUrl(o.asset)" alt="" loading="lazy"><small x-text="o.name"></small>
                                    <em x-show="placedSlot(o.asset)" x-text="placedSlot(o.asset)"></em>
                                </button>
                            </template>
                            <p class="si-empty" x-show="!others.length">No other NFT in this account.</p>
                        </div>
                    </div>
                    <div class="si-pending" x-show="pending.length" data-test="pending">
                        <span x-text="pending.length + (pending.length === 1 ? ' change' : ' changes')"></span>
                        <button type="button" class="si-btn si-btn--ghost" @click="discard()" :disabled="busy">Discard</button>
                        <button type="button" class="si-btn si-btn--cta" data-test="save-residents" @click="saveResidents()" :disabled="busy" x-text="busy ? 'Saving…' : 'Save (one approval)'"></button>
                    </div>
                </div>

                {{-- visitors: residents list --}}
                <div class="si-reslist" x-show="tool !== 'residents' && (island.residentsList || []).length">
                    <h3 class="si-h3">Who lives here</h3>
                    <ul>
                        <template x-for="r in island.residentsList" :key="r.slot">
                            <li :class="{'is-bad': !r.valid}"><b x-text="r.slot"></b> <img :src="artUrl(r.asset)" alt="" loading="lazy"> <span x-text="r.name || short(r.asset)"></span> <em x-show="!r.valid" x-text="statusText(r.status)"></em></li>
                        </template>
                    </ul>
                </div>
                <p class="si-row si-back"><a class="si-link" href="/islands">← The belt</a> <a class="si-link" href="/islands/terraform">Terraform another island</a></p>
            </section>
        </div>
    </template>
</div>
@endsection
