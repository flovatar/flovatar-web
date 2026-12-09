/**
 * Flovatar market on Solana: /market pages of the Solana host (resources/views/sol-market/*, docs/SOLANA-MARKET.md).
 *
 * Trading = Tensor's audited Marketplace program (tcmp.mjs encodes its instructions, byte-identical to Tensor's client).
 * Listings made here are ordinary Tensor listings (also on tensor.trade); the treasury is maker broker of listings made
 * here and taker broker of purchases made here. Prices in ĐUST (Token-2022) or SOL; Core royalties always paid in full.
 *
 * Pages in the site's v2 layout (resources/views/sol-market/layout.blade.php); components on the store `sol`, which
 * follows the site wallet window.FlovatarWallet (no wallet of the market's own):
 *   solMarket          grid of listed items: kind / currency / text filters, sort, floor per kind
 *   solMarketItem      one item: buy (quote: price + royalty + 2% fee), list (SOL or ĐUST), edit price, delist
 *   solMarketMe        my items (unlisted) + my listings
 *   solMarketActivity  recent lists / sales / delists (chain events)
 *   solGetDust         Get ĐUST: Jupiter Plugin locked to ĐUST (mainnet), Privy passthrough shim
 * Every transaction: ONE legacy message, no lookup table (Phantom social-login accounts can sign it), simulated first
 * (/market/api/rpc), then signed. `?mock=1` = demo (api.mjs): nothing is signed or sent.
 */
import {PublicKey, TransactionInstruction, TransactionMessage, VersionedTransaction} from '@solana/web3.js';
import {createApi, createMockApi, DEMO_ADDRESS, parseAmount, formatAmount, sendWithSiteWallet} from './api.mjs';
import * as T from './tcmp.mjs';
import {shortAddr} from '../sol-islands/wallet.mjs';

const BOOT = window.SOL_MARKET || {};
const QUERY = new URLSearchParams(window.location.search);
const MOCK = QUERY.has('mock') && QUERY.get('mock') !== '0';
const SPEED = Number(QUERY.get('speed')) || 1;
const realApi = createApi(BOOT.api || '/market/api');
const api = MOCK ? createMockApi(realApi, {speed: SPEED}) : realApi;
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
const SOL_DECIMALS = 9;
const DUST_DECIMALS = 8;


let configPromise = null;
const loadConfig = () => (configPromise = configPromise || api.config().catch((e) => { configPromise = null; throw e; }));

export const explorerTx = (sig) => (BOOT.explorer || 'https://explorer.solana.com') + '/tx/' + sig + (BOOT.explorerSuffix || '');
export const explorerAddr = (a) => (BOOT.explorer || 'https://explorer.solana.com') + '/address/' + a + (BOOT.explorerSuffix || '');

/** "1.5 ĐUST" / "0.01 SOL" from base units. */
export function price(amount, currency, group = true) {
    if (amount === null || amount === undefined) { return ''; }
    const dust = !!currency;
    return formatAmount(BigInt(amount), dust ? DUST_DECIMALS : SOL_DECIMALS, group) + (dust ? ' ĐUST' : ' SOL');
}
const KIND_LABEL = {flovatar: 'Flovatar', flobit: 'Flobit', flobot: 'Flobot', collectible: 'Stardust Collectible', pack: 'Pack', island: 'Island'};

// ------------------------------------------------------------------------------------------------ transactions

async function confirm(sig, seconds = 75) {
    for (let i = 0; i < seconds; i++) {
        await sleep(i < 5 ? 600 : 1200);
        let st = null;
        try { st = (await api.rpc('getSignatureStatuses', [[sig], {searchTransactionHistory: false}])).value[0]; } catch (e) { continue; }
        if (st && st.err) { const err = new Error(T.marketErrorMessage(st.err) || 'The transaction failed on Solana.'); err.sig = sig; throw err; }
        if (st && (st.confirmationStatus === 'confirmed' || st.confirmationStatus === 'finalized')) { return st; }
    }
    const err = new Error('Solana did not confirm the transaction in time. It may still land: check the explorer, then reload.');
    err.sig = sig;
    throw err;
}
const b64 = (bytes) => { let s = ''; for (let i = 0; i < bytes.length; i++) { s += String.fromCharCode(bytes[i]); } return btoa(s); };

