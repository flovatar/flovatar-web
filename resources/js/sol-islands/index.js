/**
 * Asteroid Islands on Solana: the /islands pages of the Solana host (resources/views/sol-islands/*, docs/SOLANA-ISLANDS.md).
 *
 * One bundle, two Alpine components on top of a shared wallet store:
 *   solIslandsHome   my islands + every island + my TerraKits
 *   (terraforming = the Islands builder v2 at /builder/asteroid: resources/js/sol-asteroid + ../islands/builder.mjs)
 *   solIslandsShow   the island: scene with residents, change sky / effect, place / remove residents, name
 * Wallets (wallet.mjs): the Solana account (Privy, email sign-up, signs only → /islands/api/send) or Phantom / Solflare / Backpack.
 * Every transaction: plain v0 without lookup table, built here (program.mjs), simulated first (/islands/api/rpc), then
 * signed; the holder pays the network fee and the storage. `?mock=1` = demo (api.mjs): nothing is signed or sent.
 */
import Alpine from 'alpinejs';
import {PublicKey} from '@solana/web3.js';
import {createApi, createMockApi, DEMO_ADDRESS} from './api.mjs';
import {WALLETS, walletDef, connectInjected, privyAdapter, loadFace, isSolanaAddress, shortAddr} from './wallet.mjs';
import {accountErrorMessage, reportAccountError, parseLoginMethods, devicePasskeyCapable, shouldOfferPasskey, passkeyOfferSkipped, skipPasskeyOffer, isEmail, createDemoAccount} from '../sol-account/account.mjs';
import * as P from './program.mjs';
import {loadTemplates, artDataUri, sceneSvg, blobUrl, anchorsFor} from './scene.mjs';
import {layerOptions, mutableNoun} from '../islands/compose.mjs';
import {relayFromApi} from '../sol-wallet/send.mjs';

const BOOT = window.SOL_ISLANDS || {};
const QUERY = new URLSearchParams(window.location.search);
const MOCK = QUERY.has('mock') && QUERY.get('mock') !== '0';
const SPEED = Number(QUERY.get('speed')) || 1;
const realApi = createApi(BOOT.api || '/islands/api');
const api = MOCK ? createMockApi(realApi, {speed: SPEED}) : realApi;
const STORE = MOCK ? 'flovatar.sol-islands.demo.wallet' : 'flovatar.sol-islands.wallet';
const PRIVY = BOOT.privy && BOOT.privy.appId && BOOT.privy.chunk ? BOOT.privy : null;
const LOGIN_METHODS = parseLoginMethods(PRIVY ? PRIVY.loginMethods : 'email'); // handed to Privy; email is the only button
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
const RARITY_LABEL = {common: 'Common', epic: 'Epic', legendary: 'Legendary'};

const saved = () => { try { return JSON.parse(localStorage.getItem(STORE) || 'null'); } catch (e) { return null; } };
const save = (v) => { try { localStorage.setItem(STORE, JSON.stringify(v)); } catch (e) { /* private mode */ } };

let configPromise = null;
const loadConfig = () => (configPromise = configPromise || api.config().catch((e) => { configPromise = null; throw e; }));

export const explorerTx = (sig) => (BOOT.explorer || 'https://explorer.solana.com') + '/tx/' + sig + (BOOT.explorerSuffix || '');
export const explorerAddr = (a) => (BOOT.explorer || 'https://explorer.solana.com') + '/address/' + a + (BOOT.explorerSuffix || '');

// ------------------------------------------------------------------------------------------------ transactions

/** Wait for a signature to confirm (devnet ≈ 1–15 s). */
async function confirm(sig, seconds = 75) {
    for (let i = 0; i < seconds; i++) {
        await sleep(i < 5 ? 600 : 1200);
        let st = null;
        try { st = (await api.rpc('getSignatureStatuses', [[sig], {searchTransactionHistory: false}])).value[0]; } catch (e) { continue; }
        if (st && st.err) { const err = new Error(P.programErrorMessage(st.err) || 'The transaction failed on Solana.'); err.sig = sig; throw err; }
        if (st && (st.confirmationStatus === 'confirmed' || st.confirmationStatus === 'finalized')) { return st; }
    }
    const err = new Error('Solana did not confirm the transaction in time. It may still land: check the explorer, then reload.');
    err.sig = sig;
    throw err;
}

