/**
 * Wallet of the Solana host (docs/SOLANA-SITE.md §Wallet): built to public/js/sol-wallet.js, loaded by the layout on the
 * Solana host only (before app.js, so the Alpine component exists when Alpine starts).
 *
 *   window.FlovatarWallet   one API for every page of the Solana host:
 *       connect(id?, {signIn = true})  no id: opens the picker and resolves once the user is connected (rejects when the
 *                                      picker is closed). Connecting also signs in (SIWS, free signature) unless
 *                                      signIn: false.
 *       disconnect()                   wallet + server session
 *       address / signedIn / walletName
 *       signIn()                       SIWS again (e.g. after the user refused the first signature)
 *       signMessage(stringOrBytes)     -> Uint8Array(64)
 *       signTransaction(tx)            -> signed wire bytes (nothing sent)
 *       signAndSend(tx)                wallet signs, the site's server relay (/sol/api/send) broadcasts, the page polls
 *                                      /sol/api/rpc until confirmed (never a public RPC from the browser)
 *                                      -> signature (base58)
 *       wallets()                      picker entries; on('change', cb) -> unsubscribe; snapshot(); ready (a promise:
 *                                      the wallet / session of an earlier visit has been picked up)
 *     and the window event `sol-wallet-change` (detail = snapshot) on every change.
 *   Alpine `solWallet`        the navigation button, account menu and picker (partials/v2/sol-wallet.blade.php).
 *   FCL guard                 on this host `fcl.authenticate()` (buttons of pages shared with the Flow site) opens the
 *                             Solana picker with a note instead of a Flow wallet. Not on the Portal page
 *                             (window.SOL_WALLET.fclGuard = false), which connects a real Flow wallet.
 *
 * ?mock=1 (never on mainnet): the email entry uses a demo Solana account that signs with a throwaway key made in this
 * browser (WebCrypto Ed25519), so the whole email -> SIWS -> session path runs without Privy. QA of the extension path:
 * tests/e2e/sol-wallet-qa-wallet.js registers a Wallet Standard test wallet (see docs/SOLANA-SITE.md §Wallet QA).
 */
import {
    KNOWN_WALLETS, createStandardRegistry, standardAdapter, injectedAdapter, accountAdapter, createWallet, friendlyError,
    shortAddress, isSolanaAddress, b58encode,
} from './core.mjs';
import {createRelayRpc, createNoSendRpc} from './rpc.mjs';
import {createAuthApi} from './api.mjs';
import {accountErrorMessage, reportAccountError, isEmail, createDemoAccount, sharedAccountProvider} from '../sol-account/account.mjs';
import {createProxyRpc, readBalances, formatSol, formatUnits} from './balances.mjs';
import {fundingAction, suggestLamports, privyAmount, faucetText, isNoSolText, walletAppHint} from './fund.mjs';

const BOOT = window.SOL_WALLET || {};
const QUERY = new URLSearchParams(window.location.search);
const MOCK = QUERY.has('mock') && QUERY.get('mock') !== '0' && !/^mainnet/.test(String(BOOT.cluster || ''));
const storage = (() => { try { return window.localStorage; } catch (e) { return null; } })();

// ------------------------------------------------------------------------------------------------ adapters
let refresh = () => {};
const registry = createStandardRegistry(window, () => refresh());
const standardCache = new Map();
const injectedCache = new Map();
let account = null;

async function web3Tx(wire) {
    const {VersionedTransaction} = await import(/* webpackChunkName: "sol-web3" */ '@solana/web3.js');
    return VersionedTransaction.deserialize(wire);
}