/** ONE legacy transaction (no lookup table), fee payer = the holder. */
export function marketTx(payer, ix, blockhash) {
    const instruction = new TransactionInstruction({programId: new PublicKey(ix.programId), data: ix.data instanceof Uint8Array ? ix.data : Uint8Array.from(ix.data),
        keys: ix.keys.map((k) => ({pubkey: new PublicKey(k.pubkey), isSigner: k.isSigner, isWritable: k.isWritable}))});
    const message = new TransactionMessage({payerKey: new PublicKey(payer), recentBlockhash: blockhash, instructions: [instruction]}).compileToLegacyMessage();
    return new VersionedTransaction(message);
}

async function signSendConfirm(wallet, tx, onStage) {
    onStage && onStage('checking');
    let sim = null;
    try { sim = await api.rpc('simulateTransaction', [b64(tx.serialize())]); } catch (e) { sim = null; }
    if (sim && sim.value && sim.value.err) {
        const err = new Error(T.marketErrorMessage(sim.value.err, sim.value.logs) || 'Solana would refuse this transaction.');
        err.logs = sim.value.logs;
        throw err;
    }
    onStage && onStage('signing');
    let sig;
    try { sig = await wallet.send(tx); } catch (e) {
        const msg = T.marketErrorMessage(e && (e.message || e), e && e.logs);
        throw new Error(msg || (/reject|cancel/i.test(String(e && e.message)) ? 'You cancelled in the wallet.' : (e && e.message) || 'The wallet could not send the transaction.'));
    }
    onStage && onStage('confirming');
    await confirm(sig);
    return sig;
}
async function blockhash() { return (await api.rpc('getLatestBlockhash', [{commitment: 'confirmed'}])).value.blockhash; }

function stageText(stage, wallet) {
    return {
        checking: 'Checking the transaction with Solana…',
        signing: 'Approve it in your wallet…',
        confirming: 'Waiting for Solana to confirm…',
        reading: 'Done. Reading the market again…',
    }[stage] || '';
}

// ------------------------------------------------------------------------------------------------ wallet store

/**
 * `sol` store over the site's wallet, window.FlovatarWallet (resources/js/sol-wallet: Phantom / Solflare / Backpack /
 * email account, SIWS sign-in, the v2 navigation button). The market no longer has a wallet of its own: connect opens
 * the site's picker, and every change arrives through the `sol-wallet-change` event. Sending: the wallet SIGNS
 * (signTransaction), the page broadcasts through /market/api/send (keyed RPC on the server, TxGuard: TCMP only); wallets
 * without signTransaction use signAndSend. `?mock=1`: demo address, nothing is signed or sent.
 */
const fw = () => window.FlovatarWallet || null;

function walletStore() {
    return {
        mock: MOCK,
        address: '', walletName: '', holdings: null, loading: false, error: '', balance: null, dust: null,
        get connected() { return !!this.address; },
        get wallet() {
            if (!this.address) { return null; }
            if (MOCK) { return {id: 'demo', name: 'Demo account', address: this.address, send: async () => 'demo'}; }
            const w = fw();
            return w ? {id: 'site', name: this.walletName || 'Solana wallet', address: this.address, send: (tx) => sendWithSiteWallet(w, tx, api.send, api.rpc)} : null;
        },
        get isFace() { const w = fw(); return !!(w && /email|account/i.test(String(w.walletName || ''))); },
        short(a) { return shortAddr(a || this.address); },

        init() {
            if (MOCK) { this.address = DEMO_ADDRESS; this.walletName = 'Demo account'; this.refresh(); return; }
            const sync = () => {
                const w = fw();
                const a = w && w.address ? String(w.address) : '';
                if (a === this.address) { return; }
                this.address = a; this.walletName = (w && w.walletName) || '';
                this.holdings = null; this.balance = null; this.dust = null;
                if (a) { this.refresh(); }
                window.dispatchEvent(new CustomEvent('sol-wallet', {detail: {address: a}}));
            };
            window.addEventListener('sol-wallet-change', sync);
            sync();
        },
        /** the site's picker (W1); resolves once connected and signed in, rejects when the picker is closed */
        async connect() {
            this.error = '';
            if (MOCK) { return; }
            const w = fw();
            if (!w) { this.error = 'The Solana wallet did not load. Reload the page.'; return; }
            try { await w.connect(); } catch (e) { if (!/closed|cancel|reject/i.test(String(e && e.message))) { this.error = String((e && e.message) || e); } }
        },
        async disconnect() { const w = fw(); if (w) { await w.disconnect(); } },
        async refresh() {
            if (!this.address) { return; }
            this.loading = true;
            try {
                const h = await api.wallet(this.address);
                if (h.address === this.address || MOCK) { this.holdings = h; this.balance = h.balance; this.dust = h.dust; }
            } catch (e) { this.error = e.message; } finally { this.loading = false; }
            window.dispatchEvent(new CustomEvent('sol-holdings'));
        },
        copy(text) { try { navigator.clipboard.writeText(text || this.address); } catch (e) { /* on screen */ } },
    };
}