const b64 = (bytes) => { let s = ''; for (let i = 0; i < bytes.length; i++) { s += String.fromCharCode(bytes[i]); } return btoa(s); };

/** Simulate (no signature needed), then sign + send with the wallet, then confirm. Returns the signature. */
async function signSendConfirm(wallet, tx, onStage) {
    onStage && onStage('checking');
    let sim = null;
    try { sim = await api.rpc('simulateTransaction', [b64(tx.serialize())]); } catch (e) { sim = null; }
    if (sim && sim.value && sim.value.err) {
        const msg = P.programErrorMessage(sim.value.err, sim.value.logs) || 'Solana would refuse this transaction.';
        const err = new Error(msg);
        err.logs = sim.value.logs;
        throw err;
    }
    onStage && onStage('signing');
    let sig;
    try { sig = await wallet.send(tx); } catch (e) {
        const msg = P.programErrorMessage(e && (e.message || e), e && e.logs);
        throw new Error(msg || (e && e.message) || 'The wallet could not send the transaction.');
    }
    onStage && onStage('confirming');
    await confirm(sig);
    return sig;
}

async function blockhash() {
    const r = await api.rpc('getLatestBlockhash', [{commitment: 'confirmed'}]);
    return r.value.blockhash;
}

// ------------------------------------------------------------------------------------------------ wallet store

/**
 * On the Solana site host the layout also loads the site's wallet (window.FlovatarWallet, resources/js/sol-wallet,
 * docs/SOLANA-SITE.md §Wallet): then it is the only wallet here (one picker, one connection, its sign-in is the site
 * session); transactions are signed by it and relayed by /islands/api/send (the islands cluster). Demo pages (?mock=1)
 * and the Islands host without the site wallet keep the store's own wallets.
 */
const SITE = !MOCK && window.FlovatarWallet && (window.FlovatarWallet.cluster || 'devnet') === (BOOT.cluster || 'devnet') ? window.FlovatarWallet : null;
// the islands relay (/islands/api/rpc + /send) for FlovatarWallet.signAndSend (resources/js/sol-wallet/send.mjs: fresh
// blockhash right before the wallet, our compute-unit price, one wallet request, re-broadcast until confirmed)
const islandsRelay = relayFromApi(api, b64);
const siteAdapter = (snap) => ({
    id: 'site', name: (snap.wallet && snap.wallet.name) || 'Solana wallet', address: snap.address,
    async send(tx) {
        return SITE.signAndSend(tx, {relay: islandsRelay});
    },
    disconnect: () => SITE.disconnect(),
});