/** demo Solana account of ?mock=1: createDemoAccount + a throwaway Ed25519 key of this browser (sessionStorage). */
async function demoSigner() {
    const KEY = 'flovatar.sol-wallet.demo-key';
    const subtle = window.crypto && window.crypto.subtle;
    if (!subtle) { throw new Error('This browser has no WebCrypto: the demo account cannot sign.'); }
    let pair = null;
    try {
        const saved = JSON.parse(window.sessionStorage.getItem(KEY) || 'null');
        if (saved) {
            pair = {privateKey: await subtle.importKey('jwk', saved.priv, {name: 'Ed25519'}, true, ['sign']), publicKey: await subtle.importKey('jwk', saved.pub, {name: 'Ed25519'}, true, ['verify'])};
        }
    } catch (e) { pair = null; }
    if (!pair) {
        pair = await subtle.generateKey({name: 'Ed25519'}, true, ['sign', 'verify']);
        try { window.sessionStorage.setItem(KEY, JSON.stringify({priv: await subtle.exportKey('jwk', pair.privateKey), pub: await subtle.exportKey('jwk', pair.publicKey)})); } catch (e) { /* memory only */ }
    }
    const address = b58encode(new Uint8Array(await subtle.exportKey('raw', pair.publicKey)));
    return {address, sign: async (bytes) => new Uint8Array(await subtle.sign({name: 'Ed25519'}, pair.privateKey, bytes))};
}

function accountLoader() {
    if (!MOCK) { return (url) => import(/* webpackIgnore: true */ url); }
    return async () => ({
        createPrivyProvider: () => {
            let signer = null;
            const ready = demoSigner().then((s) => { signer = s; return s; });
            const ss = (() => { try { return window.sessionStorage; } catch (e) { return null; } })();
            const make = (address) => createDemoAccount({address, speed: Number(QUERY.get('speed')) || 1, storage: ss});
            let demo = null;
            const get = async () => { if (!demo) { demo = make((await ready).address); } return demo; };
            return {
                async init() { await get(); return true; },
                async restore() { return (await get()).restore(); },
                async sendCode(email) { return (await get()).sendCode(email); },
                async verifyCode(code) { return (await get()).verifyCode(code); },
                async ensureWallet() { return (await get()).ensureWallet(); },
                session: () => (demo ? demo.session() : null),
                async signMessage(bytes) { await ready; return signer.sign(bytes); },
                async signTransaction() { throw new Error('The demo account never signs transactions.'); },
                async logout() { return (await get()).logout(); },
            };
        },
    });
}

const accountBoot = MOCK ? {appId: 'demo', chunk: 'demo', loginMethods: ['email']} : (BOOT.privy && BOOT.privy.appId && BOOT.privy.chunk ? BOOT.privy : null);
// (the real account is shared with the page when it has a user of its own for it: the Portal's step 1)
if (accountBoot) { account = accountAdapter(accountBoot, BOOT.cluster || 'devnet', accountLoader(), MOCK ? undefined : sharedAccountProvider); }

function adapters() {
    const out = [];
    const seen = new Set();
    for (const w of registry.list()) {
        if (!standardCache.has(w)) { standardCache.set(w, standardAdapter(w, BOOT.cluster)); }
        const a = standardCache.get(w);
        if (!seen.has(a.id)) { seen.add(a.id); out.push(a); }
    }
    for (const def of KNOWN_WALLETS) {
        if (seen.has(def.id)) { continue; }
        const p = def.injected(window);
        if (!p) { continue; }
        if (!injectedCache.has(def.id)) { injectedCache.set(def.id, injectedAdapter(def, p, web3Tx)); }
        seen.add(def.id);
        out.push(injectedCache.get(def.id));
    }
    if (account) { out.push(account); }
    return out;
}

/** Picker entries: the known wallets first (installed or with an install link), then other standard wallets. */
function choices() {
    const list = adapters();
    const mobile = /Android|iPhone|iPad|iPod/i.test(navigator.userAgent || '');
    const out = KNOWN_WALLETS.map((def) => {
        const a = list.find((x) => x.id === def.id);
        return {id: def.id, name: def.name, icon: a ? a.icon : null, available: !!a, site: def.site,
            deeplink: !a && mobile && def.deeplink ? def.deeplink(window.location.href, window.location.origin) : null};
    });
    for (const a of list) {
        if (a.kind === 'account' || out.some((c) => c.id === a.id)) { continue; }
        out.push({id: a.id, name: a.name, icon: a.icon, available: true, site: null, deeplink: null});
    }
    // detected wallets first, then the install / open-in-app links (stable order inside each group)
    return out.filter((c) => c.available).concat(out.filter((c) => !c.available));
}