// ------------------------------------------------------------------------------------------------ shared bits

const common = {
    price, kindLabel: (k) => KIND_LABEL[k] || k, short: shortAddr, explorerTx, explorerAddr,
    art(x) {
        // Flobits: the square template art; Flobots / Collectibles: the rendered PNG of their Flow id; else (Flovatars,
        // packs, anything new) the server's art endpoint (Flovatar no-background SVG, or the metadata image)
        const a = typeof x === 'string' ? {asset: x} : (x || {});
        const host = BOOT.artHost || '';
        if (a.kind === 'flobit' && a.templateId) { return host + '/api/image/template/' + encodeURIComponent(a.templateId); }
        if ((a.kind === 'flobot' || a.kind === 'collectible') && a.flowId) { return host + '/api/image/r/' + a.kind + '/' + encodeURIComponent(a.flowId) + '/full.png'; }
        return api.artUrl(a.asset);
    },
    artFallback(ev, asset) { const img = ev.target; if (img.dataset.fb) { img.style.visibility = 'hidden'; return; } img.dataset.fb = '1'; img.src = api.artUrl(asset); },
    itemUrl(asset) { return '/market/item/' + asset + (MOCK ? '?mock=1' : ''); },
    /** the item's page on the Solana site (SOLANA_SITE_DATA), '' when those pages are off */
    itemPage(x) {
        const path = {flovatar: 'flovatars', flobit: 'components', flobot: 'flobots'}[x && x.kind];
        return BOOT.itemPages && path && x.flowId ? '/' + path + '/' + x.flowId : '';
    },
    venueLabel(v) { return v === 'flovatar' ? 'Listed on Flovatar' : (v === 'tensor' ? 'Listed on Tensor' : 'Listed on Solana'); },
    tensorUrl(asset) { return BOOT.tensor ? BOOT.tensor + asset : ''; },
    meUrl(asset) { return BOOT.magicEden ? BOOT.magicEden + asset : ''; },
};

// ------------------------------------------------------------------------------------------------ grid