function walletStore() {
    return {
        mock: MOCK,
        site: !!SITE,
        wallets: WALLETS.map((w) => ({id: w.id, name: w.name, site: w.site})),
        faceOn: !SITE && (!!PRIVY || MOCK),
        wallet: null, // adapter
        address: '',
        kind: '',
        holdings: null,
        loading: false,
        error: '',
        sheet: false, // connect / account sheet
        get open() { return this.sheet; },
        set open(v) {
            // site wallet: "Connect" opens the site picker; the sheet only shows the connected account
            if (v && SITE && !this.address) { SITE.connect().catch(() => null); return; }
            this.sheet = !!v;
        },
        // stage: idle (= the email screen) | code | wallet | restoring. passkey: platform authenticator on this device
        face: {stage: 'idle', email: '', code: '', busy: false, error: '', sent: '', passkey: false, offer: false, offerBusy: false, offerError: '', offerDone: false},
        facePasskeyCheck: null,
        accountEmail: '',
        balance: null,

        get connected() { return !!this.address; },
        get isFace() { return this.kind === 'privy'; },
        short(a) { return shortAddr(a || this.address); },
        installed(id) { const d = walletDef(id); return !!(d && d.provider()); },

        async init() {
            this.facePasskeyCheck = devicePasskeyCapable({mock: MOCK, query: QUERY}).then((v) => { this.face.passkey = v; return v; });
            if (SITE) {
                const sync = (snap) => {
                    if (snap && snap.address) {
                        if (snap.address !== this.address) { this.setWallet(siteAdapter(snap)); }
                    } else if (this.address) {
                        this.wallet = null; this.address = ''; this.kind = ''; this.holdings = null; this.balance = null;
                        window.dispatchEvent(new CustomEvent('sol-wallet', {detail: {address: ''}}));
                    }
                };
                SITE.on('change', sync);
                sync(SITE.snapshot());
                return;
            }
            const s = saved();
            if (!s) { return; }
            if (MOCK && s.kind === 'demo') { this.useDemo(); return; }
            if (MOCK && s.kind === 'privy') { this.faceRestore(); return; } // the demo account stays signed in for the visit
            if (s.kind === 'privy' && PRIVY) { this.faceRestore(); return; }
            const def = walletDef(s.kind);
            for (const ms of [0, 400, 1200]) {
                if (ms) { await sleep(ms); }
                if (this.address || !def || !def.provider()) { continue; }
                try { this.setWallet(await connectInjected(def, true)); } catch (e) { /* not trusted any more */ }
                return;
            }
        },
        setWallet(w) {
            this.wallet = w;
            this.address = w.address;
            this.kind = w.id;
            this.error = '';
            this.open = false;
            save({kind: w.id});
            this.follow(w);
            this.refresh();
            window.dispatchEvent(new CustomEvent('sol-wallet', {detail: {address: w.address}}));
        },
        follow(w) {
            const p = w.provider;
            if (!p || typeof p.on !== 'function' || p.__islandsFollowed) { return; }
            p.__islandsFollowed = true;
            try {
                p.on('accountChanged', (key) => {
                    const a = key && key.toString ? key.toString() : '';
                    if (this.kind !== w.id) { return; }
                    if (isSolanaAddress(a)) { this.setWallet({...w, address: a}); } else { this.disconnect(); }
                });
            } catch (e) { /* optional */ }
        },
        async connect(id) {
            this.error = '';
            const def = walletDef(id);
            if (!def.provider()) {
                if (def.deeplink && /Mobi|Android|iPhone|iPad/i.test(navigator.userAgent)) { window.location.href = def.deeplink(window.location.href, window.location.origin); return; }
                window.open(def.site, '_blank', 'noopener');
                return;
            }
            try { this.setWallet(await connectInjected(def)); } catch (e) { this.error = /reject|cancel/i.test(String(e && e.message)) ? 'You cancelled in ' + def.name + '.' : String((e && e.message) || e); }
        },
        useDemo() {
            this.setWallet({id: 'demo', name: 'Demo account', address: DEMO_ADDRESS, send: async () => 'demo'});
        },
        async disconnect() {
            if (this.wallet && this.wallet.disconnect) { await this.wallet.disconnect(); }
            this.wallet = null; this.address = ''; this.kind = ''; this.holdings = null; this.balance = null;
            this.face.offer = false; this.face.offerDone = false; this.face.offerError = '';
            save(null);
            window.dispatchEvent(new CustomEvent('sol-wallet', {detail: {address: ''}}));
        },
        async refresh() {
            if (!this.address) { return; }
            this.loading = true;
            try {
                const h = await api.wallet(this.address);
                if (h.address === this.address || MOCK) { this.holdings = h; this.balance = h.balance; }
            } catch (e) {
                this.error = e.message;
            } finally {
                this.loading = false;
            }
            window.dispatchEvent(new CustomEvent('sol-holdings'));
        },

        // ---- the Solana account (Privy; same flow as the Portal and FUB): email -> code -> account. Done.
        //      Face ID / passkey is optional (sol-account/account.mjs): sign-in link + "Add Face ID" card after email.
        faceProvider() {
            if (MOCK) { return Promise.resolve(mockFace()); }
            return loadFace(PRIVY, BOOT.cluster || 'devnet', LOGIN_METHODS);
        },
        faceWarm() { if (PRIVY && !MOCK) { this.faceProvider().catch(() => {}); } },
        faceFail(stage, e) { reportAccountError(stage, e); return accountErrorMessage(e, e && e.load ? 'load' : stage); },
        faceStart() { this.face.error = ''; this.face.code = ''; this.face.stage = 'idle'; this.faceWarm(); },
        async faceSendCode() {
            const email = String(this.face.email || '').trim();
            if (!isEmail(email)) { this.face.error = 'Type your email address.'; return; }
            this.face.busy = true; this.face.error = '';
            try { const p = await this.faceProvider(); await p.sendCode(email); this.face.sent = email; this.face.code = ''; this.face.stage = 'code'; } catch (e) { this.face.error = this.faceFail('email', e); } finally { this.face.busy = false; }
        },
        async faceVerify() {
            const code = String(this.face.code || '').replace(/\D/g, '');
            if (code.length !== 6) { this.face.error = 'Type the 6 digits from the email.'; return; }
            this.face.busy = true; this.face.error = '';
            try {
                const p = await this.faceProvider();
                await p.verifyCode(code);
            } catch (e) { this.face.error = this.faceFail('code', e); this.face.busy = false; return; }
            this.face.busy = false;
            await this.faceFinish('email');
        },
        async faceSignIn() {
            if (!this.face.passkey) { return; }
            this.face.busy = true; this.face.error = '';
            try { const p = await this.faceProvider(); await p.signInWithPasskey(); } catch (e) { this.face.error = this.faceFail('signin', e); this.face.busy = false; return; }
            this.face.busy = false;
            await this.faceFinish('passkey');
        },
        /** Signed in: open (or create) the Solana account. `method` = email | passkey | restore. */
        async faceFinish(method) {
            this.face.stage = 'wallet'; this.face.error = '';
            try {
                const p = await this.faceProvider();
                const address = await p.ensureWallet();
                if (!address || (!MOCK && !isSolanaAddress(address))) { throw new Error('ensureWallet returned no Solana address'); }
                this.face.stage = 'idle'; this.face.code = '';
                this.setWallet(MOCK ? {id: 'privy', name: 'Your Solana account', address, send: async () => 'demo', disconnect: () => p.logout()} : privyAdapter(p, address, api));
                const session = p.session ? p.session() : null;
                this.accountEmail = (session && session.email) || '';
                const capable = await this.facePasskeyCheck;
                this.face.offer = shouldOfferPasskey({method, passkeys: session ? session.passkeys : 0, capable, skipped: passkeyOfferSkipped()});
                this.face.offerDone = false; this.face.offerError = '';
                if (this.face.offer) { this.open = true; } // keep the sheet open for the optional card
            } catch (e) {
                this.face.stage = 'idle';
                this.face.error = this.faceFail('wallet', e);
            }
        },
        /** "Add Face ID" (optional): straight from the click; a failure never signs the holder out. */
        async faceSave() {
            this.face.offerBusy = true; this.face.offerError = '';
            try { const p = await this.faceProvider(); await p.savePasskey(); this.face.offer = false; this.face.offerDone = true; } catch (e) { this.face.offerError = this.faceFail('passkey', e); } finally { this.face.offerBusy = false; }
        },
        faceSkip() { skipPasskeyOffer(); this.face.offer = false; this.face.offerError = ''; this.open = false; },
        async faceRestore() {
            this.face.stage = 'restoring';
            try {
                const p = await this.faceProvider();
                const session = await p.restore();
                if (session) { await this.faceFinish('restore'); } else { this.face.stage = 'idle'; }
            } catch (e) { this.face.stage = 'idle'; }
        },
        copy(text) { try { navigator.clipboard.writeText(text || this.address); } catch (e) { /* on screen */ } },
    };
}

