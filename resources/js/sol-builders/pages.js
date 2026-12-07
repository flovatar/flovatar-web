/**
 * Builders on the Solana host (SOLANA_BUILDERS, docs/SOLANA-SITE.md §F6). Three parts:
 *
 *  1. Mixins for the Flow builders' Alpine components (resources/js/app/builder.js, flobot-builder.js, dust-builder.js):
 *     the Flow views and composer are reused as they are; on the Solana host `window.FlovatarChainMixins` swaps the
 *     wallet/chain calls (components = the connected wallet's Solana Flobits, availability = the builders' registries,
 *     create = a Solana transaction signed by window.FlovatarWallet). Installed when this module loads, i.e. before
 *     app.js starts Alpine. Flow host: the mixins are never defined, the Flow builders are unchanged.
 *  2. /dust/claim: ĐUST balance, the drip of each Flovatar (Flow FlovatarInbox rules) with a Claim button, Get ĐUST.
 *  3. Customisations in the item page owner tools (name / story / position / unlock 3D + chat), ĐUST burned.
 * Config: window.SOL_SITE.builders (SolSite::clientConfig: program, getDust, likeeSeries) — null when the flag is off.
 */
import * as B from './tx.mjs';
import {configPda} from '../sol-site/tx.mjs';
import {api, accountData, accountsData, run, explorer} from '../sol-site/client.mjs';
import {wallet, addressOf, requireWallet} from '../sol-site/wallet.mjs';

const bcfg = () => ((window.SOL_SITE || {}).builders) || null;
const program = () => bcfg().program;
const ERRORS = {...B.BUILDER_ERRORS, 2006: 'Someone created one just before you. Try again.'};

const h = (tag, attrs = {}, ...kids) => {
    const el = document.createElement(tag);
    for (const [k, v] of Object.entries(attrs)) {
        if (v == null || v === false) { continue; }
        if (k === 'class') { el.className = v; } else if (k.startsWith('on')) { el.addEventListener(k.slice(2), v); } else { el.setAttribute(k, v === true ? '' : v); }
    }
    for (const k of kids.flat()) { if (k != null && k !== false) { el.append(k.nodeType ? k : document.createTextNode(String(k))); } }
    return el;
};
const dispatch = (name, detail = {}) => window.dispatchEvent(new CustomEvent(name, {detail}));
const dustFloat = (v) => Number(v) / 1e8;

// ------------------------------------------------------------------------------------------------ chain state

let statePromise = null;
/** {config: {dustMint, paused}, builders: BuilderConfig} of the builders program; throws when it isn't deployed. */
export function chainState(force = false) {
    if (!statePromise || force) {
        statePromise = (async () => {
            const [c, b] = await accountsData([configPda(program()).toBase58(), B.buildersPda(program()).toBase58()]);
            if (!c || !b) { throw new Error('The builders are not live on this network yet.'); }
            return {config: B.decodeConfig(c), builders: B.decodeBuilderConfig(b)};
        })();
        statePromise.catch(() => { statePromise = null; });
    }
    return statePromise;
}

/** Is a combination / name free? Flow registry (locked hash index, chunk by lo) + the Solana marker ["uniq", k, sha256]. */
export async function registryCheck(regKind, s) {
    const P = program();
    const {hash, value} = B.regHash(s);
    const pdas = Array.from({length: 16}, (_, i) => B.registryChunkPda(P, regKind, i).toBase58());
    const heads = await accountsData(pdas, {offset: 0, length: 32});
    const chunks = [];
    heads.forEach((d, i) => { if (d && d.length >= 32) { chunks.push({chunk: i, lo: new DataView(d.buffer, d.byteOffset, d.byteLength).getBigUint64(12, true)}); } });
    if (!chunks.length) { throw new Error('The builder is not ready yet (registry missing).'); }
    const chunk = B.chunkFor(chunks, value);
    const [full, mark] = await accountsData([pdas[chunk], B.uniqueMarkPda(P, regKind, hash).toBase58()]);
    const onFlow = !!full && B.registryHas(B.decodeRegistryChunk(full).values, value);
    return {free: !onFlow && !mark, chunk, onFlow, onSolana: !!mark};
}