function solMarket() {
    return {
        ...common,
        cfg: null, listings: [], floor: {}, loading: true, error: '', kind: QUERY.get('kind') || 'all', currency: QUERY.get('currency') || 'all', q: '', sort: 'price', updatedAt: 0,
        get sol() { return window.Alpine.store('sol'); },
        get kinds() {
            const counts = {};
            for (const l of this.listings) { counts[l.kind] = (counts[l.kind] || 0) + 1; }
            return Object.keys(KIND_LABEL).filter((k) => counts[k]).map((k) => ({id: k, label: KIND_LABEL[k], count: counts[k]}));
        },
        get shown() {
            const q = this.q.trim().toLowerCase();
            let out = this.listings.filter((l) => !l.expired
                && (this.kind === 'all' || l.kind === this.kind)
                && (this.currency === 'all' || (this.currency === 'sol' ? !l.currency : !!l.currency))
                && (!q || (l.name + ' ' + Object.values(l.attributes || {}).join(' ')).toLowerCase().includes(q)));
            const cmpPrice = (a, b) => (a.currency ? 1 : 0) - (b.currency ? 1 : 0) || (BigInt(a.amount) < BigInt(b.amount) ? -1 : BigInt(a.amount) > BigInt(b.amount) ? 1 : 0);
            out = out.slice().sort(this.sort === 'price-desc' ? (a, b) => cmpPrice(b, a) : this.sort === 'name' ? (a, b) => a.name.localeCompare(b.name, undefined, {numeric: true}) : cmpPrice);
            return out;
        },
        floorOf(kind, cur) { const f = this.floor[kind]; return f && f[cur] ? formatAmount(BigInt(f[cur]), cur === 'dust' ? DUST_DECIMALS : SOL_DECIMALS, true) : '—'; },
        async init() {
            try { this.cfg = await loadConfig(); await this.load(); } catch (e) { this.error = e.message; } finally { this.loading = false; }
            window.addEventListener('sol-holdings', () => this.load());
        },
        async load(fresh) {
            const r = await api.listings(fresh);
            this.listings = r.listings || [];
            this.floor = r.floor || {};
            if (MOCK) { this.floor = demoFloor(this.listings); }
            this.updatedAt = r.updatedAt || 0;
        },
        isMine(l) { return this.sol.address && l.owner === this.sol.address; },
    };
}
function demoFloor(listings) {
    const f = {};
    for (const l of listings) {
        const c = l.currency ? 'dust' : 'sol';
        f[l.kind] = f[l.kind] || {};
        if (!f[l.kind][c] || BigInt(l.amount) < BigInt(f[l.kind][c])) { f[l.kind][c] = l.amount; }
    }
    return f;
}

// ------------------------------------------------------------------------------------------------ item