// ------------------------------------------------------------------------------------------------ the wallet
// transactions go out through the site's server relay only (never a public RPC from the browser: rate limits there gave
// false "Too many requests" for transactions that had landed); no relay on this page = sending is refused
const rpc = BOOT.relay && BOOT.relay.send && BOOT.relay.rpc ? createRelayRpc(BOOT.relay) : createNoSendRpc();
const core = createWallet({adapters, api: createAuthApi(BOOT.api || '/api/v2/auth'), rpc, host: window.location.host, origin: window.location.origin, chainId: BOOT.chainId || 'devnet', storage});

// resolves once the navigation has picked up the wallet / session of an earlier visit (pages that have an account
// of their own wait for it before they compare: resources/js/portal/site-wallet.mjs)
let markReady = () => {};
const ready = new Promise((resolve) => { markReady = resolve; });

let pickerWaiters = [];
const settlePicker = (ok, value) => { const w = pickerWaiters; pickerWaiters = []; w.forEach((p) => (ok ? p.resolve(value) : p.reject(value))); };

function publish(snap) {
    window.solUser = snap.address ? {addr: snap.address, signedIn: snap.signedIn} : null;
    try { window.dispatchEvent(new CustomEvent('sol-wallet-change', {detail: snap})); } catch (e) { /* old browser */ }
}
core.on('change', publish);

const FlovatarWallet = {
    chain: 'solana',
    cluster: BOOT.cluster || 'devnet',
    get address() { return core.address; },
    get signedIn() { return core.signedIn; },
    get walletName() { return core.walletName; },
    snapshot: () => core.snapshot(),
    ready,
    wallets: () => choices(),
    on: (ev, cb) => core.on(ev, cb),
    /** connect(id?) — without an id the picker opens and this resolves when the user is connected. */
    connect(id, opts = {}) {
        if (id) { return core.connect(id, opts); }
        if (core.address && (core.signedIn || opts.signIn === false)) { return Promise.resolve(core.address); }
        return new Promise((resolve, reject) => {
            pickerWaiters.push({resolve, reject});
            window.dispatchEvent(new CustomEvent('sol-wallet-open', {detail: {notice: opts.notice || ''}}));
        });
    },
    signIn: () => core.signIn(),
    disconnect: () => core.disconnect(),
    signMessage: (m) => core.signMessage(m),
    signTransaction: (tx) => core.signTransaction(tx),
    signAndSend: (tx, opts) => core.signAndSend(tx, opts),
    explorerTx(sig) { return (BOOT.explorer || 'https://explorer.solana.com') + '/tx/' + sig + clusterQuery(); },
    explorerAddress(a) { return (BOOT.explorer || 'https://explorer.solana.com') + '/address/' + a + clusterQuery(); },
    /**
     * Opens the "Add SOL" dialog of the account menu (Privy card / Apple Pay on mainnet, free test SOL on devnet, else
     * the address + wallet-app guidance). opts: {needed (lamports the pending action needs), lamports (exact suggestion),
     * reason (one line shown on top)}.
     */
    addSol(opts = {}) { window.dispatchEvent(new CustomEvent('sol-fund-open', {detail: opts})); },
    /** SOL + ĐUST (+ other tokens) of an address through the site's /sol/rpc proxy: ./balances.mjs readBalances. */
    balances(address = core.address, {withOthers = true} = {}) {
        const rpc = KIT.rpc ? createProxyRpc(KIT.rpc) : null;
        if (!rpc || !address) { return Promise.reject(new Error('No wallet or no RPC proxy on this page.')); }
        return readBalances(rpc, address, KIT.tokens || [], {withOthers});
    },
    kit: BOOT.kit || null,
    /** The email account (Privy) can show its private key in Privy's own export screen (never to this page). */
    get canExport() { return !!account && core.walletId === account.id && !MOCK; },
    async exportKey() {
        if (!FlovatarWallet.canExport) { throw new Error('Only the email account can export its key here: an extension wallet exports from its own settings.'); }
        const p = await account.load();
        if (!p || typeof p.exportKey !== 'function') { throw new Error('Key export is not available right now.'); }
        return p.exportKey();
    },
    _core: core,
};
function clusterQuery() {
    const c = String(BOOT.cluster || 'devnet');
    if (/^mainnet/.test(c)) { return ''; }
    if (c === 'localnet') { return '?cluster=custom&customUrl=' + encodeURIComponent(BOOT.rpc || 'http://127.0.0.1:8899'); }
    return '?cluster=' + c;
}
window.FlovatarWallet = FlovatarWallet;