export async function dustBalance(owner, mint) {
    return B.tokenAmount(await accountData(B.ataOf(owner, mint).toBase58()));
}

/** The connected wallet's Solana Flobits in the Flow builders' component shape. */
async function solComponents(addr, templates) {
    const w = await api('/wallet/' + addr + '?fresh=1');
    const rarityOf = {};
    for (const t of templates || []) { rarityOf[Number(t.flow_id)] = t.rarity; }
    return ((w && w.items && w.items.flobit) || []).map((f) => ({
        id: String(f.flow_id), templateId: Number(f.template_id), category: B.CAT_NAME[f.category] || String(f.category),
        rarity: rarityOf[Number(f.template_id)] || null, asset: f.address,
    }));
}

/** Loader + error modal of the v2 layout around a builder transaction. */
async function act(label, fn) {
    dispatch('loading-start', {kind: 'work', label});
    try {
        const out = await fn((msg) => dispatch('loading-progress', {label: msg}));
        dispatch('loading-completed');
        return out;
    } catch (e) {
        dispatch('loading-completed');
        dispatch('transaction-error', {message: (e && e.message) || String(e)});
        return null;
    }
}

// ------------------------------------------------------------------------------------------------ 1. builder mixins

function common(base) {
    return {
        solAddress: null,
        solDust: null,
        solError: '',
        init() {
            if (base.init) { base.init.call(this); }
            const load = async () => {
                this.solAddress = addressOf(wallet());
                this.solError = '';
                if (!this.solAddress) { this.loadComponents([]); return; }
                try {
                    this.loadComponents(await solComponents(this.solAddress, this.templates));
                    const st = await chainState();
                    this.solDust = await dustBalance(this.solAddress, st.config.dustMint);
                    if (this.solLoaded) { await this.solLoaded(st); }
                } catch (e) { this.solError = (e && e.message) || String(e); }
            };
            window.addEventListener('sol-wallet-change', load);
            load();
        },
        loggedIn() { return !!this.solAddress; },
        address() { return this.solAddress; },
        balance() { return 1; }, // no Flow storage top-up on Solana (the wallet pays the rent of the new accounts)
        isDapperWallet() { return false; },
        dustBalance() { return this.solDust == null ? 0 : dustFloat(this.solDust); },
        searchComponentsToBuy() { this.checkoutCart = {}; },
        checkoutTotal() { return 0; },
        solConnect() { requireWallet().connect().catch((e) => dispatch('transaction-error', {message: e.message})); },
        async solCheck(regKind, combo) {
            const r = await act('Checking the combination', () => registryCheck(regKind, combo));
            if (r) { this.handleCheckResults({result: r.free, onFlow: r.onFlow, onSolana: r.onSolana}); }
            return r;
        },
    };
}