function solMarketItem() {
    return {
        ...common,
        asset: BOOT.asset, cfg: null, item: null, loading: true, error: '',
        busy: false, stage: '', txError: '', okText: '', lastSig: '',
        form: {amount: '', currency: 'dust'}, editing: false,
        get sol() { return window.Alpine.store('sol'); },
        get listing() { return this.item && this.item.listing; },
        get mine() { return !!(this.sol.address && this.item && this.item.holder === this.sol.address); },
        get trading() { return BOOT.trading !== false; },
        get quote() { return this.listing ? T.quote(BigInt(this.listing.amount), this.item.royaltyBps || 0) : null; },
        get formAmount() { return parseAmount(this.form.amount, this.form.currency === 'dust' ? DUST_DECIMALS : SOL_DECIMALS); },
        get formQuote() { return this.formAmount ? T.quote(this.formAmount, (this.item && this.item.royaltyBps) || 0) : null; },
        get formCurrency() { return this.form.currency === 'dust' ? (this.cfg && this.cfg.dust.mint) || BOOT.dustMint : null; },
        /** what the buyer must hold: total in the listing currency (+ SOL for the network fee and new token accounts) */
        get canAfford() {
            if (!this.quote || this.sol.balance === null) { return null; }
            if (this.listing.currency) { return this.sol.dust !== null && BigInt(this.sol.dust) >= this.quote.total; }
            return BigInt(this.sol.balance) >= this.quote.total + 10_000_000n;
        },
        async init() {
            try { this.cfg = await loadConfig(); await this.load(); } catch (e) { this.error = e.status === 404 ? 'This item is not in a Flovatar collection on Solana.' : e.message; } finally { this.loading = false; }
        },
        async load() { this.item = await api.item(this.asset); },
        collectionOf() { return this.item.collection; },
        creators() { return this.item.creators || []; },
        startEdit() {
            const l = this.listing;
            this.form = {amount: formatAmount(BigInt(l.amount), l.currency ? DUST_DECIMALS : SOL_DECIMALS), currency: l.currency ? 'dust' : 'sol'};
            this.editing = true;
        },
        async list() {
            const amount = this.formAmount;
            if (!amount) { this.txError = 'Type a price (up to ' + (this.form.currency === 'dust' ? 8 : 9) + ' decimals).'; return; }
            await this.run(async () => {
                if (MOCK) { return api.apply({kind: 'list', asset: this.asset, amount: amount.toString(), currency: this.form.currency === 'dust' ? 'DUST' : null}); }
                const owner = this.sol.address;
                const ix = T.listCore({owner, asset: this.asset, collection: this.collectionOf(), amount, currency: this.formCurrency, makerBroker: this.cfg.treasury});
                return {signature: await signSendConfirm(this.sol.wallet, marketTx(owner, ix, await blockhash()), (s) => { this.stage = s; })};
            }, 'Listed for ' + price(amount, this.formCurrency) + '. It shows here and on Tensor.');
        },
        async saveEdit() {
            const amount = this.formAmount;
            if (!amount) { this.txError = 'Type a price.'; return; }
            await this.run(async () => {
                if (MOCK) { return api.apply({kind: 'edit', asset: this.asset, amount: amount.toString(), currency: this.form.currency === 'dust' ? 'DUST' : null}); }
                const owner = this.sol.address;
                // keep the broker of the listing (a Tensor-made listing keeps Tensor's), our treasury for ours
                const ix = T.edit({owner, asset: this.asset, amount, currency: this.formCurrency, makerBroker: this.listing.makerBroker || this.cfg.treasury});
                return {signature: await signSendConfirm(this.sol.wallet, marketTx(owner, ix, await blockhash()), (s) => { this.stage = s; })};
            }, 'New price: ' + price(amount, this.formCurrency) + '.');
            this.editing = false;
        },
        async delist() {
            await this.run(async () => {
                if (MOCK) { return api.apply({kind: 'delist', asset: this.asset}); }
                const owner = this.sol.address;
                const ix = T.delistCore({owner, asset: this.asset, collection: this.collectionOf(), rentDestination: this.listing.rentPayer || owner});
                return {signature: await signSendConfirm(this.sol.wallet, marketTx(owner, ix, await blockhash()), (s) => { this.stage = s; })};
            }, 'Delisted. The item is back in your account.');
        },
        async buy() {
            const l = this.listing;
            await this.run(async () => {
                if (MOCK) { return api.apply({kind: 'buy', asset: this.asset}); }
                const payer = this.sol.address;
                const fresh = await api.item(this.asset); // the price may have changed since the page loaded
                if (!fresh.listing || fresh.listing.amount !== l.amount || fresh.listing.currency !== l.currency) { this.item = fresh; throw new Error('The listing changed. Check the new price and buy again.'); }
                const ix = T.buy({payer, listing: {...l, asset: this.asset, amount: BigInt(l.amount)}, collection: this.collectionOf(), creators: this.creators(),
                    royaltyBps: this.item.royaltyBps || 0, takerBroker: this.cfg.treasury, currencyTokenProgram: this.cfg.dust.tokenProgram});
                return {signature: await signSendConfirm(this.sol.wallet, marketTx(payer, ix, await blockhash()), (s) => { this.stage = s; })};
            }, 'Bought! ' + (this.item ? this.item.name : 'The item') + ' is in your account.');
        },
        async run(fn, ok) {
            if (this.busy) { return; }
            if (!this.sol.connected) { this.sol.connect(); return; }
            this.busy = true; this.txError = ''; this.okText = ''; this.stage = '';
            try {
                const r = await fn();
                this.stage = 'reading';
                await sleep(MOCK ? 0 : 700);
                await this.load();
                this.lastSig = (r && r.signature && r.signature !== 'demo') ? r.signature : '';
                this.okText = ok;
                this.sol.refresh();
            } catch (e) {
                this.txError = e.message || String(e);
            } finally { this.busy = false; this.stage = ''; }
        },
        stageText(s) { return stageText(s, this.sol.wallet); },
    };
}

// ------------------------------------------------------------------------------------------------ me / activity

function solMarketMe() {
    return {
        ...common,
        get sol() { return window.Alpine.store('sol'); },
        get items() { return (this.sol.holdings && this.sol.holdings.items) || []; },
        get listings() { return (this.sol.holdings && this.sol.holdings.listings) || []; },
    };
}

function solMarketActivity() {
    return {
        ...common,
        events: [], loading: true, error: '',
        async init() { try { this.events = (await api.activity()).events || []; } catch (e) { this.error = e.message; } finally { this.loading = false; } },
        typeLabel(t) { return {list: 'Listed', delist: 'Delisted', buy: 'Sold', edit: 'Price changed'}[t] || t; },
        when(t) { if (!t) { return ''; } const d = Math.max(0, Math.floor(Date.now() / 1000) - t); return d < 90 ? 'just now' : d < 5400 ? Math.round(d / 60) + ' min ago' : d < 129600 ? Math.round(d / 3600) + ' h ago' : Math.round(d / 86400) + ' d ago'; },
    };
}