// ------------------------------------------------------------------------------------------------ navigation component
const KIT = BOOT.kit || {funding: {mode: 'off'}, tokens: []};
let readRpc = null;
const proxyRpc = () => { if (!readRpc && KIT.rpc) { readRpc = createProxyRpc(KIT.rpc); } return readRpc; };

function solWallet() {
    return {
        snap: core.snapshot(),
        pickerOpen: false, menu: false, notice: '', error: '', busy: '', copied: false,
        list: [],
        email: {can: !!account, stage: '', address: '', code: '', sent: ''},
        bal: {loading: false, at: 0, address: '', sol: '', dust: [], error: ''},
        fund: {open: false, action: 'off', lamports: 0, balance: null, busy: '', error: '', note: '', reason: ''},
        MOCK,
        short: shortAddress,
        init() {
            core.on('change', (s) => { const was = this.snap.address; this.snap = s; if (s.address !== was) { this.bal = {loading: false, at: 0, address: '', sol: '', dust: [], error: ''}; } });
            refresh = () => { if (this.pickerOpen) { this.list = choices(); } };
            window.addEventListener('sol-wallet-open', (e) => this.open((e.detail && e.detail.notice) || ''));
            window.addEventListener('sol-fund-open', (e) => this.openFund(e.detail || {}));
            window.addEventListener('sol-wallet-balances-stale', () => { this.bal.at = 0; });
            this.list = choices();
            core.restore().then((s) => { this.snap = s; publish(s); markReady(s); }, () => markReady(core.snapshot()));
            // ?signup=1 (the Flow site's "Sign up" buttons with SOLANA_POINTERS): open the sign-in panel (email + Face ID)
            if (QUERY.get('signup') === '1') {
                try { const u = new URL(window.location.href); u.searchParams.delete('signup'); history.replaceState(null, '', u.pathname + u.search + u.hash); } catch (e) { /* keep the URL */ }
                this.$nextTick(() => { if (!this.snap.address) { this.open('Sign up with your email. Face ID is optional, no wallet needed.'); } });
            }
            // (not on the Portal page: its step 3 has its own "First, add SOL" panel)
            if (KIT.funding && KIT.funding.mode !== 'off' && BOOT.addSolHints !== false && !document.querySelector('[x-data="portal"]')) { watchNoSol(); }
        },
        get explorer() { return this.snap.address ? FlovatarWallet.explorerAddress(this.snap.address) : '#'; },
        get shortAddr() { return this.snap.address ? this.snap.address.slice(0, 4) + '\u2026' + this.snap.address.slice(-4) : ''; },
        get solText() { return this.bal.sol === '' ? '' : formatSol(this.bal.sol); },
        toggleMenu() { this.menu = !this.menu; if (this.menu) { this.loadBalances(); } },
        escape() {
            if (this.fund.open) { this.fundClose(); return; }
            if (this.pickerOpen) { this.close(); return; }
            if (this.menu) {
                this.menu = false;
                const opener = this.$root.querySelector('.v2-solw__avatar');
                if (opener && this.$root.querySelector('.v2-solw__acct').contains(document.activeElement)) { opener.focus(); }
            }
        },
        /** SOL + ĐUST of the connected wallet through the /sol/rpc proxy (cached 20 s; `force` after a send). */
        async loadBalances(force = false) {
            const address = this.snap.address;
            const rpc = proxyRpc();
            if (!address || !rpc || this.bal.loading) { return; }
            if (!force && this.bal.address === address && Date.now() - this.bal.at < 20000) { return; }
            this.bal.loading = true;
            try {
                const out = await readBalances(rpc, address, KIT.tokens || [], {withOthers: false});
                if (this.snap.address !== address) { return; }
                this.bal = {loading: false, at: Date.now(), address, error: '', sol: out.sol,
                    dust: out.dust.map((t) => ({mint: t.mint, label: t.label, text: formatUnits(t.amount, t.decimals, {maxFrac: 2})}))};
            } catch (e) {
                this.bal.error = 'Balances could not be read right now.';
                this.bal.at = Date.now() - 15000; // retry soon
            } finally {
                this.bal.loading = false;
            }
        },

        // ---- Add SOL (docs/SOLANA-SITE.md §Add SOL; ./fund.mjs)
        get fundAmountText() { return formatSol(this.fund.lamports, {maxFrac: 4}); },
        get fundBalanceText() { return this.fund.balance === null ? '' : formatSol(this.fund.balance); },
        get walletAppHint() { return walletAppHint(this.snap.wallet && this.snap.wallet.name); },
        async openFund(opts = {}) {
            this.menu = false;
            if (!this.snap.address) { this.open('Connect your wallet first, then add SOL to it.'); return; }
            const action = fundingAction(KIT.funding.mode, this.snap.wallet && this.snap.wallet.kind);
            const cap = action === 'faucet' ? KIT.funding.capLamports : null;
            this.fund = {open: true, action, balance: null, busy: '', error: '', note: '', reason: String(opts.reason || ''),
                lamports: Number(opts.lamports) > 0 ? Math.min(Number(opts.lamports), cap || Infinity) : suggestLamports({needed: opts.needed, cap})};
            setTimeout(() => {
                const panel = this.$root.querySelector('.v2-solw__fund');
                const b = panel && ([...panel.querySelectorAll('.v2-solw__fund-go')].find((el) => el.offsetParent !== null) || panel.querySelector('.v2-solw__close'));
                if (b) { b.focus(); }
            }, 120);
            const rpc = proxyRpc();
            if (rpc) {
                try {
                    const r = await rpc.call('getBalance', [this.snap.address, {commitment: 'confirmed'}]);
                    this.fund.balance = Number((r && r.value) || 0);
                    if (opts.needed) { this.fund.lamports = suggestLamports({needed: opts.needed, balance: this.fund.balance, cap}); }
                } catch (e) { /* the balance line stays hidden */ }
            }
        },
        fundClose() { if (this.fund.open) { this.fund.open = false; this.bal.at = 0; } },
        async waitForSol(before, tries = 12) {
            const rpc = proxyRpc();
            for (let i = 0; rpc && i < tries; i++) {
                await new Promise((r) => setTimeout(r, 1500));
                try {
                    const r = await rpc.call('getBalance', [this.snap.address, {commitment: 'confirmed'}]);
                    const now = Number((r && r.value) || 0);
                    if (now > before) { this.fund.balance = now; return now; }
                } catch (e) { /* keep polling */ }
            }
            return null;
        },
        async getTestSol() {
            if (this.fund.busy || !KIT.funding.faucet) { return; }
            this.fund.error = ''; this.fund.note = '';
            this.fund.busy = 'Asking for free test SOL\u2026';
            const before = this.fund.balance || 0;
            try {
                const res = await fetch(KIT.funding.faucet, {method: 'POST', credentials: 'same-origin', headers: {'Content-Type': 'application/json', 'Accept': 'application/json'},
                    body: JSON.stringify({address: this.snap.address, lamports: this.fund.lamports})});
                let data = null;
                try { data = await res.json(); } catch (e) { data = null; }
                if (!res.ok || !data || !data.ok) { this.fund.error = faucetText((data && data.error) || String(res.status), {retryAfter: data && data.retryAfter}); return; }
                if (!data.lamports) { this.fund.note = 'This wallet already holds 1 SOL or more: the free test SOL is for emptier wallets.'; return; }
                this.fund.busy = 'Test SOL sent. Waiting for it to arrive\u2026';
                const now = await this.waitForSol(before);
                this.fund.note = now !== null ? 'Added ' + formatSol(data.lamports) + ' test SOL. You now have ' + formatSol(now) + ' SOL.'
                    : 'The test SOL is on its way (' + formatSol(data.lamports) + ' SOL). It can take a few seconds to show.';
                window.dispatchEvent(new CustomEvent('sol-wallet-balances-stale'));
            } catch (e) {
                this.fund.error = faucetText(e);
            } finally {
                this.fund.busy = '';
            }
        },
        async buySol() {
            if (this.fund.busy || !account) { return; }
            this.fund.error = ''; this.fund.note = '';
            this.fund.busy = 'Opening the payment window\u2026';
            const before = this.fund.balance || 0;
            try {
                const p = await account.load();
                if (!p || typeof p.fundWallet !== 'function') { throw new Error('Funding is not available for this account.'); }
                await p.fundWallet({address: this.snap.address, amount: privyAmount(this.fund.lamports)});
                this.fund.busy = 'Checking your balance\u2026';
                const now = await this.waitForSol(before, 4);
                this.fund.note = now !== null ? 'SOL arrived. You now have ' + formatSol(now) + ' SOL.' : 'A purchase can take a few minutes to arrive. Your balance updates in the account menu.';
                window.dispatchEvent(new CustomEvent('sol-wallet-balances-stale'));
            } catch (e) {
                this.fund.error = e && e.load ? 'The payment window could not load. Try again, or send SOL to your address.' : 'The payment window was closed. Try again, or send SOL to your address.';
            } finally {
                this.fund.busy = '';
            }
        },
        open(notice = '') {
            this.error = '';
            this.notice = notice;
            this.menu = false;
            this.list = choices();
            this.pickerOpen = true;
            if (this.email.can) { account.load().catch(() => {}); }
            this.$nextTick(() => {
                const panel = this.$root.querySelector('.v2-solw__panel');
                const first = panel && [...panel.querySelectorAll('input, .v2-solw__wallet')].find((el) => el.offsetParent !== null);
                if (first) { first.focus(); }
            });
        },
        close() {
            if (!this.pickerOpen) { return; }
            this.pickerOpen = false;
            this.busy = '';
            this.error = '';
            if (core.address && core.signedIn) { settlePicker(true, core.address); } else { settlePicker(false, new Error('The wallet picker was closed.')); }
        },
        done() { this.pickerOpen = false; this.busy = ''; settlePicker(true, core.address); },
        async choose(id) {
            this.error = '';
            this.busy = 'Approve the connection in your wallet…';
            try {
                await core.connect(id, {signIn: false});
                this.busy = 'Sign the message in your wallet (free, no transaction)…';
                await core.signIn();
                this.done();
            } catch (e) {
                this.error = friendlyError(e);
                this.busy = '';
            }
        },
        // the Solana account (email code; Privy embedded wallet)
        fail(stage, e) { reportAccountError(stage, e); return accountErrorMessage(e, e && e.load ? 'load' : stage); },
        async emailSend() {
            const address = String(this.email.address || '').trim();
            if (!isEmail(address)) { this.error = 'Type your email address.'; return; }
            this.error = '';
            this.busy = 'Sending the code…';
            try { await account.sendCode(address); this.email.sent = address; this.email.code = ''; this.email.stage = 'code'; } catch (e) { this.error = this.fail('email', e); }
            this.busy = '';
        },
        emailBack() { this.email.stage = ''; this.email.code = ''; this.error = ''; },
        async emailVerify() {
            const code = String(this.email.code || '').replace(/\D/g, '');
            if (code.length !== 6) { this.error = 'Type the 6 digits from the email.'; return; }
            this.error = '';
            this.busy = 'Checking…';
            try { await account.verifyCode(code); } catch (e) { this.error = this.fail('code', e); this.busy = ''; return; }
            this.busy = 'Opening your Solana account…';
            try {
                await core.connect(account.id, {signIn: false});
                this.busy = 'Signing you in…';
                await core.signIn();
                this.email.stage = '';
                this.email.code = '';
                this.done();
            } catch (e) {
                this.error = this.fail('wallet', e);
                this.busy = '';
            }
        },
        async verify() {
            this.error = '';
            this.busy = 'Sign the message in your wallet (free, no transaction)…';
            try {
                if (!core.walletId) { this.menu = false; this.open('Connect the wallet you signed in with to verify it again.'); return; }
                await core.signIn();
            } catch (e) { this.error = friendlyError(e); }
            this.busy = '';
        },
        async disconnect() { this.menu = false; await core.disconnect(); },
        copy() {
            if (navigator.clipboard && this.snap.address) {
                navigator.clipboard.writeText(this.snap.address).then(() => { this.copied = true; setTimeout(() => { this.copied = false; }, 1500); }).catch(() => {});
            }
        },
    };
}

