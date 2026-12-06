<x-guest-layout>
@include('solfub.partials.head')
{{-- FUB on Solana studio (docs/SOLANA-FUB.md): draft editor -> Commit (wallet) -> operator sync -> Publish (creator signs
     the manifest rebuilt from the program's events + the terms hash) -> Manage. Same builder shell and classes as the
     Flow FUB studio (layouts/_fub-v1.scss). User art only via <img>. --}}
<section class="isl fub flovatar-builder fub-shell sf" x-data="solfubStudio({{ (int) $draftId }})" data-solfub="studio">
    @include('solfub.partials.demo')
    <div class="flovatar-builder_bg"></div>
    <div class="flovatar-builder_frame">
        <div class="flovatar-builder_content">

            {{-- ======== gate: connect, sign in, pick/create a draft ======== --}}
            <div class="fub-shell_gate" x-show="!d">
                <div class="widget-frame"><div class="widget-content">
                    <p class="isl-crumbs"><a :href="'/fub' + (MOCK ? '?mock=1' : '')">FUB</a> › <span>Studio</span> · <span x-text="'Solana ' + (BOOT.cluster || '')"></span></p>
                    <div x-show="!wallet"><p>Connect your Solana account to open your studio.</p><button class="fub-btn" @click="openWallets()" data-solfub="connect">Connect</button></div>
                    <div x-show="needsSignIn" x-cloak><p x-text="'Connected: ' + (wallet ? short(wallet.address) : '') + '. Sign in with a free signature (no transaction).'"></p><button class="fub-btn" @click="signIn()" :disabled="!!walletBusy" data-solfub="sign-in">Sign in</button></div>
                    <template x-if="wallet && !needsSignIn && !id">
                        <div data-solfub="drafts">
                            <h3>Your drafts</h3>
                            <ul class="sf-list"><template x-for="x in drafts" :key="x.id"><li><a :href="'/fub/studio/' + x.id" x-text="x.name"></a> <span class="fub-badge" x-text="x.status"></span></li></template></ul>
                            <p class="muted" x-show="!drafts.length">No drafts yet.</p>
                            <div class="fub-row"><input type="text" maxlength="40" class="fub-input fub-name" placeholder="Name your FUB" x-model="newName" @keydown.enter="createDraft()" aria-label="Name of the new FUB"><button class="fub-btn" @click="createDraft()" :disabled="!!busy" data-solfub="create">Start</button></div>
                        </div>
                    </template>
                    <p x-show="loading">Loading your draft…</p>
                    <p class="isl-notice isl-error" x-show="error" x-text="error" x-cloak role="alert" data-solfub="error"></p>
                    <p class="muted" x-show="walletBusy" x-text="walletBusy"></p>
                </div></div>
            </div>

            <template x-if="d">
            <div class="fub-shell_wrap">
                {{-- ================= LEFT: options ================= --}}
                <div class="fub-shell_options">
                    <div class="fub-shell_info">
                        <div class="widget-frame"><div class="widget-content">
                            <div class="fub-info-head">
                                <p class="isl-crumbs"><a :href="'/fub' + (MOCK ? '?mock=1' : '')">FUB</a> › <span>Studio</span> · <span x-text="short(wallet && wallet.address)"></span> <button class="isl-link" @click="signOut()" x-show="!MOCK">Sign out</button></p>
                                <h1 x-text="d.name"></h1>
                                <p class="fub-info-state">
                                    <span class="fub-badge" x-text="d.status" data-solfub="status"></span>
                                    <span class="fub-badge" x-show="d.chainId" x-text="'FUB #' + d.chainId"></span>
                                    <span class="fub-badge sync" x-show="committed" x-text="d.syncState === 'idle' ? 'on chain' : (d.syncState === 'error' ? 'sync error' : 'waiting for the operator…')" data-solfub="sync-state"></span>
                                    <span class="fub-badge" x-text="budget.tier + ' tier'"></span>
                                </p>
                            </div>
                            <div class="fub-info-meters">
                                <div class="fub-meter" :class="{warn: budget.used >= budget.slots}"><span x-text="'Item slots ' + budget.used + ' / ' + budget.slots"></span><div class="bar"><i :style="'width:' + pct(budget.used, budget.slots) + '%'"></i></div></div>
                                <div class="fub-meter" :class="{warn: budget.layers > budget.maxLayers}"><span x-text="'Layers ' + budget.layers + ' / ' + budget.maxLayers"></span><div class="bar"><i :style="'width:' + pct(budget.layers, budget.maxLayers) + '%'"></i></div></div>
                                <div class="fub-meter" :class="{warn: budget.heaviest > budget.composedCap}"><span x-text="'Heaviest ' + fmtBytes(budget.heaviest) + ' / ' + fmtBytes(budget.composedCap)"></span><div class="bar"><i :style="'width:' + pct(budget.heaviest, budget.composedCap) + '%'"></i></div></div>
                                <div class="fub-meter"><span x-text="'Large items ' + budget.largeItems + ' / ' + budget.largeCap"></span><div class="bar"><i :style="'width:' + pct(budget.largeItems, budget.largeCap) + '%'"></i></div></div>
                            </div>
                        </div></div>
                        <span class="connector"></span>
                    </div>
                    @include('solfub.partials.assistant')

                    <div class="fub-shell_panel">
                        <div class="widget-frame">
                            <div class="fub-shell_tabs" role="tablist" aria-label="Studio sections">
                                <button type="button" role="tab" class="btn btn-sm btn-gray" :class="{active: tab === 'layers'}" @click="tab = 'layers'"><span class="inner">Layers</span></button>
                                <button type="button" role="tab" class="btn btn-sm btn-gray" :class="{active: tab === 'settings'}" @click="tab = 'settings'" x-show="!published"><span class="inner">Settings</span></button>
                                <button type="button" role="tab" class="btn btn-sm btn-gray" :class="{active: tab === 'commit'}" @click="openCommit()" x-show="!committed" data-solfub="tab-commit"><span class="inner">Commit</span></button>
                                <button type="button" role="tab" class="btn btn-sm btn-gray" :class="{active: tab === 'sync'}" @click="tab = 'sync'" x-show="committed" data-solfub="tab-sync"><span class="inner">On chain</span></button>
                                <button type="button" role="tab" class="btn btn-sm btn-gray" :class="{active: tab === 'publish'}" @click="preflight()" x-show="committed && !published" data-solfub="tab-publish"><span class="inner">Publish</span></button>
                                <button type="button" role="tab" class="btn btn-sm btn-gray" :class="{active: tab === 'manage'}" @click="tab = 'manage'" x-show="published" data-solfub="tab-manage"><span class="inner">Manage</span></button>
                            </div>
                            <p class="isl-notice isl-error" x-show="error" x-text="error" x-cloak data-solfub="error" role="alert"></p>
                            <p class="isl-notice isl-n-ok" x-show="notice" x-cloak role="status" data-solfub="notice"><span x-text="notice"></span> <a class="isl-link" x-show="explorerTx(lastSig)" :href="explorerTx(lastSig)" target="_blank" rel="noopener">View on Solana Explorer</a></p>

                            <div class="widget-content scrollable-frame">
                                <div class="scroll-y" tabindex="-1">

                                    {{-- layers & items --}}
                                    <div x-show="tab === 'layers'" role="tabpanel">
                                        <template x-for="(l, li) in d.layers" :key="l.key">
                                            <div class="fub-layerbox">
                                                <div class="fub-layer">
                                                    <b class="grow" x-text="(li + 1) + '. ' + l.name"></b>
                                                    <span class="fub-badge" x-text="l.required ? 'required' : 'optional'"></span>
                                                    <template x-if="!published">
                                                        <span class="fub-layer-tools">
                                                            <button class="isl-link" @click="moveLayer(li, -1)" aria-label="Move layer toward the back">↑</button>
                                                            <button class="isl-link" @click="moveLayer(li, 1)" aria-label="Move layer toward the front">↓</button>
                                                            <button class="isl-link" @click="toggleRequired(l)" x-text="l.required ? 'Make optional' : 'Make required'"></button>
                                                            <button class="isl-link" @click="deleteLayer(l)">Delete</button>
                                                        </span>
                                                    </template>
                                                </div>
                                                <div class="fub-items">
                                                    <template x-for="it in itemsOf(l.key)" :key="it.id">
                                                        <div class="fub-item" :class="{on: picks[l.key] === it.id}" @click="pick(l, it)" data-solfub="studio-item">
                                                            <div class="fub-thumb"><img :src="itemImg(it)" :alt="it.name" loading="lazy"></div>
                                                            <b x-text="it.name"></b>
                                                            <small x-text="'Đ' + it.price + ' · ' + fmtBytes(it.size) + (it.maxMint ? ' · max ' + it.maxMint : '') + (it.curveBps ? ' · curve' : '')"></small>
                                                            <small><span class="fub-badge" x-show="committed" x-text="it.live ? 'live' : (it.chainItemId !== null && it.chainItemId !== undefined ? (it.synced ? 'on chain #' + it.chainItemId : 'changed') : 'not on chain')"></span></small>
                                                            <small x-show="!it.live"><button class="isl-link" @click.stop="openItem(it)">Edit</button><button class="isl-link" @click.stop="deleteItem(it)">Delete</button></small>
                                                        </div>
                                                    </template>
                                                    <button class="fub-item fub-item-add" @click="openItem(null, l.key)" data-solfub="add-item">+ Add item</button>
                                                </div>
                                            </div>
                                        </template>
                                        <div class="fub-layerbox" x-show="!published">
                                            <h3>Add a layer</h3>
                                            <p class="muted">Layers stack in this order: the first is drawn at the back, the last on top.</p>
                                            <div class="fub-row">
                                                <input type="text" maxlength="32" placeholder="e.g. Background" x-model="newLayer.name" @keydown.enter="addLayer()" aria-label="New layer name" class="fub-input" style="max-width:260px" data-solfub="layer-name">
                                                <label><input type="checkbox" x-model="newLayer.required"> required</label>
                                                <button class="fub-btn alt" @click="addLayer()" data-solfub="add-layer">Add layer</button>
                                            </div>
                                        </div>
                                    </div>

                                    {{-- settings --}}
                                    <div x-show="tab === 'settings'" class="fub-form fub-pad" role="tabpanel">
                                        <label>Name<input type="text" maxlength="40" :value="d.name" @change="saveSettings({name: $event.target.value})"></label>
                                        <label>Description<textarea maxlength="500" :value="d.description" @change="saveSettings({description: $event.target.value})"></textarea></label>
                                        <label>Royalty on resales (0-10 %, can only go down after publish)<input type="number" min="0" max="10" step="0.5" :value="(d.settings.royalty_bps || 0) / 100" @change="saveSettings({royalty_bps: Math.round(Number($event.target.value) * 100)})"></label>
                                        <label><span><input type="checkbox" :checked="d.settings.unique !== false" @change="saveSettings({unique: $event.target.checked})"> Every F.U.N. is a unique combination</span></label>
                                        <label>Max F.U.N.s (0 = your mint cap)<input type="number" min="0" :value="d.settings.max_supply || 0" @change="saveSettings({max_supply: Number($event.target.value)})"></label>
                                        <label>Licence for holders
                                            <select :value="d.settings.license || 'holder-commercial'" @change="saveSettings({license: $event.target.value})"><option value="holder-commercial">Holder may use commercially</option><option value="personal">Personal use</option><option value="cc0">CC0 (public domain)</option></select>
                                        </label>
                                    </div>

                                    {{-- commit: burn vouchers + bind an island (creator signs) --}}
                                    <div x-show="tab === 'commit'" class="fub-pad" data-solfub="commit-panel" role="tabpanel">
                                        <h3>Commit: burn FUB vouchers</h3>
                                        <p>Committing burns the vouchers you pick, creates your FUB on Solana and binds it to one of your islands. Then the operator writes your layers and items to the chain while you keep editing; you check and publish them yourself.</p>
                                        <template x-if="assets">
                                            <div>
                                                <h4 x-text="'Your FUB vouchers (' + assets.vouchers.length + ')'"></h4>
                                                <div class="sf-vouchers" role="group" aria-label="FUB vouchers">
                                                    <template x-for="v in assets.vouchers" :key="v.address">
                                                        <label class="sf-voucher" :class="['isl-r-' + v.rarity, {on: selVouchers.includes(v.address)}]" :data-voucher="v.address">
                                                            <input type="checkbox" class="fub-sr" :checked="selVouchers.includes(v.address)" @change="toggleVoucher(v.address)">
                                                            <span class="isl-chip" :class="'isl-r-' + v.rarity" x-text="v.rarity"></span>
                                                            <b x-text="v.name"></b><small x-text="short(v.address)"></small>
                                                        </label>
                                                    </template>
                                                </div>
                                                <p class="isl-notice" x-show="!assets.vouchers.length" data-solfub="no-vouchers">This Solana account holds no FUB vouchers. Move your FUB vouchers through <a href="/portal">the Portal</a> first.</p>
                                                <p x-show="selVouchers.length" x-text="'Selected ' + selVouchers.length + ': ' + capacity.slots + ' item slots, ' + capacity.mints.toLocaleString('en-US') + ' mints, ' + capacity.tier + ' tier (' + capacity.layers + ' layers)' + (capacity.txs > 1 ? ' · two signatures (commit 15, then absorb the rest)' : '')"></p>
                                                <fieldset class="fub-isl-pick" data-solfub="commit-islands">
                                                    <legend>Island for your FUB building</legend>
                                                    <p class="isl-error" x-show="!assets.islands.length">You need an Asteroid Island on Solana to commit a FUB.</p>
                                                    <div class="fub-isl-list" role="radiogroup">
                                                        <template x-for="i in assets.islands" :key="i.address">
                                                            <label class="fub-isl-opt" :class="{on: island === i.address, off: !i.free}">
                                                                <input type="radio" class="fub-sr" name="sf-island" :value="i.address" :disabled="!i.free" :checked="island === i.address" @change="island = i.address">
                                                                <span class="isl-chip" :class="'isl-r-' + i.rarity" x-text="i.rarity || 'island'"></span>
                                                                <b class="fub-isl-title" x-text="i.name"></b>
                                                                <span class="fub-isl-sub" x-text="short(i.address)"></span>
                                                                <small class="fub-isl-why" x-show="!i.free" x-text="i.reason"></small>
                                                            </label>
                                                        </template>
                                                    </div>
                                                </fieldset>
                                                <p class="fub-perm" role="note"><b>This is permanent.</b> The vouchers are burned and the FUB stays bound to the island you pick, even if you sell or transfer the island. One FUB per island.</p>
                                                <button class="fub-btn" @click="commit()" :disabled="!selVouchers.length || !island || !!busy" data-solfub="commit">Commit and burn</button>
                                                <p class="muted sf-small" x-text="'You sign one plain transaction (no lookup tables) with ' + (wallet ? wallet.name : 'your wallet') + '; it is checked against the program first.'"></p>
                                            </div>
                                        </template>
                                    </div>

                                    {{-- on chain: operator sync --}}
                                    <div x-show="tab === 'sync'" class="fub-pad" data-solfub="sync-panel" role="tabpanel">
                                        <h3>On chain</h3>
                                        <p>FUB <a class="mono" :href="explorerAddr(d.fub)" target="_blank" rel="noopener" x-text="short(d.fub)"></a> on island <span class="mono" x-text="short(d.island)"></span>.</p>
                                        <p x-show="d.syncState === 'idle'" class="isl-n-ok" data-solfub="in-sync">Your draft is on chain. Check it and publish when you are ready.</p>
                                        <p x-show="d.syncState === 'pending'" data-solfub="sync-pending">Waiting for the operator to write your latest changes.</p>
                                        <p x-show="d.syncState === 'running'">The operator is writing your draft…</p>
                                        <p x-show="d.syncState === 'error'" class="isl-error" x-text="'The operator stopped: ' + (d.syncError || 'unknown error')"></p>
                                        <p class="isl-notice" x-show="operatorCount === 0" data-solfub="no-operator">No operator key is registered in the FUB program on this cluster yet, so nothing is written for now. Your draft stays safe here.</p>
                                        <button class="fub-btn alt" @click="requestSync()" :disabled="!!busy" data-solfub="request-sync">Write my changes</button>
                                        <h4>Operator log</h4>
                                        <ol class="sf-log" data-solfub="sync-log">
                                            <template x-for="(e, i) in syncLog" :key="i"><li :class="{err: !e.ok}"><span x-text="e.label"></span> <a class="isl-link" x-show="explorerTx(e.signature)" :href="explorerTx(e.signature)" target="_blank" rel="noopener">tx</a><small class="isl-error" x-show="e.error" x-text="e.error"></small></li></template>
                                        </ol>
                                        <p class="muted" x-show="!syncLog.length">Nothing written yet.</p>
                                    </div>

                                    {{-- publish: the creator signs the exact manifest + terms --}}
                                    <div x-show="tab === 'publish'" class="fub-pad" data-solfub="publish-panel" role="tabpanel">
                                        <h3>Publish</h3>
                                        <template x-if="check">
                                            <div>
                                                <template x-for="b in check.blockers"><p class="isl-error" x-text="b"></p></template>
                                                <template x-for="p in check.problems"><p class="isl-error" x-text="p" data-solfub="problem"></p></template>
                                                <p x-show="check.ok" class="isl-n-ok" data-solfub="manifest-ok">The chain matches your draft: every item, price and text below is what you sign.</p>
                                                <p x-text="check.items + ' items in ' + check.layers + ' layers · ' + check.tier + ' tier · heaviest F.U.N. ' + fmtBytes(check.heaviest) + ' of ' + fmtBytes(check.cap)"></p>
                                                <div class="sf-manifest"><span>Manifest</span><code data-solfub="manifest" x-text="check.manifest"></code></div>
                                                <details class="sf-ops" open><summary x-text="'What it covers (' + check.opsText.length + ' steps, rebuilt from the program’s own events)'"></summary>
                                                    <ol><template x-for="(t, i) in check.opsText" :key="i"><li x-text="t"></li></template></ol>
                                                </details>
                                                <details class="sf-terms"><summary>Creator terms</summary>
                                                    <pre class="sf-terms-text" x-text="BOOT.terms ? BOOT.terms.text : ''"></pre>
                                                    <p class="muted sf-small" x-text="'Terms hash ' + (BOOT.terms ? BOOT.terms.hash : '') + (termsOk ? ' (checked in your browser)' : ' (does not match!)')"></p>
                                                </details>
                                                <label class="sf-accept"><input type="checkbox" x-model="terms" data-solfub="terms"> I accept the creator terms. Publishing is final.</label>
                                                <button class="fub-btn" @click="publish()" :disabled="!canPublish || !!busy" data-solfub="publish">Sign and publish</button>
                                            </div>
                                        </template>
                                        <button class="isl-link" @click="preflight()">Check again</button>
                                    </div>

                                    {{-- manage (after publish) --}}
                                    <div x-show="tab === 'manage'" class="fub-pad" data-solfub="manage-panel" role="tabpanel">
                                        <p><a class="fub-btn" :href="'/fub/' + d.chainId + (MOCK ? '?mock=1' : '')" data-solfub="open-builder">Open the public builder</a></p>
                                        <div class="fub-row">
                                            <button class="fub-btn alt" @click="creatorAction('pause')">Pause minting</button>
                                            <button class="fub-btn alt" @click="creatorAction('resume')">Resume</button>
                                            <button class="fub-btn alt" @click="creatorAction('close')">Close for good</button>
                                        </div>
                                        <h3>New items</h3>
                                        <p class="muted">Add items to free slots in your existing layers (Layers tab). After the operator writes them, make them live with your signature:</p>
                                        <button class="fub-btn" @click="commitAdditions()" x-show="!MOCK">Make new items live</button>
                                    </div>
                                </div>
                            </div>
                        </div>
                        <span class="connector"></span>
                    </div>
                </div>

                {{-- ================= RIGHT: the big preview (the builder's machine) ================= --}}
                <div class="flovatar-machine fub-shell_machine">
                    <div class="widget-frame machine-frame no-bg">
                        <div class="widget-content machine-box no-bg">
                            <div class="machine fub-shell_stage">
                                <div class="flovatar-img sf-stack" data-solfub="studio-preview">
                                    <template x-for="(it, i) in previewLayers" :key="'p' + it.id"><img :src="itemImg(it)" :alt="i === 0 ? 'Preview of your F.U.N. with the selected items' : ''" :style="'z-index:' + (i + 1)"></template>
                                </div>
                            </div>
                        </div>
                    </div>
                    <ul class="btns-list">
                        <li><button type="button" @click="shuffle()" class="btn btn-lilac btn-tall"><span class="inner">Randomize</span></button></li>
                        <li x-show="!MOCK && previewUrl"><a :href="previewUrl" target="_blank" rel="noopener" class="btn btn-lilac btn-icon" aria-label="Open the preview in a new tab"><span class="inner"><i class="icon-camera" aria-hidden="true"></i></span></a></li>
                    </ul>
                </div>
            </div>
            </template>
        </div>
    </div>

    {{-- ======== item dialog ======== --}}
    <template x-if="d && formOpen">
    <div class="fub-dialog" @keydown.escape.window="formOpen = false" role="dialog" aria-modal="true" :aria-label="form.id ? 'Edit item' : 'New item'">
        <div class="fub-form" data-solfub="item-dialog">
            <h3 x-text="form.id ? 'Edit item' : 'New item'"></h3>
            <label>SVG file <span class="muted">(3000×3000 canvas, shapes only: no text, scripts or external images; up to 32 KB after cleaning, 64 KB for a large item)</span>
                <input type="file" accept=".svg,image/svg+xml" @change="pickFile($event)" data-solfub="item-file">
            </label>
            <label>Layer<select x-model="form.layer"><template x-for="l in d.layers" :key="l.key"><option :value="l.key" x-text="l.name"></option></template></select></label>
            <label>Name<input type="text" maxlength="40" x-model="form.name" data-solfub="item-name"></label>
            <label>Description<textarea maxlength="200" x-model="form.description"></textarea></label>
            <label>Rarity<select x-model="form.rarity"><option>common</option><option>rare</option><option>epic</option><option>legendary</option></select></label>
            <label>Price in ĐUST (minimum Đ1)<input type="number" min="1" step="1" x-model.number="form.price" data-solfub="item-price"></label>
            <label>Supply<select x-model="form.supply"><option value="unlimited">Unlimited</option><option value="capped">Limited edition</option><option value="curve">Price curve (rises with every mint)</option></select></label>
            <label x-show="form.supply !== 'unlimited'">Max mints of this item<input type="number" min="1" x-model.number="form.max_mint"></label>
            <label x-show="form.supply === 'curve'">Increase per mint (%, up to 10)<input type="number" min="0.01" max="10" step="0.01" :value="(form.curve_bps / 100).toFixed(2)" @input="form.curve_bps = Math.round(Number($event.target.value) * 100)"></label>
            <label x-show="form.supply === 'curve'">Ceiling price (ĐUST)<input type="number" :min="form.price" x-model.number="form.price_cap"></label>
            <label><span><input type="checkbox" x-model="form.large"> Large item (64 KB budget, limited per FUB)</span></label>
            <div class="fub-row">
                <button class="fub-btn" @click="saveItem()" :disabled="!!busy" data-solfub="item-save">Save item</button>
                <button class="fub-btn alt" @click="formOpen = false">Cancel</button>
            </div>
        </div>
    </div>
    </template>
    {{-- ======== in-page confirm ======== --}}
    <template x-if="dlg">
    <div class="fub-modal" @keydown.escape.window="dlgClose(false)" data-solfub="confirm-dialog">
        <div class="fub-modal_back" @click="dlgClose(false)" aria-hidden="true"></div>
        <div class="fub-modal_box" role="alertdialog" aria-modal="true" aria-labelledby="sf-dlg-title" aria-describedby="sf-dlg-body">
            <h3 id="sf-dlg-title" x-text="dlg.title"></h3>
            <div id="sf-dlg-body"><p x-text="dlg.body"></p><p class="fub-perm" x-show="dlg.warn" x-text="dlg.warn"></p></div>
            <div class="fub-modal_actions">
                <button type="button" class="fub-btn alt" @click="dlgClose(false)">Cancel</button>
                <button type="button" class="fub-btn" :class="{danger: dlg.danger}" @click="dlgClose(true)" x-text="dlg.ok" data-solfub="confirm-ok"></button>
            </div>
        </div>
    </div>
    </template>
    @include('solfub.partials.wallet')
    <div class="fub-busy" x-show="busy || walletBusy" x-text="busy || walletBusy" x-cloak role="status"></div>
</section>
</x-guest-layout>