const mixins = {
    builderData: (base) => ({
        ...base,
        ...common(base),
        checkAvailabilityClick() {
            this.searchComponentsToBuy();
            return this.solCheck(B.REG.flovatarCombo, B.flovatarCombination(B.FLOVATAR_TRAITS.map((k) => Number(this.templateIds[k] || 0))));
        },
        async createFlovatarClick() {
            if (!this.solAddress) { this.solConnect(); return; }
            const sig = await act('Creating your Flovatar', async (say) => {
                const st = await chainState(true);
                if (st.config.paused || (st.builders.pauseFlags & B.PAUSE.flovatar)) { throw new Error(ERRORS[6053]); }
                const spark = this.getSpark();
                if (!spark || !this.hasAllComponents()) { throw new Error('You need a Spark, and one boost for each rare / epic / legendary trait.'); }
                const traits = B.FLOVATAR_TRAITS.map((k) => Number(this.templateIds[k] || 0));
                const chk = await registryCheck(B.REG.flovatarCombo, B.flovatarCombination(traits));
                if (!chk.free) { throw new Error(ERRORS[6061]); }
                const boosts = [...this.getBoostId('rare'), ...this.getBoostId('epic'), ...this.getBoostId('legendary')];
                const optional = ['accessory', 'hat', 'eyeglasses', 'background'].map((c) => this.getOptionalFlobit(c)).filter(Boolean);
                const ix = B.mintFlovatarIx({program: program(), owner: this.solAddress, nextId: st.builders.nextFlovatarId, sparkId: spark.id,
                    traits, boostIds: boosts, optionalIds: optional, comboChunk: chk.chunk});
                this.solCreated = {kind: 'flovatar', id: String(st.builders.nextFlovatarId)};
                return run([ix], B.CU.mint_flovatar_from_spark, say, ERRORS);
            });
            if (sig) { this.solCreated.sig = sig; this.handleFlovatarCreated(); }
        },
    }),
    flobotBuilderData: (base) => ({
        ...base,
        ...common(base),
        checkAvailabilityClick() {
            return this.solCheck(B.REG.flobotCombo, B.flobotCombination(B.FLOBOT_PARTS.map((k) => Number(this.templateIds[k] || 0))));
        },
        async createFlobotClick() {
            if (!this.solAddress) { this.solConnect(); return; }
            const sig = await act('Building your Flobot', async (say) => {
                const st = await chainState(true);
                if (st.config.paused || (st.builders.pauseFlags & B.PAUSE.flobot)) { throw new Error(ERRORS[6053]); }
                const kits = this.getFlobotKit();
                if (!kits || !this.hasAllComponents()) { throw new Error('You need a Flobot kit of this rarity (or 5 kits of the rarity below).'); }
                const parts = B.FLOBOT_PARTS.map((k) => Number(this.templateIds[k] || 0));
                const chk = await registryCheck(B.REG.flobotCombo, B.flobotCombination(parts));
                if (!chk.free) { throw new Error(ERRORS[6061]); }
                const ix = B.buildFlobotIx({program: program(), owner: this.solAddress, nextId: st.builders.nextFlobotId, kitIds: kits, parts,
                    backgroundId: this.getOptionalFlobit('background'), comboChunk: chk.chunk});
                this.solCreated = {kind: 'flobot', id: String(st.builders.nextFlobotId)};
                return run([ix], B.CU.build_flobot, say, ERRORS);
            });
            if (sig && this.handleFlobotCreated) { this.handleFlobotCreated(); } else if (sig) { this.showFlobotCreated = true; }
        },
    }),
    dustBuilderData: (base) => ({
        ...base,
        ...common(base),
        solSeries: null,
        solPrice: null,
        loadDustAccessories() { /* Flow accessories: not on Solana */ },
        async solLoaded() { await this.solLoadSeries(); },
        async solLoadSeries() {
            const s = this.getCurrentSeries();
            if (!s) { return; }
            const d = await accountData(B.likeeSeriesPda(program(), s.flow_id).toBase58());
            this.solSeries = d ? B.decodeLikeeSeries(d) : null;
        },
        solTemplates() {
            const out = new Array(8).fill(0);
            const ids = this.traitsTemplatesIds();
            for (const [layer, t] of Object.entries(ids)) { const l = Number(layer); if (l >= 1 && l <= 8 && t) { out[l - 1] = Number(t); } }
            return out;
        },
        /** On-chain price (ĐUST, 1e-8) of the current pick, or null when the series isn't loaded / a template is unknown. */
        solCurrentPrice() { return this.solSeries ? B.likeePrice(this.solSeries, this.solTemplates()) : null; },
        getTotalPrice() { const p = this.solCurrentPrice(); return p == null ? base.getTotalPrice.call(this) : dustFloat(p); },
        hasEnoughDust() { const p = this.solCurrentPrice(); return this.solDust != null && p != null && this.solDust >= p; },
        checkAvailabilityClick() {
            const s = this.getCurrentSeries();
            if (s) { return this.solCheck(B.REG.likeeCombo, B.likeeCombination(s.flow_id, this.solTemplates())); }
        },
        async createCollectibleClick() {
            if (!this.solAddress) { this.solConnect(); return; }
            const s = this.getCurrentSeries();
            const sig = await act('Minting your Likee', async (say) => {
                const st = await chainState(true);
                if (st.config.paused || (st.builders.pauseFlags & B.PAUSE.likee)) { throw new Error(ERRORS[6053]); }
                await this.solLoadSeries();
                const t = this.solTemplates();
                const price = this.solCurrentPrice();
                if (price == null) { throw new Error('This pick is not on sale on Solana.'); }
                this.solDust = await dustBalance(this.solAddress, st.config.dustMint);
                if (this.solDust < price) { throw new Error('Not enough ĐUST: you need ' + B.formatDust(price) + ' ĐUST. Get ĐUST: ' + (bcfg().getDust || '/get-dust')); }
                const chk = await registryCheck(B.REG.likeeCombo, B.likeeCombination(s.flow_id, t));
                if (!chk.free) { throw new Error(ERRORS[6061]); }
                // max_price = the price shown now: the mint fails (PriceTooHigh) instead of burning more if it went up
                const ix = B.mintLikeeIx({program: program(), owner: this.solAddress, nextId: st.builders.nextLikeeId, series: s.flow_id, templates: t,
                    maxPrice: price, comboChunk: chk.chunk, dustMint: st.config.dustMint});
                this.solCreated = {kind: 'likee', id: String(st.builders.nextLikeeId), price};
                return run([ix], B.CU.mint_likee, say, ERRORS);
            });
            if (sig) {
                this.solCreated.sig = sig;
                if (this.handleCollectibleCreated) { this.handleCollectibleCreated(); } else { this.showCollectibleCreated = true; }
                this.solDust = await dustBalance(this.solAddress, (await chainState()).config.dustMint).catch(() => this.solDust);
            }
        },
    }),
};