// ------------------------------------------------------------------------------------------------ Get ĐUST (Jupiter)

/**
 * Jupiter Plugin (https://plugin.jup.ag/plugin-v1.js), output locked to ĐUST (formProps.fixedMint), no referral fee.
 * Wallet passthrough: the site wallet (window.FlovatarWallet, any kind) behind a minimal wallet-adapter shim whose
 * signTransaction goes through it (the Plugin's swaps are sent by Jupiter's /execute, so signing is enough). Jupiter has
 * no devnet: on devnet the page explains and shows the mint only.
 */
export function sitePassthrough(address, w) {
    const publicKey = new PublicKey(address);
    const sign = async (tx) => {
        const bytes = await w.signTransaction(tx);
        return VersionedTransaction.deserialize(bytes instanceof Uint8Array ? bytes : new Uint8Array(bytes));
    };
    return {
        publicKey, connected: true, connecting: false, disconnecting: false, autoConnect: false,
        wallet: {adapter: {name: 'Flovatar Solana wallet', icon: '/favicon-32x32.png', url: window.location.origin, publicKey, connected: true, readyState: 'Installed', supportedTransactionVersions: new Set(['legacy', 0])}, readyState: 'Installed'},
        wallets: [], select() {}, connect: async () => {}, disconnect: async () => {},
        signTransaction: sign,
        signAllTransactions: async (txs) => { const out = []; for (const t of txs) { out.push(await sign(t)); } return out; },
        sendTransaction: async () => { throw new Error('send through Jupiter'); },
        signMessage: async () => { throw new Error('not supported'); },
    };
}

function solGetDust() {
    return {
        ...common,
        mint: BOOT.dustMint, jupiter: !!BOOT.jupiter, ready: false, error: '',
        get sol() { return window.Alpine.store('sol'); },
        init() {
            if (!this.jupiter) { return; }
            const s = document.createElement('script');
            s.src = 'https://plugin.jup.ag/plugin-v1.js';
            s.async = true;
            s.onload = () => this.mount();
            s.onerror = () => { this.error = 'The Jupiter swap could not load. Swap SOL to ĐUST inside Phantom, Solflare or Backpack with the mint below.'; };
            document.head.appendChild(s);
            window.addEventListener('sol-wallet', () => this.sync());
        },
        mount() {
            if (!window.Jupiter) { return; }
            const passthrough = true;
            window.Jupiter.init({
                displayMode: 'integrated', integratedTargetId: 'jupiter-swap',
                formProps: {fixedMint: this.mint, initialOutputMint: this.mint, initialInputMint: 'So11111111111111111111111111111111111111112', swapMode: 'ExactInOrOut'},
                enableWalletPassthrough: passthrough,
                branding: {name: 'Flovatar · Get ĐUST', logoUri: '/favicon-32x32.png'},
                onSuccess: () => { this.sol.refresh(); },
            });
            this.ready = true;
            this.sync();
        },
        sync() {
            if (!this.ready || !window.Jupiter || !this.sol.address || !window.FlovatarWallet) { return; }
            try { window.Jupiter.syncProps({passthroughWalletContextState: sitePassthrough(this.sol.address, window.FlovatarWallet)}); } catch (e) { /* plugin older/newer API */ }
        },
    };
}

// registered on the site's Alpine (app.js starts it after this deferred script ran: layout stack 'head-scripts')
document.addEventListener('alpine:init', () => {
    const Alpine = window.Alpine;
    Alpine.store('sol', walletStore());
    Alpine.data('solMarket', solMarket);
    Alpine.data('solMarketItem', solMarketItem);
    Alpine.data('solMarketMe', solMarketMe);
    Alpine.data('solMarketActivity', solMarketActivity);
    Alpine.data('solGetDust', solGetDust);
});
document.addEventListener('alpine:initialized', () => { window.Alpine.store('sol').init(); });
window.__solMarket = {api, T, MOCK, marketTx};