// ------------------------------------------------------------------------------------------------ "not enough SOL" → Add SOL
/**
 * Every page of the host that tells the user "Not enough SOL…" (asteroid builder, builders, FUB refill, market, …) gets
 * an "Add SOL" button right after that message, which opens the account menu's Add SOL dialog. One observer here, so
 * the pages' own transaction code stays untouched. The button goes away with the message.
 */
const HINT = 'sol-addsol-hint';
function scanNoSol() {
    const root = document.body;
    if (!root) { return; }
    // drop hints whose message is gone / hidden / changed
    root.querySelectorAll('.' + HINT).forEach((b) => {
        const prev = b.previousElementSibling;
        if (!prev || !isNoSolText(prev.textContent) || prev.offsetParent === null) { b.remove(); }
    });
    const walker = document.createTreeWalker(root, NodeFilter.SHOW_TEXT, {
        acceptNode: (n) => (n.nodeValue && n.nodeValue.length > 8 && isNoSolText(n.nodeValue) ? NodeFilter.FILTER_ACCEPT : NodeFilter.FILTER_SKIP),
    });
    const hosts = new Set();
    for (let n = walker.nextNode(); n; n = walker.nextNode()) {
        const el = n.parentElement && n.parentElement.closest('p, li, div, span, small, strong, em');
        if (!el || el.closest('.v2-solw, script, style, template, [data-no-addsol]') || el.offsetParent === null) { continue; }
        hosts.add(el);
    }
    hosts.forEach((el) => {
        const next = el.nextElementSibling;
        if (next && next.classList.contains(HINT)) { return; }
        const b = document.createElement('button');
        b.type = 'button';
        b.className = HINT;
        b.setAttribute('data-sol-add-sol', '');
        b.textContent = 'Add SOL';
        b.addEventListener('click', (e) => { e.preventDefault(); e.stopPropagation(); FlovatarWallet.addSol({reason: String(el.textContent || '').trim().slice(0, 200)}); });
        el.insertAdjacentElement('afterend', b);
    });
}
let noSolWatching = false;
function watchNoSol() {
    if (noSolWatching || typeof MutationObserver === 'undefined') { return; }
    noSolWatching = true;
    let timer = null;
    const later = () => { if (!timer) { timer = setTimeout(() => { timer = null; try { scanNoSol(); } catch (e) { /* never break the page */ } }, 600); } };
    new MutationObserver((list) => {
        // ignore our own insertions
        const own = (m) => m.type === 'childList' && (m.addedNodes.length + m.removedNodes.length) > 0
            && [...m.addedNodes, ...m.removedNodes].every((x) => x.classList && x.classList.contains(HINT));
        if (list.every(own)) { return; }
        later();
    }).observe(document.body, {childList: true, subtree: true, characterData: true, attributes: true, attributeFilter: ['style', 'class', 'hidden']});
    later();
}

// ------------------------------------------------------------------------------------------------ boot
const FCL_NOTE = 'You are on Flovatar Solana: connect a Solana wallet' + (account ? ' or sign in with your email' : '') + '. Flow wallets work on the Flow site.';
function guardFcl() {
    // (off on the Portal page, window.SOL_WALLET.fclGuard = false: its step 2 connects a real Flow wallet)
    if (BOOT.fclGuard === false) { return; }
    const real = window.fcl;
    if (!real || real.__solGuard) { return; }
    const open = () => FlovatarWallet.connect(undefined, {notice: FCL_NOTE}).catch(() => null);
    const swapped = {authenticate: open, logIn: open, signUp: open, reauthenticate: open};
    try {
        window.fcl = new Proxy(real, {get: (t, k) => (k === '__solGuard' ? true : (Object.prototype.hasOwnProperty.call(swapped, k) ? swapped[k] : t[k]))});
    } catch (e) { /* leave FCL as it is */ }
}

document.addEventListener('alpine:init', () => {
    window.Alpine.data('solWallet', solWallet);
    guardFcl();
});

export {isSolanaAddress};