if (typeof window !== 'undefined' && bcfg() && bcfg().program) {
    window.FlovatarChainMixins = mixins;
}

// ------------------------------------------------------------------------------------------------ 3. customisations

const PRICE_KEY = {name: 'name', story: 'story', position: 'position', '3d': '3d', chat: 'chat'};

/** Owner-tools box of a Flovatar / Likee item page: name (once), story, position, unlock 3D / chat. */
export function customBox({item, say, done}) {
    const kind = item.kind === 'flovatar' ? 1 : 4;
    const prefix = kind === 1 ? 'flovatar_' : 'likee_';
    const box = h('div', {class: 'sol-custom', 'data-sol-custom': true}, h('h3', {class: 'sol-h3'}, 'Customise'));
    const note = h('p', {class: 'sol-note'}, 'Each change burns ĐUST from your wallet. ');
    box.append(note);
    const priced = (key) => h('small', {class: 'sol-price', 'data-sol-price': prefix + key});
    const row = (label, key, input, build, extra = null) => {
        const btn = h('button', {type: 'button', class: 'v2-btn v2-btn--ghost sol-btn-sm', [`data-sol-custom-${key}`]: true, onclick: () => go(key, build)}, label);
        return h('div', {class: 'sol-custom__row'}, input, btn, priced(key), extra);
    };
    const name = h('input', {class: 'sol-input', maxlength: '31', placeholder: 'Name (3–31 characters, once)', 'aria-label': 'Name'});
    const story = h('textarea', {class: 'sol-input', maxlength: '300', rows: '2', placeholder: 'Add a chapter to its story (up to 300 characters)', 'aria-label': 'Story'});
    const lat = h('input', {class: 'sol-input sol-input--sm', inputmode: 'decimal', placeholder: 'Latitude', 'aria-label': 'Latitude'});
    const lon = h('input', {class: 'sol-input sol-input--sm', inputmode: 'decimal', placeholder: 'Longitude', 'aria-label': 'Longitude'});
    const owner = () => addressOf(wallet());
    const attrs = item.attributes || {};
    const flags = Number(attrs.flags || 0);
    async function go(key, build) {
        try {
            const st = await chainState(true);
            if (st.config.paused || (st.builders.pauseFlags & B.PAUSE.custom)) { throw new Error(ERRORS[6053]); }
            const ixs = await build(st);
            const price = st.builders.prices[prefix + PRICE_KEY[key]];
            const bal = await dustBalance(owner(), st.config.dustMint);
            if (price != null && bal < price) { throw new Error('Not enough ĐUST: this costs ' + B.formatDust(price) + ' ĐUST, you have ' + B.formatDust(bal) + '.'); }
            say('Preparing…');
            const sig = await run(ixs, B.CU.set_name, say, ERRORS);
            await done(sig, 'Saved. It shows on the item in a minute.');
        } catch (e) { say((e && e.message) || String(e), 'err'); }
    }
    if (!attrs.name || /^Flovatar #|^Stardust Collectible #/.test(String(attrs.name))) {
        box.append(row('Set name', 'name', name, async (st) => {
            const n = name.value.trim();
            if ([...n].length < 3 || [...n].length > 31) { throw new Error(ERRORS[6072]); }
            const reg = kind === 1 ? B.REG.flovatarName : B.REG.likeeName;
            const chk = await registryCheck(reg, n);
            if (!chk.free) { throw new Error(ERRORS[6062]); }
            return [B.setNameIx({program: program(), owner: owner(), kind, assetId: item.flowId, name: n, nameChunk: chk.chunk, dustMint: st.config.dustMint})];
        }));
    }
    box.append(row('Add to story', 'story', story, async (st) => {
        const t = story.value.trim();
        if (!t) { throw new Error(ERRORS[6073]); }
        return [B.addStoryIx({program: program(), owner: owner(), kind, assetId: item.flowId, text: t, dustMint: st.config.dustMint})];
    }));
    box.append(row('Set position', 'position', h('span', {class: 'sol-row'}, lat, lon), async (st) =>
        [B.setPositionIx({program: program(), owner: owner(), kind, assetId: item.flowId, lat: lat.value, lon: lon.value, dustMint: st.config.dustMint})]));
    if (kind === 1) {
        for (const [what, label] of [['3d', 'Unlock 3D'], ['chat', 'Unlock chat']]) {
            if (flags & B.UNLOCK[what]) { box.append(h('p', {class: 'sol-note'}, label.replace('Unlock ', '') + ' unlocked.')); continue; }
            box.append(row(label, what, h('span'), async (st) => [B.unlockIx({program: program(), owner: owner(), assetId: item.flowId, what, dustMint: st.config.dustMint})]));
        }
    }
    chainState().then((st) => {
        for (const el of box.querySelectorAll('[data-sol-price]')) {
            const p = st.builders.prices[el.getAttribute('data-sol-price')];
            el.textContent = p == null ? '' : B.formatDust(p) + ' ĐUST';
        }
    }).catch((e) => { note.append(h('span', {class: 'sol-status is-err'}, e.message)); });
    return box;
}