// demo Solana account (never signs): sol-account/account.mjs; kept for the visit (sessionStorage)
let demoFace = null;
function mockFace() {
    if (!demoFace) {
        let store = null;
        try { store = window.sessionStorage; } catch (e) { store = null; }
        demoFace = createDemoAccount({address: DEMO_ADDRESS, speed: SPEED, storage: store});
    }
    return demoFace;
}

// ------------------------------------------------------------------------------------------------ shared helpers

function stageText(stage, wallet) {
    return {
        checking: 'Checking the transaction with Solana…',
        signing: wallet && wallet.id === 'privy' ? 'Signing with your Solana account…' : 'Approve it in your wallet…',
        confirming: 'Waiting for Solana to confirm…',
    }[stage] || '';
}

// ------------------------------------------------------------------------------------------------ home

function solIslandsHome() {
    return {
        cfg: null, islands: [], loading: true, error: '', filter: 'all',
        get sol() { return Alpine.store('sol'); },
        get mine() { return (this.sol.holdings && this.sol.holdings.islands) || []; },
        get kits() { return (this.sol.holdings && this.sol.holdings.terrakits) || []; },
        kitCount(r) { return this.kits.filter((k) => k.rarity === r).length; },
        get shown() { return this.filter === 'all' ? this.islands : this.islands.filter((i) => i.rarity === this.filter); },
        async init() {
            try {
                this.cfg = await loadConfig();
                this.islands = (await api.islands()).islands.slice().reverse();
            } catch (e) { this.error = e.message; } finally { this.loading = false; }
            window.addEventListener('sol-holdings', () => this.reloadIslands());
        },
        async reloadIslands() { try { this.islands = (await api.islands()).islands.slice().reverse(); } catch (e) { /* keep */ } },
        thumb(i) { return MOCK ? '' : '/islands/' + i.serial + '/scene.svg'; },
        label(r) { return RARITY_LABEL[r] || r; },
        short: shortAddr,
        mockThumbs: {},
        async mockThumb(i) {
            if (!MOCK || this.mockThumbs[i.serial]) { return; }
            const t = await loadTemplates(api, Object.values(i.layers || {}));
            this.mockThumbs[i.serial] = blobUrl(sceneSvg(this.cfg, i, t), 'card-' + i.serial);
        },
    };
}