// ------------------------------------------------------------------------------------------------ 2. /dust/claim

function dustPage(root) {
    const out = root.querySelector('[data-sol-dust-out]');
    const balEl = root.querySelector('[data-sol-dust-balance]');
    const cta = root.querySelector('[data-sol-dust-cta]');
    const status = h('p', {class: 'sol-status', role: 'status', 'aria-live': 'polite'});
    const say = (msg, kind = '') => { status.className = 'sol-status' + (kind ? ' is-' + kind : ''); status.textContent = msg; };
    async function render() {
        const me = addressOf(wallet());
        if (cta) { cta.hidden = !!me; }
        out.replaceChildren();
        if (!me) { if (balEl) { balEl.textContent = '—'; } return; }
        out.append(h('p', {class: 'sol-note'}, 'Reading your Flovatars…'));
        try {
            const st = await chainState(true);
            const bal = await dustBalance(me, st.config.dustMint);
            if (balEl) { balEl.textContent = B.formatDust(bal) + ' ĐUST'; }
            const w = await api('/wallet/' + me + '?fresh=1');
            const flovatars = ((w && w.items && w.items.flovatar) || []);
            const now = Math.floor(Date.now() / 1000);
            const paused = st.config.paused || (st.builders.pauseFlags & B.PAUSE.drip);
            const list = h('ul', {class: 'sol-drip', 'data-sol-drip': true});
            let total = 0n;
            for (const f of flovatars) {
                const a = f.attributes || {};
                const p = B.dripPreview({lastDrip: a.last_drip == null ? null : Number(a.last_drip), rare: Number(a.rare || 0), epic: Number(a.epic || 0), legendary: Number(a.legendary || 0), now, builders: st.builders});
                total += p.amount;
                const btn = h('button', {type: 'button', class: 'v2-btn sol-btn-sm', 'data-sol-claim': f.flow_id, disabled: paused || !p.days ? true : null,
                    onclick: async () => {
                        try {
                            const sig = await run([B.createAtaIdempotentIx({payer: me, owner: me, mint: st.config.dustMint}),
                                B.claimDripIx({program: program(), payer: me, owner: me, flovatarId: f.flow_id, dustMint: st.config.dustMint})], B.CU.claim_drip, say, ERRORS);
                            say('Claimed. ', 'ok');
                            status.append(h('a', {href: explorer('tx', sig), target: '_blank', rel: 'noopener'}, 'View transaction'));
                            await render();
                        } catch (e) { say((e && e.message) || String(e), 'err'); }
                    }}, p.days ? 'Claim ' + B.formatDust(p.amount) + ' ĐUST' : 'Nothing yet');
                list.append(h('li', {class: 'sol-drip__row'},
                    h('a', {href: '/flovatars/' + f.flow_id}, f.name || ('Flovatar #' + f.flow_id)),
                    h('span', {class: 'sol-note'}, p.unknown ? 'drip start unknown (claimed through the Portal?)' : (p.days ? p.days + ' days' : 'less than a day since the last claim')),
                    btn));
            }
            out.replaceChildren(
                h('p', {}, flovatars.length ? 'Your Flovatars earn ĐUST every day (Flow rule: (3 + rarity score) × 0.91447 per day). Claimable now: ' + B.formatDust(total) + ' ĐUST.' : 'No Flovatar on Solana in this wallet.'),
                paused ? h('p', {class: 'sol-status is-err'}, 'The drip is paused right now.') : '',
                list, status);
        } catch (e) { out.replaceChildren(h('p', {class: 'sol-status is-err'}, (e && e.message) || String(e))); }
    }
    window.addEventListener('sol-wallet-change', render);
    render();
}

/** The Solana strip of a builder page: connect button / ĐUST balance; errors of the chain state (not deployed…). */
function builderBar(bar) {
    const bal = bar.querySelector('[data-sol-dust-balance]');
    const btn = bar.querySelector('[data-sol-builder-connect]');
    const msg = bar.querySelector('[data-sol-builder-msg]');
    async function render() {
        const me = addressOf(wallet());
        if (btn) { btn.hidden = !!me; }
        try {
            const st = await chainState();
            if (msg) { msg.textContent = st.config.paused ? 'Paused right now.' : ''; }
            if (bal) { bal.textContent = me ? B.formatDust(await dustBalance(me, st.config.dustMint)) : '—'; }
        } catch (e) { if (msg) { msg.textContent = (e && e.message) || String(e); } }
    }
    window.addEventListener('sol-wallet-change', render);
    render();
}

export function bootBuilders() {
    if (!bcfg()) { return; }
    const dust = document.querySelector('[data-sol-page="dust"]');
    if (dust) { dustPage(dust); }
    const bar = document.querySelector('[data-sol-page="builder"]');
    if (bar) { builderBar(bar); }
}

export {mixins as _mixins};