// ------------------------------------------------------------------------------------------------ island page

function solIslandsShow() {
    return {
        serial: Number(BOOT.serial) || 0, cfg: null, island: null, error: '', loading: true,
        scene: '', sceneBusy: false, art: {},
        tool: '', // '' | 'layer:sky' | 'layer:fx' | 'residents' | 'name'
        layerPick: null, plan: {}, selected: '', busy: false, stage: '', txError: '', okText: '', lastSig: '', nameDraft: '',
        boxTab: 'flovatars',
        get sol() { return Alpine.store('sol'); },
        get isOwner() { return !!(this.island && this.sol.address && this.island.owner === this.sol.address); },
        get rarity() { return this.island ? this.island.rarity : 'common'; },
        get premiumN() { return this.cfg ? (this.cfg.premium[this.rarity] || 0) : 0; },
        get capacity() { return this.cfg ? this.cfg.capacity[this.rarity] : 5; },
        get pSlots() { return Array.from({length: this.premiumN}, (_, i) => 'P' + (i + 1)); },
        get sSlots() { return Array.from({length: this.capacity - this.premiumN}, (_, i) => 'S' + (i + 1)); },
        get current() { const m = {}; for (const r of (this.island && this.island.residentsList) || []) { m[r.slot] = r; } return m; },
        get pending() {
            const changes = [];
            const cur = this.current;
            for (const s of new Set([...Object.keys(cur), ...Object.keys(this.plan)])) {
                if (!(s in this.plan)) { continue; }
                const a = cur[s] ? cur[s].asset : null;
                const b = this.plan[s] ? this.plan[s].asset : null;
                if (a !== b) { changes.push({slot: s, from: a, to: b}); }
            }
            return changes;
        },
        get flovatars() { return (this.sol.holdings && this.sol.holdings.flovatars) || []; },
        get others() { return (this.sol.holdings && this.sol.holdings.others) || []; },
        slotItem(s) { return s in this.plan ? this.plan[s] : (this.current[s] || null); },
        placedSlot(asset) {
            for (const s of [...this.pSlots, ...this.sSlots]) { const it = this.slotItem(s); if (it && it.asset === asset) { return s; } }
            return '';
        },
        label(r) { return RARITY_LABEL[r] || r; },
        noun: mutableNoun,
        thumb(id) { return '/islands/api/templates/' + id + '.svg'; },
        artUrl(a) { return api.artUrl(a); },
        short: shortAddr, explorerAddr, explorerTx,
        statusText(st) { return {valid: '', 'not-owned': 'Moved out', 'island-owner-changed': 'Waiting for the new owner', 'slot-invalid': 'Slot closed', 'type-not-allowed': 'Not allowed here', 'account-mismatch': 'Unknown'}[st] || st; },
        layerName(l) { const id = this.island && this.island.layers[l]; const t = id && this.cfg && this.cfg.templates.find((x) => x.id === Number(id)); return t ? t.name : (id ? '#' + id : 'None'); },
        get mutableLayers() { return this.cfg ? (this.cfg.mutableLayers || []).filter((l) => this.cfg.layers[l] && this.cfg.layers[l].allowed.includes(this.rarity)) : []; },
        layerOptions(l) { return this.cfg ? layerOptions(this.cfg, l, this.rarity) : []; },
        required(l) { return !!(this.cfg && this.cfg.layers[l] && this.cfg.layers[l].required.includes(this.rarity)); },

        async init() {
            try {
                this.cfg = await loadConfig();
                await this.load(false);
            } catch (e) { this.error = e.status === 404 ? 'This island does not exist (yet).' : e.message; }
            this.loading = false;
            window.addEventListener('sol-wallet', () => { this.plan = {}; this.tool = ''; });
        },
        async load(fresh) {
            this.island = await api.island(this.serial, fresh);
            this.nameDraft = this.island.name || '';
            await this.render();
        },
        /** scene with residents: valid premium residents at the anchors, the first valid standard resident on the display */
        async render(layersOverride) {
            if (!this.island) { return; }
            this.sceneBusy = true;
            const layers = layersOverride || this.island.layers;
            const t = await loadTemplates(api, Object.values(layers));
            const shown = [];
            for (const s of this.pSlots) {
                const it = this.slotItem(s);
                if (it && (it.valid !== false) && (it.family === 'Flovatar' || it.premium)) { shown.push({slot: s, asset: it.asset}); }
            }
            const firstS = this.sSlots.map((s) => [s, this.slotItem(s)]).find(([, it]) => it && it.valid !== false);
            const hrefs = await Promise.all(shown.map((r) => artDataUri(api, r.asset)));
            const screen = firstS ? {href: await artDataUri(api, firstS[1].asset), slot: firstS[0]} : null;
            this.scene = blobUrl(sceneSvg(this.cfg, {...this.island, layers}, t, shown.map((r, i) => ({slot: r.slot, href: hrefs[i]})), screen && screen.href ? screen : null), 'island');
            this.sceneBusy = false;
        },
        get anchors() { return this.cfg && this.island ? anchorsFor(this.cfg, this.rarity, this.island.layers) : {}; },

        // ---- tools
        openTool(t) {
            this.txError = ''; this.okText = '';
            this.tool = this.tool === t ? '' : t;
            if (t.startsWith('layer:')) { this.layerPick = this.island.layers[t.slice(6)] || 0; }
            if (this.tool !== 'residents') { this.plan = {}; this.selected = ''; this.render(); }
            if (this.tool === 'residents') { this.boxTab = this.flovatars.length ? 'flovatars' : 'others'; }
        },
        previewLayer(l, id) { this.layerPick = id; const layers = {...this.island.layers}; if (id) { layers[l] = id; } else { delete layers[l]; } this.render(layers); },
        async saveLayer(l) {
            const id = Number(this.layerPick) || 0;
            const old = Number(this.island.layers[l]) || 0;
            if (id === old) { this.tool = ''; return; }
            await this.run(async () => {
                if (MOCK) { return api.apply({kind: 'layer', serial: this.serial, layer: l, templateId: id}); }
                const owner = this.sol.address;
                const {tx} = P.ownerTx({payer: owner, blockhash: await blockhash(), cuLimit: P.CU.setLayer,
                    ixs: [P.setLayerIx({program: this.cfg.program, owner, island: this.island.asset, layer: l, templateId: id, oldTemplate: old})]});
                return {signature: await signSendConfirm(this.sol.wallet, tx, (s) => { this.stage = s; })};
            }, 'The ' + mutableNoun(l) + ' changed.');
        },
        selectSlot(s) { if (!this.isOwner || this.busy) { return; } this.selected = this.selected === s ? '' : s; },
        canGo(item, slot) { return slot.startsWith('P') ? !!item.premium || item.family === 'Flovatar' : true; },
        place(item, kind) {
            if (this.busy) { return; }
            let slot = this.selected;
            const isP = (s) => s.startsWith('P');
            if (!slot || (isP(slot) && kind !== 'flovatar')) {
                // first free slot: premium for Flovatars, else standard
                const pool = kind === 'flovatar' && item.premium ? [...this.pSlots, ...this.sSlots] : this.sSlots;
                slot = pool.find((s) => !this.slotItem(s)) || '';
            }
            if (!slot) { this.txError = 'No free slot: remove a resident first.'; return; }
            const was = this.placedSlot(item.asset);
            const plan = {...this.plan};
            if (was) { plan[was] = null; }
            plan[slot] = {asset: item.asset, name: item.name, family: kind === 'flovatar' ? 'Flovatar' : null, premium: kind === 'flovatar' && item.premium, valid: true};
            this.plan = plan;
            this.selected = '';
            this.txError = '';
            this.render();
        },
        removeSlot(s) { if (this.busy) { return; } this.plan = {...this.plan, [s]: null}; this.render(); },
        discard() { this.plan = {}; this.selected = ''; this.render(); },
        async saveResidents() {
            const changes = this.pending;
            if (!changes.length) { return; }
            const clears = changes.filter((c) => c.from).map((c) => c.slot);
            const sets = changes.filter((c) => c.to).map((c) => ({slot: c.slot, asset: c.to}));
            await this.run(async () => {
                if (MOCK) { return api.apply({kind: 'residents', serial: this.serial, clears, sets}); }
                const owner = this.sol.address;
                const existing = (this.island.residentsList || []).length;
                const total = P.residentTxs({program: this.cfg.program, owner, island: this.island.asset, clears, sets, blockhash: await blockhash(), existing}).length;
                let sig = '';
                let left = sets.slice();
                let first = true;
                for (let i = 0; first || left.length; i++) {
                    // rebuild each batch with a fresh blockhash (a slow approval must not expire the next one)
                    const batch = P.residentTxs({program: this.cfg.program, owner, island: this.island.asset, clears: first ? clears : [], sets: left, blockhash: await blockhash(), existing})[0];
                    sig = await signSendConfirm(this.sol.wallet, batch.tx, (st) => { this.stage = st + (total > 1 ? ' ' + (i + 1) + '/' + total : ''); });
                    left = left.slice(batch.sets);
                    first = false;
                }
                return {signature: sig};
            }, changes.length === 1 ? '1 change saved.' : changes.length + ' changes saved.');
            this.plan = {};
        },
        async saveName() {
            const name = String(this.nameDraft || '').trim();
            if (!name || new TextEncoder().encode(name).length > 32 || /[<>\u0000-\u001f]/.test(name)) { this.txError = 'Names are 1 to 32 characters, without < or >.'; return; }
            if (name === this.island.name) { this.tool = ''; return; }
            await this.run(async () => {
                if (MOCK) { return api.apply({kind: 'name', serial: this.serial, name}); }
                const owner = this.sol.address;
                const {tx} = P.ownerTx({payer: owner, blockhash: await blockhash(), cuLimit: P.CU.setName, ixs: [P.setNameIx({program: this.cfg.program, owner, island: this.island.asset, name})]});
                return {signature: await signSendConfirm(this.sol.wallet, tx, (s) => { this.stage = s; })};
            }, 'Name saved.');
        },
        async run(fn, ok) {
            if (this.busy) { return; }
            this.busy = true; this.txError = ''; this.okText = ''; this.stage = '';
            try {
                const r = await fn();
                this.stage = 'reading';
                await sleep(MOCK ? 0 : 600);
                await this.load(true);
                this.lastSig = (r && r.signature && r.signature !== 'demo') ? r.signature : '';
                this.tool = '';
                this.okText = ok;
                this.sol.refresh();
            } catch (e) {
                this.txError = e.message || String(e);
            } finally {
                this.busy = false; this.stage = '';
            }
        },
        stageText(s) { if (s === 'reading') { return 'Saved. Reading the island again…'; } const [k, n] = String(s).split(' '); return stageText(k, this.sol.wallet) + (n ? ' (' + n + ')' : ''); },
        hotStyle(s) { const a = this.anchors[s]; return a ? 'left:' + (a[0] / 3025.27 * 100) + '%;top:' + ((a[1] - 190) / 4033.12 * 100) + '%' : 'display:none'; },
        get isNew() { return QUERY.has('new'); },
    };
}

window.Alpine = Alpine;
Alpine.store('sol', walletStore());
Alpine.data('solIslandsHome', solIslandsHome);
Alpine.data('solIslandsShow', solIslandsShow);
window.__solIslands = {api, P, MOCK, PublicKey};
document.addEventListener('alpine:init', () => {});
Alpine.start();
Alpine.store('sol').init();
