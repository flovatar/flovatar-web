/**
 * The Portal: one-way Flow -> Solana migration page (resources/views/portal.blade.php, docs/PORTAL.md).
 *
 * Loaded BEFORE app.js on the portal page only. It registers one Alpine component (`portal`) and uses what app.js
 * already provides: Alpine, FCL configured for this site's Flow network (window.fcl: Flow Wallet + Dapper discovery) and
 * the site's wallet readers (window.getCollectionsFlovatar / getCollectionsComponent, with their big-wallet fallback).
 *
 * Four steps:
 *  1 destination  the holder's Solana account. Default: "Create your Solana account with email" = a Privy embedded
 *                 wallet (email + 6-digit code typed here, then the account exists; Face ID / passkey only as an optional
 *                 extra, sol-account/account.mjs; resources/portal-privy, loaded only when used).
 *                 Second choice, grouped under "I already have a Solana wallet": Phantom / Solflare / Backpack, with
 *                 the optional other destination address. The account pays the Solana costs and receives the items;
 *  2 travellers   connect the Flow wallet, pick up to 20 Flovatars / loose Flobits;
 *  3 cross        (a) "Pay X SOL": ONE SOL transfer to the portal relayer (quote -> deposit -> fund), then
 *                 (b) "Send through the portal": ONE Flow transaction, the exact Cadence the service publishes;
 *  4 arrival      the service creates the items on Solana; the page follows the job and shows cost + refund.
 *
 * `?mock=1` = demo: the service is replaced by ./mock.mjs and nothing is ever signed or sent.
 */
import {
    MAX_ITEMS, isSolanaAddress, solanaAddressProblem, isTxId, shortAddr, fmtFlow, fmtSol, solShortfall, flovatarCard, flobitCard,
    sortCards, planCrossing, normalizeJob, jobProgress, explorerUrl, explorerTxUrl, mergeHistory, STATE_LABEL, txErrorMessage,
    solErrorMessage, quoteErrorMessage, kindOf, isLocked, isEmail, faucetErrorMessage, SOL_TX_MARGIN,
    voucherKind, flobotCard, collectibleCard, packCard, kindCount, KIND_LABEL, solNeedBreakdown, toUnits, toUFix64,
} from './core.mjs';
import {createMockApi, createMockPrivy, mockTxId, DEMO_FLOW_ADDRESS, DEMO_SOLANA_ADDRESS, DEMO_FLOVATARS, DEMO_FLOBITS, DEMO_HOLDINGS} from './mock.mjs';
import {buildDeposit, signAndSend, toBase64} from './solana';
import {createScene} from './scene.js';
import {accountErrorMessage, reportAccountError, parseLoginMethods, devicePasskeyCapable, shouldOfferPasskey, passkeyOfferSkipped, skipPasskeyOffer, sharedAccountProvider} from '../sol-account/account.mjs';
import {siteWalletAction, siteWalletToConnect, siteWalletToRelease, siteWalletMismatch} from './site-wallet.mjs';
import {
    fclSettings, prefixedStorage, accountProofOf, proofValid, nonceUsable, needsNewProof, proofErrorMessage, claimErrorMessage,
    rehearsalQuoteError, rehearsalDust, REHEARSAL_STATE_LABEL,
} from './rehearsal.mjs';

const BOOT = window.PORTAL || {};
const QUERY = new URLSearchParams(window.location.search);
const MOCK = QUERY.has('mock') && QUERY.get('mock') !== '0';
// devnet rehearsal (App\Support\PortalMode, ./rehearsal.mjs): proof of ownership on Flow mainnet, copies on Solana devnet
const REHEARSAL = BOOT.mode === 'rehearsal';
const SPEED = Number(QUERY.get('speed')) || 1;
const STORE_KEY = MOCK ? (REHEARSAL ? 'flovatar.portal.demo.rehearsal.v1' : 'flovatar.portal.demo.v2') : (REHEARSAL ? 'flovatar.portal.rehearsal.v1' : 'flovatar.portal.v2');
// travellers drawn around the ring: fewer on phones, where the portal is a small bar pinned to the top
const WIDE = window.matchMedia ? window.matchMedia('(min-width: 1024px)') : {matches: true};
const JOB_ID = /^[A-Za-z0-9_-]{8,128}$/;
// The Solana account (Privy): public App ID + the URL of its own script, both from the site configuration. Without them
// (or without the built script) the page offers the Solana wallets only.
const PRIVY = BOOT.privy && BOOT.privy.appId && BOOT.privy.chunk ? BOOT.privy : null;
// PORTAL_PRIVY_LOGIN_METHODS (email for now): handed to Privy; this page renders no social buttons
const LOGIN_METHODS = parseLoginMethods(PRIVY ? PRIVY.loginMethods : 'email');

const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

function storage() {
    try { return window.localStorage; } catch (e) { return null; }
}
function readStore() {
    try { return JSON.parse(storage().getItem(STORE_KEY) || '{}') || {}; } catch (e) { return {}; }
}
function writeStore(patch) {
    try { storage().setItem(STORE_KEY, JSON.stringify({...readStore(), ...patch})); } catch (e) { /* private mode */ }
}

/** The portal service (nginx: /portal-api/ -> the service). Every failure is an Error with .status (0 = unreachable). */
function createApi(base) {
    const call = async (path, body, timeout) => {
        const ctl = typeof AbortController === 'function' ? new AbortController() : null;
        const timer = ctl ? setTimeout(() => ctl.abort(), timeout || 20000) : null;
        let res;
        try {
            res = await fetch(base + path, {
                method: body === undefined ? 'GET' : 'POST',
                credentials: 'same-origin', signal: ctl ? ctl.signal : undefined,
                headers: {Accept: 'application/json', ...(body === undefined ? {} : {'Content-Type': 'application/json'})},
                body: body === undefined ? undefined : JSON.stringify(body),
            });
        } catch (e) {
            const err = new Error('The portal service cannot be reached.');
            err.status = 0;
            throw err;
        } finally {
            if (timer) { clearTimeout(timer); }
        }
        let data = null;
        try { data = JSON.parse(await res.text()); } catch (e) { data = null; }
        if (!res.ok || data === null || (data && typeof data.error === 'string' && path !== '/rpc')) {
            const err = new Error((data && (data.error || data.message)) || 'The portal service answered ' + res.status + '.');
            err.status = res.status;
            err.fromService = !!(data && (data.error || data.message));
            throw err;
        }
        return data;
    };
    return {
        isMock: false,
        config: () => call('/config'),
        // portal v2: Flobots, collectibles, sealed packs and an ĐUST amount ride along (absent = v1 body);
        // rehearsal: + the proof token of POST /proof
        quote: ({flowAddress, solanaAddress, flovatarIds, flobitIds, flobotIds, collectibleIds, packIds, dustAmount, proof}) => call('/quote', {
            flowAddress, solanaAddress, flovatarIds, flobitIds,
            ...(flobotIds ? {flobotIds, collectibleIds, packIds} : {}), ...(dustAmount ? {dustAmount} : {}), ...(proof ? {proof} : {}),
        }),
        // rehearsal: account-proof nonce (single use) -> the wallet signs it -> POST /proof -> token; POST /claim replaces /lock
        proofNonce: () => call('/proof/nonce'),
        proof: (data) => call('/proof', data, 30000),
        claim: ({job, proof}) => call('/claim', {job, proof}, 60000),
        holdings: (flow) => call('/holdings/' + encodeURIComponent(flow)),
        rpc: ({method, params}) => call('/rpc', {jsonrpc: '2.0', id: 1, method, params: params || []}),
        // the service waits for the deposit to confirm on Solana (up to about a minute) before it answers
        fund: ({job, signature}) => call('/fund', {job, signature}, 90000),
        lock: ({txId}) => call('/lock', {txId}),
        // devnet only: test SOL for an account that cannot pay its quote yet
        faucet: ({address, job}) => call('/faucet', {address, job}, 45000),
        // a Solana account's signed deposit (Privy), broadcast by the service
        send: ({transaction}) => call('/send', {transaction}, 45000),
        job: (id) => call('/job/' + encodeURIComponent(id)),
        history: ({flow, solana}) => call('/history?' + (flow ? 'flow=' + encodeURIComponent(flow) : 'solana=' + encodeURIComponent(solana))),
    };
}

// Solana wallets. Connecting only shares the address; the single thing a wallet is ever asked to sign is the SOL
// payment of step 3 (./solana.js).
const SOL_WALLETS = [
    {id: 'phantom', name: 'Phantom', site: 'https://phantom.com/download', deeplink: (url, ref) => 'https://phantom.app/ul/browse/' + encodeURIComponent(url) + '?ref=' + encodeURIComponent(ref),
        provider: () => (window.phantom && window.phantom.solana && window.phantom.solana.isPhantom ? window.phantom.solana : null)},
    {id: 'solflare', name: 'Solflare', site: 'https://solflare.com/download', deeplink: (url, ref) => 'https://solflare.com/ul/v1/browse/' + encodeURIComponent(url) + '?ref=' + encodeURIComponent(ref),
        provider: () => (window.solflare && window.solflare.isSolflare ? window.solflare : null)},
    {id: 'backpack', name: 'Backpack', site: 'https://backpack.app/download', deeplink: null,
        provider: () => (window.backpack ? (window.backpack.solana || window.backpack) : null)},
];
const walletDef = (id) => SOL_WALLETS.find((w) => w.id === id) || null;

async function solanaAddressOf(def, silent) {
    const provider = def.provider();
    if (!provider) { throw new Error('missing'); }
    const res = await (silent ? provider.connect({onlyIfTrusted: true}) : provider.connect());
    const key = (res && res.publicKey) || provider.publicKey;
    const address = key && key.toString ? key.toString() : String(key || '');
    if (!isSolanaAddress(address)) { throw new Error('The wallet did not return a Solana address.'); }
    return address;
}

// The Solana account provider (./mock.mjs in the demo, else the Privy script). It is loaded on first use and kept
// outside the Alpine data (a reactive proxy around the SDK object would only get in its way).
let faceProvider = null;
let faceLoading = null;
function loadFace(cluster) {
    if (faceProvider) { return Promise.resolve(faceProvider); }
    if (!faceLoading) {
        faceLoading = (async () => {
            let provider;
            if (MOCK) {
                provider = createMockPrivy({storage: storage(), speed: SPEED, passkeyFails: QUERY.has('nopasskey')});
                await provider.init();
            } else {
                if (!PRIVY) { throw new Error('Solana account sign-in is not set up for this site'); }
                // ONE provider per page: under the site's navigation (Solana host) its wallet button uses the same
                // account, and whoever asks first creates it (sol-account sharedAccountProvider)
                const cfg = {appId: PRIVY.appId, clientId: PRIVY.clientId || '', cluster, loginMethods: LOGIN_METHODS};
                provider = await sharedAccountProvider(cfg, async () => {
                    // a plain browser import of the separately built script: webpack must leave it alone
                    const mod = await import(/* webpackIgnore: true */ PRIVY.chunk);
                    const made = mod.createPrivyProvider(cfg);
                    await made.init();
                    return made;
                });
            }
            faceProvider = provider;
            return provider;
        })();
        faceLoading.catch(() => { faceLoading = null; });
    }
    return faceLoading;
}
/** An error of loadFace itself (script or SDK did not come up), as opposed to an error of a sign-in step. */
async function faceReady(cluster) {
    try { return await loadFace(cluster); } catch (e) { const err = new Error('The sign-in script did not load'); err.load = true; err.cause = e; throw err; }
}
/** Friendly sentence + short technical detail; the full error goes to the console with a [privy] prefix. */
const faceMessage = (e, stage) => { const st = e && e.load ? 'load' : stage; reportAccountError(st, e); return accountErrorMessage(e, st); };

const NO_TX = () => ({id: '', status: 'idle', error: '', detail: ''});
const NO_ITEMS = () => ({loading: false, loaded: false, error: '', flovatars: [], flobits: [], flobots: [], collectibles: [], packs: [], dust: '', dustEpoch: null, more: 'idle', counts: null});
const NO_PICKS = () => ({flovatars: [], flobits: [], flobots: [], collectibles: [], packs: [], dust: ''});
const NO_PAY = () => ({status: 'idle', job: '', reference: '', relayer: '', lamports: 0, signature: '', error: '', balance: null, short: 0});

function portal() {
    return {
        mock: MOCK,
        rehearsal: REHEARSAL,
        network: BOOT.network || 'testnet',
        step: 1,
        ready: false,
        touch: false,
        wide: WIDE.matches,

        // service
        api: null,
        config: null,
        apiState: 'loading', // loading | ok | down
        apiError: '',

        // 1 destination: the Solana account pays and receives (a wallet may name another receiving address)
        wallets: SOL_WALLETS.map((w) => ({id: w.id, name: w.name, site: w.site, installed: false, busy: false, deeplink: ''})),
        sol: {payer: '', wallet: '', other: '', useOther: false, otherError: '', error: '', email: ''},
        // the Solana account (Privy). stage: idle (= the email screen) | code | wallet | restoring | stuck
        // passkey: this device has a platform authenticator (Face ID / Touch ID / Windows Hello); offer: the optional
        // "Add Face ID" card after an email sign-in
        face: {on: MOCK || !!PRIVY, stage: 'idle', busy: false, signing: false, fresh: false, email: '', sent: '', code: '', error: '', note: '', exporting: false, sdk: '',
            passkey: false, offer: false, offerBusy: false, offerError: '', offerDone: false},
        facePasskeyCheck: null,
        walletsOpen: false,
        // the site's navigation wallet (Solana host, window.FlovatarWallet): what it shows, for the note of step 1
        site: {address: '', wallet: ''},
        siteWatched: false,
        adopting: false,
        // "Add SOL" of step 3 (a new Solana account is empty)
        add: {busy: false, error: '', note: ''},
        copied: false,

        // 2 travellers
        flow: {addr: '', wallet: '', busy: false, error: '', balance: null},
        // rehearsal: the signed proof of ownership. state: idle | needed | signing | checking | ok | error
        // token = POST /proof answer {proof, flowAddress, expiresAt, allowed}
        proof: {state: 'idle', token: null, error: ''},
        nonce: null,          // prefetched GET /proof/nonce answer (the wallet popup must not wait for it)
        nonceGiven: '',       // the nonce handed to the wallet by the account-proof resolver (not yet sent to /proof)
        nonceLoading: null,
        nonceTimer: null,
        items: NO_ITEMS(),
        picked: NO_PICKS(),
        tab: 'flovatars',
        limitHint: false,
        loadToken: 0,
        restore: null, // picks of a paid, not yet sent crossing (after a reload)

        // 3 cross: (a) pay, (b) send
        agree: false,
        showCode: false,
        pay: NO_PAY(),   // idle | quoting | ready | wallet | confirming | paid | error
        quoteToken: 0,
        tx: NO_TX(),     // idle | wallet | pending | error

        // 4 arrival
        crossing: null, // {job, txId, flow, sol, payer, travellers, flovatarIds, flobitIds, lamports, signature, paid, created}
        job: null,
        jobNote: '',
        pollTimer: null,
        lockDone: false,
        seen: {},

        history: [],
        historyState: 'idle', // idle | loading | ok | down
        historyToken: 0,

        scene: null,

        // ------------------------------------------------------------------ start

        async start() {
            this.api = MOCK
                ? createMockApi({storage: storage(), speed: SPEED, rehearsal: REHEARSAL, fail: QUERY.get('fail') === '1', broke: QUERY.get('broke') === '1', unpaid: QUERY.get('unpaid') === '1', nofaucet: QUERY.get('nofaucet') === '1'})
                : createApi(BOOT.apiBase || '/portal-api');
            if (REHEARSAL) { this.startRehearsal(); }
            this.touch = !!(window.matchMedia && window.matchMedia('(pointer: coarse)').matches);
            this.facePasskeyCheck = devicePasskeyCapable({mock: MOCK, query: QUERY}).then((v) => { this.face.passkey = v; return v; });
            this.bootScene();
            this.holdPageEnd();
            this.$watch('phase', (p) => this.scene.setPhase(p));
            // travellers leaving the gate for the core: the porthole answers each one (WebGL scene only)
            let waiting = 0, inside = 0;
            this.$watch('orbiters', (list) => {
                const w = list.filter((o) => o.state === 'wait').length, n = list.filter((o) => o.state === 'in').length;
                if (n > inside && waiting > 0 && this.scene.swallow) { this.scene.swallow(n - inside); }
                waiting = w;
                inside = n;
            });
            if (WIDE.addEventListener) { WIDE.addEventListener('change', () => { this.wide = WIDE.matches; }); }
            this.detectWallets();
            // wallets inject themselves a little after load
            [400, 1200, 2500].forEach((ms) => setTimeout(() => this.detectWallets(), ms));

            const saved = readStore();
            // a wallet used here before (or this page opened inside a wallet app): show the wallets straight away
            this.walletsOpen = !!(saved.sol && saved.sol.wallet && saved.sol.wallet !== 'privy');
            setTimeout(() => { if (this.touch && this.anyWallet && !this.sol.payer) { this.walletsOpen = true; } }, 1300);
            if (saved.sol && saved.sol.other && isSolanaAddress(saved.sol.other)) {
                this.sol.other = saved.sol.other;
                this.sol.useOther = !!saved.sol.useOther;
            }
            this.loadConfig();
            this.watchFlowUser();
            this.watchSiteWallet(this.reconnectSolana(saved.sol));
            if (MOCK && saved.demoFlow) { this.useDemoWallet(); }

            const linked = String(QUERY.get('job') || QUERY.get('tx') || '');
            const c = saved.crossing;
            if (linked && (isTxId(linked.toLowerCase()) || JOB_ID.test(linked))) {
                this.openCrossing(linked, c && (c.job === linked || c.txId === linked) ? c : null);
            } else if (c && c.job && !c.closed) {
                this.resume(c);
            }
            this.ready = true;
            this.loadHistory();
        },

        async loadConfig() {
            this.apiState = this.config ? 'ok' : 'loading';
            try {
                const cfg = await this.api.config();
                // rehearsal: no Flow transaction, so no txCode (the service proves ownership instead)
                if (!cfg || !cfg.flow || (!REHEARSAL && !cfg.flow.txCode)) { throw new Error('The portal service sent an incomplete answer.'); }
                const svcNet = cfg.flow.network;
                if (!MOCK && REHEARSAL && svcNet && svcNet !== 'rehearsal' && svcNet !== 'mainnet') {
                    throw new Error('The portal service runs on Flow ' + svcNet + ', this rehearsal on Flow mainnet.');
                }
                if (!MOCK && !REHEARSAL && svcNet && svcNet !== this.network) {
                    throw new Error('The portal service runs on Flow ' + svcNet + ', this site on Flow ' + this.network + '.');
                }
                this.config = cfg;
                this.apiState = 'ok';
                this.apiError = '';
                if (this.step === 3 && this.pay.status === 'error' && !this.pay.job) { this.requestQuote(); }
            } catch (e) {
                this.apiState = 'down';
                this.apiError = e && e.message ? e.message : 'The portal service cannot be reached.';
                // keep knocking: the door opens by itself when the service is back
                setTimeout(() => { if (!this.config) { this.loadConfig(); } }, 20000);
            }
        },

        get cluster() { return (this.config && this.config.solana && this.config.solana.cluster) || 'devnet'; },
        get isTestSol() { return !/^mainnet/.test(this.cluster); },

        get expiryHours() { return (this.config && this.config.payment && Number(this.config.payment.expiryHours)) || 24; },

        /** Read-only Solana RPC: the service's proxy, or the cluster's public endpoint when the proxy is switched off. */
        async rpc(method, params) {
            let res;
            if (this.mock || !this.config || !this.config.solana || this.config.solana.rpcProxy !== false) {
                res = await this.api.rpc({method, params});
            } else {
                const url = /^mainnet/.test(this.cluster) ? 'https://api.mainnet-beta.solana.com' : 'https://api.' + this.cluster + '.solana.com';
                res = await (await fetch(url, {method: 'POST', headers: {'Content-Type': 'application/json'}, body: JSON.stringify({jsonrpc: '2.0', id: 1, method, params: params || []})})).json();
            }
            if (!res || res.error) { throw new Error((res && res.error && res.error.message) || 'Solana did not answer.'); }
            return res.result;
        },

        // ------------------------------------------------------------------ step 1: destination

        detectWallets() {
            const here = window.location.href;
            SOL_WALLETS.forEach((w, i) => {
                let found = false;
                try { found = !!w.provider(); } catch (e) { found = false; }
                this.wallets[i].installed = found;
                this.wallets[i].deeplink = !found && this.touch && w.deeplink ? w.deeplink(here, window.location.origin) : '';
            });
        },

        get anyWallet() { return this.wallets.some((w) => w.installed); },

        async connectSolana(id) {
            const def = walletDef(id);
            const view = this.wallets.find((w) => w.id === id);
            this.sol.error = '';
            if (!view.installed) {
                this.sol.error = view.name + ' is not installed in this browser. Install it, then reload this page.';
                return;
            }
            view.busy = true;
            try {
                this.setPayer(await solanaAddressOf(def, false), id);
                this.followAccount(def);
            } catch (e) {
                this.sol.error = /reject|cancel|denied|closed/i.test(String(e && e.message)) || (e && e.code === 4001)
                    ? 'You closed ' + view.name + '. Try again when you are ready.'
                    : view.name + ' did not share an address. Unlock it and try again.';
            } finally {
                view.busy = false;
            }
        },

        useDemoSolana() {
            this.setPayer(DEMO_SOLANA_ADDRESS, 'demo');
        },

        // ---- the Solana account (Privy embedded wallet): email -> 6-digit code typed here -> Solana account. Done.
        //      Face ID / passkey is optional: sign-in link for holders who added one, and an "Add Face ID" card after an
        //      email sign-in (sol-account/account.mjs decides when).

        get isFace() { return this.sol.wallet === 'privy'; },
        /** The cluster the account signs for: the service's, or the site's network while the service is unreachable. */
        get faceCluster() { return this.config ? this.cluster : (this.network === 'mainnet' ? 'mainnet-beta' : 'devnet'); },

        /** Start loading the sign-in script as soon as the holder shows interest (hover / focus / first tap). */
        faceWarm() {
            if (!this.face.on || this.face.sdk === 'ready' || this.face.sdk === 'loading') { return; }
            this.face.sdk = 'loading';
            loadFace(this.faceCluster).then(() => { this.face.sdk = 'ready'; }, () => { this.face.sdk = 'failed'; });
        },

        /** Back to the first screen (email). */
        faceStart() {
            this.face.error = '';
            this.face.code = '';
            this.face.stage = 'idle';
            this.faceWarm();
            this.$nextTick(() => this.$refs.faceEmail && this.$refs.faceEmail.focus());
        },
        faceBack() {
            if (this.face.busy) { return; }
            this.faceStart();
        },

        async faceSendCode() {
            if (this.face.busy) { return; }
            const email = String(this.face.email || '').trim();
            if (!isEmail(email)) { this.face.error = 'Type your email address.'; return; }
            this.face.busy = true;
            this.face.error = '';
            try {
                const provider = await faceReady(this.faceCluster);
                await provider.sendCode(email);
                this.face.sent = email;
                this.face.code = '';
                this.face.stage = 'code';
                this.$nextTick(() => this.$refs.faceCode && this.$refs.faceCode.focus());
            } catch (e) {
                this.face.error = faceMessage(e, 'email');
            } finally {
                this.face.busy = false;
            }
        },

        async faceVerify() {
            if (this.face.busy) { return; }
            const code = String(this.face.code || '').replace(/\D/g, '');
            if (code.length !== 6) { this.face.error = 'Type the 6 digits from the email.'; return; }
            this.face.busy = true;
            this.face.error = '';
            let session = null;
            try {
                const provider = await faceReady(this.faceCluster);
                session = await provider.verifyCode(code);
                this.sol.email = (session && session.email) || this.face.sent;
            } catch (e) {
                this.face.error = faceMessage(e, 'code');
                this.face.busy = false;
                return;
            }
            this.face.busy = false;
            this.face.fresh = !(session && session.address);
            await this.faceFinish(false, 'email');
        },

        /** Returning holder who added Face ID / a passkey: "Sign in with Face ID / passkey". Straight from the click. */
        async faceSignIn() {
            if (this.face.busy || !this.face.passkey) { return; }
            this.face.busy = true;
            this.face.signing = true;
            this.face.error = '';
            try {
                const provider = await faceReady(this.faceCluster);
                const session = await provider.signInWithPasskey();
                this.sol.email = (session && session.email) || '';
            } catch (e) {
                this.face.error = faceMessage(e, 'signin');
                return;
            } finally {
                this.face.busy = false;
                this.face.signing = false;
            }
            await this.faceFinish(false, 'passkey');
        },

        /** Signed in: open (or create) the Solana account and make it the destination. `method` = how they signed in. */
        async faceFinish(restoring, method) {
            this.face.stage = restoring ? 'restoring' : 'wallet';
            this.face.error = '';
            try {
                const provider = await faceReady(this.faceCluster);
                const address = await provider.ensureWallet();
                if (!isSolanaAddress(address)) { throw new Error('ensureWallet returned no Solana address'); }
                const session = provider.session();
                this.sol.email = (session && session.email) || this.sol.email;
                this.sol.useOther = false;
                this.setPayer(address, 'privy');
                this.face.stage = 'idle';
                this.face.code = '';
                this.faceOfferPasskey(method, session);
                return true;
            } catch (e) {
                this.face.stage = 'stuck';
                this.face.error = faceMessage(e, 'wallet');
                return false;
            }
        },

        /** The optional "Add Face ID" card: email sign-ins only, capable device, no passkey yet, not skipped here. */
        async faceOfferPasskey(method, session) {
            const capable = await this.facePasskeyCheck;
            this.face.offer = shouldOfferPasskey({method, passkeys: session ? session.passkeys : 0, capable, skipped: passkeyOfferSkipped()});
            this.face.offerError = '';
            this.face.offerDone = false;
        },
        /** "Add Face ID": links a passkey. Called straight from the click. A failure never signs the holder out. */
        async faceSave() {
            if (this.face.offerBusy) { return; }
            this.face.offerBusy = true;
            this.face.offerError = '';
            try {
                const provider = await faceReady(this.faceCluster);
                await provider.savePasskey();
                this.face.offer = false;
                this.face.offerDone = true;
            } catch (e) {
                this.face.offerError = faceMessage(e, 'passkey');
            } finally {
                this.face.offerBusy = false;
            }
        },
        faceSkipPasskey() {
            skipPasskeyOffer();
            this.face.offer = false;
            this.face.offerError = '';
        },

        /** After a reload: Privy keeps its own session; pick it up without asking anything. `advance` = go on to step 2. */
        async faceRestore(advance = true) {
            if (!this.face.on) { return; }
            this.face.stage = 'restoring';
            try {
                const provider = await faceReady(this.faceCluster);
                const session = await provider.restore();
                if (!session) {
                    this.face.stage = 'idle';
                    if (!this.sol.payer) { writeStore({sol: null}); }
                    return;
                }
                this.sol.email = session.email || '';
                // (an email confirmed on an earlier visit without an account yet simply gets its account now)
                if (await this.faceFinish(true, 'restore') && advance) { this.afterReconnect(); }
            } catch (e) {
                this.face.stage = 'idle';
                this.face.error = e && e.load ? faceMessage(e, 'load') : 'We could not reopen your Solana account. Sign in again.';
            }
        },

        /** Leave the Solana account on this device (also the way out of a half-finished sign-up). */
        async faceSignOut() {
            try { const provider = await loadFace(this.faceCluster); await provider.logout(); } catch (e) { /* best effort */ }
            this.face = {...this.face, stage: 'idle', busy: false, signing: false, fresh: false, code: '', error: '', note: '', offer: false, offerDone: false, offerError: ''};
            this.sol.email = '';
        },

        /** Privy's own export screen: the holder copies the key into Phantom. The key never passes through this page. */
        async exportAccount() {
            if (this.face.exporting) { return; }
            this.face.exporting = true;
            this.face.note = '';
            try {
                const provider = await faceReady(this.faceCluster);
                const res = await provider.exportKey();
                if (res && res.demo) { this.face.note = 'Demo: here a secure window shows your secret key. In Phantom, choose Add account, then Import private key, and paste it.'; }
            } catch (e) {
                this.face.note = 'The export window could not open. Try again in a moment.';
            } finally {
                this.face.exporting = false;
            }
        },

        async copyAddress(text) {
            const value = String(text || this.sol.payer || '');
            try {
                await navigator.clipboard.writeText(value);
            } catch (e) {
                const el = document.createElement('textarea');
                el.value = value;
                el.setAttribute('readonly', '');
                el.style.position = 'fixed';
                el.style.opacity = '0';
                document.body.appendChild(el);
                el.select();
                try { document.execCommand('copy'); } catch (err) { /* the address is on screen */ }
                el.remove();
            }
            this.copied = true;
            setTimeout(() => { this.copied = false; }, 1800);
        },

        setPayer(address, wallet) {
            const changed = address !== this.sol.payer;
            this.sol.payer = address;
            this.sol.wallet = wallet;
            this.sol.error = '';
            writeStore({sol: {wallet, payer: address, other: this.sol.other, useOther: this.sol.useOther}});
            if (changed && !this.locked) { this.resetPay(); }
            this.loadHistory();
            this.syncSiteWallet();
        },

        // ---- next to the site's navigation wallet (Solana host). The rules live in ./site-wallet.mjs.

        /** The navigation's wallet and this page's account follow each other. `own` = this page's own reconnect. */
        async watchSiteWallet(own) {
            const fw = window.FlovatarWallet;
            if (!fw || typeof fw.on !== 'function' || typeof fw.snapshot !== 'function' || MOCK) { return; }
            // both sides first pick up what they had on an earlier visit (never wait for ever)
            const settled = (p) => Promise.race([Promise.resolve(p).catch(() => null), sleep(4000)]);
            await Promise.all([settled(fw.ready), settled(own)]);
            let last = null;
            const react = (snap) => {
                this.site = {address: (snap && snap.address) || '', wallet: (snap && snap.wallet && snap.wallet.id) || ''};
                const action = siteWalletAction({snap, last, payer: this.sol.payer, wallet: this.sol.wallet, locked: this.locked,
                    busy: this.adopting || this.face.busy || this.face.stage !== 'idle'});
                last = snap;
                if (action.do === 'adopt') { this.adoptSiteWallet(action.wallet); }
                if (action.do === 'release') { this.disconnectSolana(); }
            };
            fw.on('change', react);
            this.siteWatched = true;
            react(fw.snapshot());
            this.syncSiteWallet();
        },
        /** Signed in from the navigation: the same account is offered as the destination (the holder confirms it). */
        async adoptSiteWallet(wallet) {
            if (this.sol.payer || this.locked || this.adopting) { return; }
            this.adopting = true;
            try {
                if (wallet === 'privy') {
                    await this.faceRestore(false);
                } else {
                    const def = walletDef(wallet);
                    if (def && def.provider()) {
                        // silent: the wallet already trusts this site (the navigation just connected it)
                        this.setPayer(await solanaAddressOf(def, true), def.id);
                        this.followAccount(def);
                    }
                }
            } catch (e) { /* the holder chooses in step 1 */ } finally {
                this.adopting = false;
            }
        },
        /** This page has an account and the navigation shows nobody: it connects the same one (no signature). */
        syncSiteWallet() {
            const fw = window.FlovatarWallet;
            if (!this.siteWatched || !fw) { return; }
            const id = siteWalletToConnect({snap: fw.snapshot(), payer: this.sol.payer, wallet: this.sol.wallet, mock: MOCK});
            if (id) { Promise.resolve().then(() => fw.connect(id, {signIn: false, silent: true})).catch(() => { /* the navigation keeps what it shows */ }); }
        },
        /** Signed in to the site with another account than this crossing uses: the address the navigation shows. */
        get siteOther() { return siteWalletMismatch({snap: this.site, payer: this.sol.payer, mock: MOCK}); },

        /** After a reload: the wallet shares its address again without a prompt when the site is already trusted. */
        async reconnectSolana(saved) {
            if (!saved || !saved.wallet) { return; }
            if (saved.wallet === 'privy') { await this.faceRestore(); return; }
            if (saved.wallet === 'demo') { if (MOCK) { this.setPayer(DEMO_SOLANA_ADDRESS, 'demo'); this.afterReconnect(); } return; }
            for (const ms of [0, 500, 1500]) {
                if (ms) { await sleep(ms); }
                if (this.sol.payer) { return; }
                const def = walletDef(saved.wallet);
                if (!def || !def.provider()) { continue; }
                try {
                    this.setPayer(await solanaAddressOf(def, true), def.id);
                    this.followAccount(def);
                    this.afterReconnect();
                } catch (e) { /* not trusted any more: the holder connects again in step 1 */ }
                return;
            }
        },
        /** The holder switches account inside the wallet: follow it, unless a payment is already under way. */
        followAccount(def) {
            const provider = def.provider();
            if (!provider || typeof provider.on !== 'function' || provider.__portalFollowed) { return; }
            try {
                provider.__portalFollowed = true;
                provider.on('accountChanged', (key) => {
                    if (this.sol.wallet !== def.id || this.locked) { return; }
                    const address = key && key.toString ? key.toString() : '';
                    if (isSolanaAddress(address)) { this.setPayer(address, def.id); } else { this.disconnectSolana(); }
                });
            } catch (e) { /* optional */ }
        },
        afterReconnect() {
            if (this.step === 1 && !this.locked) { this.step = 2; }
        },

        disconnectSolana() {
            if (this.locked) { return; }
            // the navigation shows the same account: it lets go of it too (./site-wallet.mjs, rule 4)
            const fw = window.FlovatarWallet;
            const alsoSite = !!(this.siteWatched && fw && siteWalletToRelease({snap: fw.snapshot(), payer: this.sol.payer, mock: MOCK}));
            if (this.isFace) { this.faceSignOut(); }
            const def = walletDef(this.sol.wallet);
            try { const p = def && def.provider(); if (p && p.disconnect) { p.disconnect(); } } catch (e) { /* best effort */ }
            this.sol.payer = '';
            this.sol.wallet = '';
            writeStore({sol: null});
            this.resetPay();
            this.step = 1;
            if (alsoSite) { Promise.resolve().then(() => fw.disconnect()).catch(() => { /* signed out here anyway */ }); }
        },

        get solWalletName() {
            if (this.sol.wallet === 'demo') { return 'Demo Solana wallet'; }
            if (this.sol.wallet === 'privy') { return 'your Solana account'; }
            const w = walletDef(this.sol.wallet);
            return w ? w.name : 'Solana wallet';
        },

        /** Where the items land: the other address when one is named, else the connected wallet. */
        get destination() {
            if (this.crossing && this.step === 4) { return (this.job && this.job.solanaAddress) || this.crossing.sol || ''; }
            // a Solana account always receives its own items; only a wallet can name another address
            if (!this.isFace && this.sol.useOther && isSolanaAddress(this.sol.other)) { return String(this.sol.other).trim(); }
            return this.sol.payer;
        },
        get destinationIsOther() { return !!this.destination && this.destination !== this.sol.payer; },

        toggleOther() {
            if (this.locked) { return; }
            this.sol.useOther = !this.sol.useOther;
            this.sol.otherError = '';
            if (this.sol.useOther) { this.$nextTick(() => this.$refs.otherInput && this.$refs.otherInput.focus()); }
        },

        confirmDestination() {
            if (!this.sol.payer) { return; }
            if (this.isFace) { this.sol.useOther = false; }
            if (this.sol.useOther) {
                const value = String(this.sol.other || '').trim();
                if (!value) {
                    this.sol.useOther = false;
                } else {
                    const problem = solanaAddressProblem(value);
                    if (problem) { this.sol.otherError = problem; return; }
                    this.sol.other = value;
                }
            }
            this.sol.otherError = '';
            writeStore({sol: {wallet: this.sol.wallet, payer: this.sol.payer, other: this.sol.other, useOther: this.sol.useOther}});
            this.resetPay();
            this.step = 2;
            this.focusStep(2);
        },

        // ------------------------------------------------------------------ step 2: travellers

        watchFlowUser() {
            const fcl = window.fcl;
            if (!fcl || !fcl.currentUser) { return; }
            try {
                fcl.currentUser().subscribe((user) => {
                    const addr = user && user.addr ? String(user.addr).toLowerCase() : '';
                    if (this.flow.wallet === 'demo' && !addr) { return; }
                    // rehearsal: every wallet answer may carry a fresh account-proof (also a re-sign of the same account)
                    if (REHEARSAL && addr) { this.takeProof(user, addr); }
                    if (addr === this.flow.addr && this.flow.wallet !== 'demo') { return; }
                    if (!addr) { this.clearFlow(); return; }
                    this.flow.addr = addr;
                    this.flow.wallet = typeof window.detectWallet === 'function' ? window.detectWallet(user) : 'flow';
                    this.flow.error = '';
                    this.flow.busy = false;
                    if (!this.locked) { this.picked = NO_PICKS(); this.resetPay(); }
                    this.loadItems();
                    this.loadHistory();
                });
            } catch (e) { /* no FCL: the connect button reports it */ }
        },

        async connectFlow() {
            const fcl = window.fcl;
            this.flow.error = '';
            if (!fcl || !fcl.authenticate) {
                this.flow.error = 'The Flow wallet connector did not load. Reload the page and try again.';
                return;
            }
            this.flow.busy = true;
            if (REHEARSAL) {
                this.proof = {...this.proof, state: 'signing', error: ''};
                // normally prefetched at page load: the wallet popup must open straight from the click (Dapper)
                if (!nonceUsable(this.nonce)) { await this.prefetchNonce(true); }
                if (!nonceUsable(this.nonce)) {
                    // without a nonce of the service the wallet's signature could prove nothing: don't open it
                    this.flow.busy = false;
                    this.proof = {...this.proof, state: 'idle'};
                    this.flow.error = 'The portal cannot start a sign-in right now (its service is not answering). Try again in a moment.';
                    return;
                }
            }
            try {
                await fcl.authenticate();
            } catch (e) {
                this.flow.error = 'The wallet window was closed. Try again when you are ready.';
            } finally {
                this.flow.busy = false;
                if (REHEARSAL && this.proof.state === 'signing') { this.proof = {...this.proof, state: this.flow.addr ? 'needed' : 'idle'}; }
            }
        },

        // ---- rehearsal: proof of ownership on Flow mainnet (FCL account-proof: a signature, no transaction)

        startRehearsal() {
            const fcl = window.fcl;
            if (fcl && typeof fcl.config === 'function' && BOOT.fcl) {
                const cfg = fcl.config();
                // the account-proof resolver must answer at once (Dapper opens its popup from the click): the nonce is
                // prefetched; it is single use, so a new one is fetched after each sign-in
                const resolver = async () => {
                    let n = nonceUsable(this.nonce) ? this.nonce : await this.prefetchNonce(true);
                    if (!nonceUsable(n)) { return null; }
                    this.nonce = null;
                    this.nonceGiven = n.nonce;
                    return {appIdentifier: window.location.origin, nonce: n.nonce};
                };
                fclSettings(BOOT.fcl, resolver).forEach(([k, v]) => cfg.put(k, v));
                // this page's Flow session lives under its own keys (never the site's Flow testnet session)
                cfg.put('fcl.storage', prefixedStorage('flovatar.portal.rehearsal:', storage()));
            }
            const saved = readStore();
            if (saved.rproof && Number(saved.rproof.expiresAt) > Date.now() + 60000) { this.proof.token = saved.rproof; }
            this.prefetchNonce();
        },

        /** GET /proof/nonce, at most one request at a time; refreshed a minute before it expires. */
        prefetchNonce(force) {
            if (!force && nonceUsable(this.nonce)) { return Promise.resolve(this.nonce); }
            if (this.nonceLoading) { return this.nonceLoading; }
            this.nonceLoading = (async () => {
                try {
                    const n = await this.api.proofNonce();
                    if (!nonceUsable(n)) { return null; }
                    this.nonce = n;
                    clearTimeout(this.nonceTimer);
                    this.nonceTimer = setTimeout(() => this.prefetchNonce(true), Math.max(30000, Number(n.expiresAt) - Date.now() - 60000));
                    return n;
                } catch (e) {
                    return null;
                } finally {
                    this.nonceLoading = null;
                }
            })();
            return this.nonceLoading;
        },

        /** A wallet answer for `addr`: a fresh account-proof goes to the service; else keep (or ask for) a proof. */
        takeProof(user, addr) {
            const p = accountProofOf(user);
            if (p && p.address === addr && this.nonceGiven && p.nonce === this.nonceGiven) {
                this.nonceGiven = '';
                this.submitProof(p);
                return;
            }
            if (proofValid(this.proof.token, addr)) { this.proof = {...this.proof, state: 'ok', error: ''}; return; }
            if (this.proof.state === 'checking' || this.proof.state === 'signing') { return; }
            this.proof = {state: 'needed', token: null, error: this.proof.error};
        },

        async submitProof(p) {
            this.proof = {state: 'checking', token: null, error: ''};
            try {
                const res = await this.api.proof(p);
                if (!res || typeof res.proof !== 'string' || String(res.flowAddress || '').toLowerCase() !== p.address) { throw new Error('bad_proof'); }
                const token = {proof: res.proof, flowAddress: p.address, expiresAt: Number(res.expiresAt) || Date.now() + 1800000, allowed: res.allowed !== false};
                this.proof = {state: 'ok', token, error: ''};
                writeStore({rproof: token});
                // a quote that failed for want of a proof can be asked again now
                if (this.step === 3 && this.pay.status === 'error' && !this.pay.job) { this.requestQuote(); }
            } catch (e) {
                this.proof = {state: 'error', token: null, error: proofErrorMessage(e)};
            } finally {
                this.prefetchNonce(true);
            }
        },

        /** "Sign to prove it's yours" / "Sign again": the wallet signs a fresh nonce (no transaction). */
        async signProof() {
            const fcl = window.fcl;
            if (!fcl || !fcl.authenticate || this.proof.state === 'signing' || this.proof.state === 'checking') { return; }
            if (this.flow.wallet === 'demo') { this.demoProof(); return; }
            this.proof = {...this.proof, state: 'signing', error: ''};
            if (!nonceUsable(this.nonce)) { await this.prefetchNonce(true); }
            if (!nonceUsable(this.nonce)) {
                this.proof = {...this.proof, state: 'needed', error: 'The portal cannot start a sign-in right now (its service is not answering). Try again in a moment.'};
                return;
            }
            try {
                await fcl.authenticate({forceReauth: true});
            } catch (e) {
                this.proof = {...this.proof, error: 'The wallet window was closed. Try again when you are ready.'};
            } finally {
                if (this.proof.state === 'signing') { this.proof = {...this.proof, state: proofValid(this.proof.token, this.flow.addr) ? 'ok' : 'needed'}; }
            }
        },

        /** Demo: the demo Flow wallet "signs" at once (mock service). */
        async demoProof() {
            const n = await this.prefetchNonce(true);
            await this.submitProof({address: this.flow.addr, nonce: (n && n.nonce) || '0'.repeat(64), signatures: [{addr: this.flow.addr, keyId: 0, signature: 'demo'}]});
        },

        get proved() { return !REHEARSAL || (this.proof.state === 'ok' && proofValid(this.proof.token, this.flow.addr)); },
        /** Proved, but the launch gate does not let this Flow address quote yet (allowlist). */
        get gateClosed() { return REHEARSAL && this.proved && !!this.proof.token && this.proof.token.allowed === false; },
        get proofText() {
            const t = this.proof.token;
            if (!t) { return ''; }
            const min = Math.max(0, Math.round((Number(t.expiresAt) - Date.now()) / 60000));
            return 'Proved with a signature. Good for ' + min + ' more minute' + (min === 1 ? '' : 's') + '.';
        },
        forgetProof() {
            this.proof = {state: 'idle', token: null, error: ''};
            this.nonceGiven = '';
            writeStore({rproof: null});
        },

        useDemoWallet() {
            this.flow.addr = DEMO_FLOW_ADDRESS;
            this.flow.wallet = 'demo';
            this.flow.error = '';
            if (!this.locked) { this.picked = NO_PICKS(); this.resetPay(); }
            writeStore({demoFlow: true});
            this.loadItems();
            this.loadHistory();
            if (REHEARSAL) { this.demoProof(); }
        },

        clearFlow() {
            this.flow.addr = '';
            this.flow.wallet = '';
            this.flow.balance = null;
            this.items = NO_ITEMS();
            if (!this.locked) { this.picked = NO_PICKS(); this.resetPay(); }
            if (REHEARSAL && this.proof.state !== 'signing') { this.forgetProof(); }
            this.loadToken++;
        },

        disconnectFlow() {
            if (this.locked) { return; }
            const demo = this.flow.wallet === 'demo';
            this.clearFlow();
            writeStore({demoFlow: false});
            if (!demo && window.fcl && window.fcl.unauthenticate) { window.fcl.unauthenticate(); }
            if (this.step > 2) { this.step = 2; }
        },

        async loadItems() {
            const addr = this.flow.addr;
            if (!addr) { return; }
            const token = ++this.loadToken;
            this.items.loading = true;
            this.items.error = '';
            const got = {};
            // the site's wallet readers report through window.dispatch (an Alpine $dispatch on the other pages)
            window.dispatch = (name, detail) => {
                const c = detail && detail.collections;
                if (!c || (c.address && String(c.address).toLowerCase() !== addr)) { return; }
                if (name === 'collections-flovatar-loaded') { got.flovatars = c.flovatars || []; }
                if (name === 'collections-component-loaded') { got.flobits = c.components || []; }
            };
            const more = this.loadHoldings(addr, token);
            if (REHEARSAL && this.flow.wallet === 'demo') {
                // rehearsal demo: the demo wallet is not a Flow mainnet account, its items are made up
                got.flovatars = DEMO_FLOVATARS;
                got.flobits = DEMO_FLOBITS;
            } else {
                try {
                    await Promise.all([window.getCollectionsFlovatar(addr), window.getCollectionsComponent(addr)]);
                } catch (e) { /* reported below */ }
            }
            await more;
            this.readBalance(addr);
            if (token !== this.loadToken) { return; }
            if ((!got.flovatars || !got.flobits) && this.flow.wallet === 'demo') {
                got.flovatars = got.flovatars || DEMO_FLOVATARS;
                got.flobits = got.flobits || DEMO_FLOBITS;
            }
            this.items.loading = false;
            if (!got.flovatars || !got.flobits) {
                this.items.loaded = false;
                this.items.error = 'We could not read this wallet from Flow right now.';
                return;
            }
            const base = BOOT.imageBase || '';
            this.items.flovatars = sortCards(got.flovatars.map((f) => flovatarCard(f, base)));
            const vouchers = this.config && this.config.kinds ? this.config.kinds.vouchers : null;
            this.items.flobits = sortCards(got.flobits.map((c) => {
                const card = flobitCard(c, base);
                card.voucher = voucherKind(card.templateId, vouchers);
                if (card.voucher) { card.category = KIND_LABEL[card.voucher][0] + ' (sponsored)'; }
                return card;
            }));
            this.items.loaded = true;
            const fl = new Set(this.items.flovatars.map((f) => f.id));
            const fb = new Set(this.items.flobits.map((b) => b.id));
            // a paid crossing waiting to be sent (after a reload): its travellers come back selected
            const want = this.restore && this.restore.flow === addr ? this.restore : this.picked;
            const has = (list) => new Set(list.map((c) => c.id));
            const [bo, co, pk] = [has(this.items.flobots), has(this.items.collectibles), has(this.items.packs)];
            this.picked = {
                flovatars: (want.flovatars || []).filter((id) => fl.has(id)), flobits: (want.flobits || []).filter((id) => fb.has(id)),
                flobots: (want.flobots || []).filter((id) => bo.has(id)), collectibles: (want.collectibles || []).filter((id) => co.has(id)),
                packs: (want.packs || []).filter((id) => pk.has(id)), dust: want.dust || '',
            };
            this.tab = this.tabs.find((t) => t.count > 0)?.key || 'flovatars';
        },

        /** Portal v2 kinds (Flobots, Stardust Collectibles, sealed packs, ĐUST balance) from the service's Flow read. */
        async loadHoldings(addr, token) {
            this.items.more = 'loading';
            let h = null;
            try {
                h = this.mock || this.flow.wallet === 'demo' ? DEMO_HOLDINGS : await this.api.holdings(addr);
            } catch (e) {
                if (token === this.loadToken) { this.items.more = 'error'; }
                return;
            }
            if (token !== this.loadToken || !h) { return; }
            this.items.flobots = sortCards((h.flobots || []).map(flobotCard));
            this.items.collectibles = sortCards((h.collectibles || []).map(collectibleCard));
            this.items.packs = sortCards((h.packs || []).map((p) => packCard(typeof p === 'object' ? p : {id: p})));
            if (REHEARSAL) {
                // the rehearsal copies the ĐUST balance held at the epoch block, once per Flow account
                const d = rehearsalDust(h);
                this.items.dust = d.amount;
                this.items.dustEpoch = d;
            } else {
                this.items.dust = h.dust ? String(h.dust) : '';
            }
            this.items.counts = h.counts || null;
            this.items.more = 'ok';
        },

        /** Kinds the Solana side can take today (/config kinds.mintable; v1 service = Flovatars + Flobits). */
        kindOpen(kind) {
            const k = this.config && this.config.kinds;
            if (!k || !k.mintable) { return kind === 'flovatar' || kind === 'flobit'; }
            const n = {flovatar: 1, flobit: 2, flobot: 3, collectible: 4, pack: 5, dust: 6, island: 7, fub: 8}[kind];
            return k.mintable.map(Number).indexOf(n) >= 0;
        },
        // every kind in the rehearsal (no Flow transaction to choose); else the v2 transaction of the service
        get v2() { return REHEARSAL ? !!this.config : !!(this.config && this.config.flow && this.config.flow.txCodeV2); },
        get tabs() {
            const i = this.items;
            const vouchers = i.flobits.filter((b) => b.voucher).length;
            const t = [
                {key: 'flovatars', label: 'Flovatars', count: i.flovatars.length},
                {key: 'flobits', label: 'Flobits', count: i.flobits.length, note: vouchers ? vouchers + ' TerraKit voucher' + (vouchers === 1 ? '' : 's') : ''},
            ];
            if (this.v2) {
                t.push({key: 'flobots', label: 'Flobots', count: i.flobots.length, open: this.kindOpen('flobot')});
                t.push({key: 'collectibles', label: 'Collectibles', count: i.collectibles.length, open: this.kindOpen('collectible')});
                t.push({key: 'packs', label: 'Packs', count: i.packs.length, open: this.kindOpen('pack')});
                t.push({key: 'dust', label: 'ĐUST', count: i.dust && Number(i.dust) > 0 ? Number(i.dust) : 0, dust: true, open: this.kindOpen('dust')});
            }
            return t;
        },
        get tabOpen() { const t = this.tabs.find((x) => x.key === this.tab); return !t || t.open !== false; },
        get dustText() { return this.items.dust ? fmtFlow(this.items.dust) : '0'; },
        get dustPickedText() { return this.plan.dust ? fmtFlow(this.plan.dust) : ''; },
        /** '' | why the typed ĐUST amount cannot cross */
        get dustProblem() {
            const v = String(this.picked.dust || '').trim();
            if (!v) { return ''; }
            const u = toUnits(v);
            if (u === null || !/^\d+(\.\d{1,8})?$/.test(v)) { return 'Type a plain number with up to 8 decimals, like 25.5.'; }
            const have = toUnits(this.items.dust || '0') || 0n;
            if (u > have) { return 'That is more than this wallet holds (' + this.dustText + ' ĐUST).'; }
            if (u > 100000000000000n) { return 'At most 1,000,000 ĐUST per crossing.'; }
            return '';
        },
        setDustMax() { if (!this.locked) { this.picked.dust = this.items.dust ? fmtFlow(this.items.dust) : ''; this.resetPay(); } },
        get planLines() {
            const p = this.plan;
            const lines = Object.keys(p.byKind).map((k) => kindCount(k, p.byKind[k]));
            if (p.dust) { lines.push(fmtFlow(p.dust) + ' ĐUST'); }
            return lines;
        },

        async readBalance(addr) {
            try {
                const account = await window.fcl.account(addr);
                if (addr === this.flow.addr && account && account.balance !== undefined) {
                    this.flow.balance = BigInt(account.balance);
                }
            } catch (e) { /* the balance is a hint only */ }
        },

        get isDapper() { return this.flow.wallet === 'dapper'; },
        /** Flow needs a little FLOW for the network cost of the transaction (well under 0.01 in practice). */
        get lowFlow() { return !REHEARSAL && !this.mock && this.flow.balance !== null && this.flow.balance < 1000000n; },
        get flowBalanceText() { return this.flow.balance === null ? '' : fmtFlow(this.flow.balance); },

        isPicked(kind, id) { return this.picked[kind].indexOf(id) >= 0; },

        toggle(kind, id) {
            if (this.locked) { return; }
            const list = this.picked[kind];
            const at = list.indexOf(id);
            if (at >= 0) {
                list.splice(at, 1);
                this.limitHint = false;
            } else if (this.plan.count >= this.maxItems) {
                this.limitHint = true;
                return;
            } else {
                list.push(id);
            }
            this.resetPay();
        },

        pickAll() {
            if (this.locked) { return; }
            const kind = this.tab;
            if (kind === 'dust' || !this.tabOpen) { return; }
            const cards = this.items[kind].filter((c) => c.known !== false);
            for (let i = 0; i < cards.length && this.plan.count < this.maxItems; i++) {
                if (this.picked[kind].indexOf(cards[i].id) < 0) { this.picked[kind].push(cards[i].id); }
            }
            this.limitHint = this.plan.count >= this.maxItems && cards.length > this.picked[kind].length;
            this.resetPay();
        },

        clearPicks() {
            if (this.locked) { return; }
            this.picked = {flovatars: [], flobits: [], flobots: [], collectibles: [], packs: [], dust: ''};
            this.limitHint = false;
            this.resetPay();
        },

        get plan() {
            const i = this.items;
            const packs = i.packs.filter((p) => p.known !== false);
            const dust = this.dustProblem ? '' : this.picked.dust;
            return planCrossing(i.flovatars, i.flobits, {...this.picked, dust}, {flobots: i.flobots, collectibles: i.collectibles, packs});
        },
        get maxItems() { return (this.config && Number(this.config.flow.maxItems)) || MAX_ITEMS; },

        toSummary() {
            if (this.plan.empty || !this.sol.payer) { return; }
            // rehearsal: the price needs the signed proof of ownership (and an open gate for this Flow account)
            if (REHEARSAL && (!this.proved || this.gateClosed)) { return; }
            this.tx = NO_TX();
            this.step = 3;
            this.focusStep(3);
            if (this.pay.status === 'idle' || this.pay.status === 'error') { this.requestQuote(); }
        },

        // ------------------------------------------------------------------ step 3 (a): pay the Solana costs

        /** Forget an unpaid quote (the travellers or the addresses changed). A paid job is never dropped here. */
        resetPay() {
            const sponsoredUnsent = this.pay.sponsored && this.tx.status !== 'wallet' && this.tx.status !== 'pending' && !(this.crossing && this.crossing.txId);
            if (['wallet', 'confirming', 'paid'].indexOf(this.pay.status) >= 0 && !sponsoredUnsent) { return; }
            if (sponsoredUnsent) { this.crossing = null; writeStore({crossing: null}); }
            this.quoteToken++;
            this.pay = NO_PAY();
            this.agree = false;
            this.add = {busy: false, error: '', note: ''};
        },

        async requestQuote() {
            const plan = this.plan;
            if (plan.empty || !this.flow.addr || !this.destination) { return; }
            const token = ++this.quoteToken;
            this.pay = {...NO_PAY(), status: 'quoting'};
            try {
                const q = await this.api.quote({
                    flowAddress: this.flow.addr, solanaAddress: this.destination, flovatarIds: plan.flovatarIds, flobitIds: plan.flobitIds,
                    ...(this.v2 ? {flobotIds: plan.flobotIds, collectibleIds: plan.collectibleIds, packIds: plan.packIds, dustAmount: plan.dust || undefined} : {}),
                    ...(REHEARSAL && this.proof.token ? {proof: this.proof.token.proof} : {}),
                    ...(this.mock ? {plan} : {}),
                });
                if (token !== this.quoteToken) { return; }
                const sponsored = !!(q && q.sponsored && Number(q.lamports) === 0);
                if (!q || !q.job || !q.reference || !q.relayer || !(Number(q.lamports) > 0 || sponsored)) { throw new Error('The portal service sent an incomplete price.'); }
                this.pay = {...NO_PAY(), status: 'ready', job: String(q.job), reference: q.reference, relayer: q.relayer, lamports: Number(q.lamports), lines: q.lines || null};
                if (sponsored) {
                    // TerraKit vouchers only: the project pays the Solana side, nothing to deposit (the job is funded already)
                    this.pay = {...this.pay, status: 'paid', sponsored: true};
                    this.crossing = this.newCrossing(this.pay, '', true);
                    writeStore({crossing: this.crossing});
                    return;
                }
                this.checkSol();
            } catch (e) {
                if (token !== this.quoteToken) { return; }
                if (REHEARSAL && needsNewProof(e)) { this.proof = {state: 'needed', token: null, error: ''}; writeStore({rproof: null}); }
                this.pay = {...NO_PAY(), status: 'error', error: (REHEARSAL && rehearsalQuoteError(e)) || quoteErrorMessage(e)};
            }
        },

        /** SOL balance of the paying wallet (through the service's read-only RPC proxy). */
        async checkSol() {
            const payer = this.sol.payer;
            const lamports = this.pay.lamports || (this.job && this.job.lamports) || 0;
            if (!payer || !lamports) { return null; }
            try {
                const res = await this.rpc('getBalance', [payer, {commitment: 'confirmed'}]);
                const balance = Number(res && res.value !== undefined ? res.value : res);
                if (payer !== this.sol.payer || isNaN(balance)) { return null; }
                this.pay.balance = balance;
                this.pay.short = solShortfall(balance, lamports);
                return balance;
            } catch (e) {
                return null; // unknown: the wallet itself refuses a transfer it cannot afford
            }
        },

        get priceText() { return this.pay.lamports ? fmtSol(this.pay.lamports) : ''; },
        get solBalanceText() { return this.pay.balance === null ? '' : fmtSol(this.pay.balance); },
        get needText() { return fmtSol((this.pay.lamports || (this.job && this.job.lamports) || 0) + SOL_TX_MARGIN); },
        /** 'Pay 0.0278' vs 'needs 0.0287': the difference stays in the paying account (rent-exempt minimum + fee). */
        get keepText() { return solNeedBreakdown(this.pay.lamports || (this.job && this.job.lamports) || 0).keep; },
        get shortText() { return fmtSol(this.pay.short); },

        // ---- "Add SOL" (a new Solana account is empty)

        /** Devnet: the portal service hands out the missing test SOL. */
        get canFaucet() { return this.isTestSol && (this.mock || !!(this.config && this.config.solana && this.config.solana.faucet)); },
        /** Mainnet: Privy's funding screen (card, Apple Pay, exchange transfer), switched on in the site configuration. */
        get canFund() { return !this.isTestSol && this.isFace && !this.mock && !!(PRIVY && PRIVY.funding); },
        get payJobId() { return this.pay.job || (this.needsPayment && this.job ? this.job.id : ''); },

        async getTestSol() {
            const job = this.payJobId;
            const address = this.sol.payer;
            if (this.add.busy || !job || !address) { return; }
            this.add = {busy: true, error: '', note: ''};
            try {
                const res = await this.api.faucet({address, job});
                // the test SOL lands within a few seconds
                for (let i = 0; i < 16; i++) {
                    await this.checkSol();
                    if (!this.pay.short || address !== this.sol.payer) { break; }
                    await sleep(1500 / SPEED);
                }
                if (this.pay.short) {
                    this.add.error = res && res.short
                        ? 'The tap gave as much test SOL as it can for one account. Send the rest to your account address, then check again.'
                        : 'The test SOL is on its way but has not arrived yet. Check again in a moment.';
                } else {
                    this.add.note = 'Test SOL added to your account.';
                }
            } catch (e) {
                this.add.error = faucetErrorMessage(e);
            } finally {
                this.add.busy = false;
            }
        },

        async fundAccount() {
            if (this.add.busy || !this.canFund) { return; }
            this.add = {busy: true, error: '', note: ''};
            try {
                const provider = await faceReady(this.faceCluster);
                await provider.fundWallet({address: this.sol.payer, amount: fmtSol(this.pay.short)});
                await this.checkSol();
                if (this.pay.short) { this.add.note = 'A purchase can take a few minutes to arrive. This page checks again when you press the button below.'; }
            } catch (e) {
                this.add.error = e && e.load ? faceMessage(e, 'load') : 'The payment window was closed. Try again, or send SOL to your account address.';
            } finally {
                this.add.busy = false;
            }
        },

        get paid() { return this.pay.status === 'paid'; },
        get canPay() {
            // (Dapper cannot send the lock transaction; the rehearsal only asks for a signature, which Dapper can give)
            return this.pay.status === 'ready' && this.agree && !this.pay.short && !!this.sol.payer && (REHEARSAL || !this.isDapper);
        },

        /** The SOL deposit: wallet -> relayer, tagged with the job's reference. Returns the signature. */
        async deposit({job, reference, relayer, lamports}) {
            if (this.mock) {
                await sleep(1300 / SPEED);
                return this.api.deposit(job, this.sol.payer);
            }
            const face = this.isFace ? await faceReady(this.faceCluster).catch(() => null) : null;
            const def = walletDef(this.sol.wallet);
            const provider = def && def.provider();
            if (this.isFace ? !(face && face.session()) : !provider) {
                throw new Error(this.isFace ? 'Your Solana account is not signed in any more. Sign in again in step 1.' : 'Your Solana wallet is not connected any more. Connect it again in step 1.');
            }
            const latest = await this.rpc('getLatestBlockhash', [{commitment: 'confirmed'}]);
            const blockhash = latest && latest.value ? latest.value.blockhash : latest && latest.blockhash;
            if (!blockhash) { throw new Error('Solana did not answer. Try again.'); }
            const transaction = buildDeposit({payer: this.sol.payer, relayer, reference, lamports, blockhash});
            if (!this.isFace) { return signAndSend(provider, transaction); }
            // the Solana account only signs (no prompt: pressing "Pay" was the confirmation); the service broadcasts it
            const signed = await face.signTransaction(transaction.serialize());
            const sent = await this.api.send({transaction: toBase64(signed)});
            if (!sent || typeof sent.signature !== 'string' || !sent.signature) { throw new Error('The payment did not go through.'); }
            return sent.signature;
        },

        /** Tell the service about the deposit; it checks it on Solana (which can take a few seconds to confirm). */
        async confirmDeposit(job, signature) {
            let last = null;
            for (let i = 0; i < 14; i++) {
                try {
                    return await this.api.fund({job, signature});
                } catch (e) {
                    last = e;
                    if (e && e.status === 404) { break; }
                    await sleep((i < 4 ? 2000 : 4000) / SPEED);
                }
            }
            throw last || new Error('not confirmed');
        },

        async payNow() {
            if (!this.canPay) { return; }
            const quote = {job: this.pay.job, reference: this.pay.reference, relayer: this.pay.relayer, lamports: this.pay.lamports};
            await this.checkSol();
            if (this.pay.short) { return; }
            this.pay.status = 'wallet';
            this.pay.error = '';
            let signature = '';
            try {
                signature = await this.deposit(quote);
            } catch (e) {
                this.pay.status = 'ready';
                this.pay.error = /not connected|not signed in|did not answer|cannot send/i.test(String(e && e.message)) ? e.message : solErrorMessage(e, this.solWalletName);
                return;
            }
            this.pay.signature = signature;
            this.pay.status = 'confirming';
            this.crossing = this.newCrossing(quote, signature, false);
            writeStore({crossing: this.crossing});
            await this.settleDeposit();
        },

        /** What is priced, paid and then sent (the Flow transaction's arguments are taken from here, never re-read). */
        newCrossing(quote, signature, paid) {
            const plan = this.plan;
            return {
                job: quote.job, txId: '', flow: this.flow.addr, sol: this.destination, payer: this.sol.payer, lamports: quote.lamports, signature,
                paid, sponsored: !!quote.sponsored, travellers: this.snapshot(), flovatarIds: plan.flovatarIds, flobitIds: plan.flobitIds,
                flobotIds: plan.flobotIds, collectibleIds: plan.collectibleIds, packIds: plan.packIds, dust: plan.dust || '',
                v2: this.v2, created: Date.now(), mock: this.mock,
            };
        },

        async settleDeposit() {
            const c = this.crossing;
            this.pay.status = 'confirming';
            this.pay.error = '';
            try {
                await this.confirmDeposit(c.job, c.signature);
            } catch (e) {
                if (!this.crossing || this.crossing.job !== c.job) { return; }
                this.pay.status = 'confirming';
                this.pay.error = 'Your payment was sent, but the portal has not confirmed it yet. Your SOL is not lost: wait a moment and check again.';
                return;
            }
            if (!this.crossing || this.crossing.job !== c.job) { return; }
            this.crossing = {...this.crossing, paid: true};
            writeStore({crossing: this.crossing});
            this.pay.status = 'paid';
            this.pay.error = '';
            this.loadHistory();
        },

        // ------------------------------------------------------------------ step 3 (b): send through the portal

        get canSend() {
            return this.paid && (!this.pay.sponsored || this.agree) && !!this.config && !!this.crossing && !this.plan.empty && !!this.flow.addr && (REHEARSAL || !this.isDapper)
                && this.flow.addr === this.crossing.flow && this.tx.status !== 'wallet' && this.tx.status !== 'pending';
        },
        /** Rehearsal, step 3 B: the signature has expired (or the service forgot it): sign again before proving. */
        get proofStale() { return REHEARSAL && !!this.flow.addr && !this.proved; },
        get wrongFlowWallet() { return this.paid && !!this.crossing && !!this.flow.addr && this.flow.addr !== this.crossing.flow; },
        get locked() {
            // a sponsored quote (TerraKit vouchers only) holds no money: picks and the checkbox stay open until it is sent
            const sponsoredOpen = this.pay.sponsored && this.pay.status === 'paid' && !(this.crossing && this.crossing.txId);
            return (['wallet', 'confirming', 'paid'].indexOf(this.pay.status) >= 0 && !sponsoredOpen) || this.tx.status === 'wallet' || this.tx.status === 'pending' || this.step === 4;
        },

        snapshot() {
            const p = this.plan;
            return [
                ...p.flovatars.map((f) => ({kind: 'flovatar', id: f.id, name: f.name, image: f.image, riders: f.equipped.map((e) => ({name: e.slot, image: e.image}))})),
                ...p.flobits.map((b) => ({kind: b.voucher || 'flobit', id: b.id, name: b.name, image: b.image, riders: []})),
                ...p.flobots.map((b) => ({kind: 'flobot', id: b.id, name: b.name, image: '', riders: []})),
                ...p.collectibles.map((b) => ({kind: 'collectible', id: b.id, name: b.name, image: '', riders: []})),
                ...p.packs.map((b) => ({kind: 'pack', id: b.id, name: b.name, image: '', riders: []})),
                ...(p.dust ? [{kind: 'dust', id: 'dust', name: fmtFlow(p.dust) + ' ĐUST', image: '', riders: []}] : []),
            ];
        },

        async send() {
            if (!this.canSend) { return; }
            if (REHEARSAL) { await this.claim(); return; }
            const c = this.crossing;
            // exactly what was priced and paid for
            const flovatarIds = c.flovatarIds;
            const flobitIds = c.flobitIds;
            this.tx = {...NO_TX(), status: 'wallet'};
            let txId = '';
            try {
                if (this.mock) {
                    await sleep(1400 / SPEED);
                    txId = mockTxId(c.job);
                    this.api.register(txId, c.job);
                } else {
                    const fcl = window.fcl;
                    // same switch as resources/js/flow/fcl-tx.js: an external signer session (wallet QA bridge) takes the
                    // transaction instead of the FCL wallet; never set on this page otherwise
                    const mutate = window.extSession && window.extSession.active && typeof window.extMutate === 'function' ? window.extMutate : fcl.mutate;
                    // portal v2 (docs/PORTAL-V2.md): migrate_v2.cdc into the second locked account, every kind + ĐUST
                    const v2 = !!(c.v2 && this.config.flow.txCodeV2);
                    txId = await mutate({
                        cadence: v2 ? this.config.flow.txCodeV2 : this.config.flow.txCode,
                        args: (arg, t) => (v2 ? [
                            arg(flovatarIds, t.Array(t.UInt64)),
                            arg(flobitIds, t.Array(t.UInt64)),
                            arg(c.flobotIds || [], t.Array(t.UInt64)),
                            arg(c.collectibleIds || [], t.Array(t.UInt64)),
                            arg(c.packIds || [], t.Array(t.UInt64)),
                            arg(c.dust ? toUFix64(toUnits(c.dust)) : '0.00000000', t.UFix64),
                            arg(c.sol, t.String),
                            arg(c.job, t.String),
                        ] : [
                            arg(flovatarIds, t.Array(t.UInt64)),
                            arg(flobitIds, t.Array(t.UInt64)),
                            arg(c.sol, t.String),
                            arg(c.job, t.String),
                        ]),
                        proposer: fcl.authz,
                        payer: fcl.authz,
                        authorizations: [fcl.authz],
                        limit: Number(this.config.flow.limit) || 9999,
                    });
                }
            } catch (e) {
                this.tx = {...NO_TX(), status: 'error', error: txErrorMessage(e), detail: String((e && e.message) || e || '')};
                return;
            }
            this.tx = {...NO_TX(), id: txId, status: 'pending'};
            this.crossing = {...this.crossing, txId};
            writeStore({crossing: this.crossing});
            await this.awaitSeal(txId);
        },

        /**
         * Rehearsal, step 3 B "Prove they're yours": the service re-reads ownership on Flow mainnet with the signed proof
         * and starts the copies (POST /claim, idempotent). No Flow transaction: nothing leaves the wallet.
         */
        async claim() {
            const c = this.crossing;
            if (!this.proved) { this.signProof(); return; }
            this.tx = {...NO_TX(), status: 'pending'};
            let res;
            try {
                res = await this.api.claim({job: c.job, proof: this.proof.token.proof});
                if (!res || typeof res.txId !== 'string' || !res.txId) { throw new Error('The portal service sent an incomplete answer.'); }
            } catch (e) {
                if (needsNewProof(e)) { this.proof = {state: 'needed', token: null, error: ''}; writeStore({rproof: null}); }
                this.tx = {...NO_TX(), status: 'error', error: claimErrorMessage(e), detail: String((e && e.message) || e || '')};
                return;
            }
            if (!this.crossing || this.crossing.job !== c.job) { return; }
            this.crossing = {...this.crossing, txId: res.txId};
            writeStore({crossing: this.crossing});
            this.lockDone = true;
            this.enterArrival();
        },

        async awaitSeal(txId) {
            // rehearsal: the "transaction" is the service's own proof record, nothing to seal on Flow
            if (REHEARSAL) { if (this.crossing && this.crossing.txId === txId) { this.enterArrival(); } return; }
            try {
                if (this.mock) {
                    await sleep(2600 / SPEED);
                } else {
                    const sealed = await window.fcl.tx(txId).onceSealed();
                    if (sealed && (sealed.errorMessage || (sealed.statusCode && sealed.statusCode !== 0))) {
                        throw new Error(sealed.errorMessage || 'Transaction failed');
                    }
                }
            } catch (e) {
                const raw = String((e && e.message) || e || '');
                if (/\[Error Code|error|panic|failed/i.test(raw) && !/network|fetch|timeout|polling/i.test(raw)) {
                    // sealed with an error: Flow reverted everything, the items never left the wallet; the payment stays valid
                    this.crossing = {...this.crossing, txId: ''};
                    writeStore({crossing: this.crossing});
                    this.tx = {...NO_TX(), status: 'error', error: txErrorMessage(e), detail: raw};
                    this.step = 3;
                    return;
                }
                // could not follow the seal (connection): the service follows the chain itself
            }
            if (!this.crossing || this.crossing.txId !== txId) { return; }
            this.enterArrival();
        },

        // ------------------------------------------------------------------ step 4: arrival

        enterArrival() {
            this.step = 4;
            this.tx = {...NO_TX(), id: this.crossing.txId};
            this.setJobInUrl(this.crossing.job || this.crossing.txId);
            this.sendLock();
            this.poll();
            this.focusStep(4);
        },

        async sendLock() {
            if (this.lockDone || !this.crossing || !this.crossing.txId) { return; }
            const txId = this.crossing.txId;
            if (REHEARSAL) {
                if (!this.crossing.job || !proofValid(this.proof.token, this.crossing.flow)) { return; }
                try {
                    await this.api.claim({job: this.crossing.job, proof: this.proof.token.proof});
                    if (this.crossing && this.crossing.txId === txId) { this.lockDone = true; }
                } catch (e) { /* the job already holds the claim, or the poll shows what happened */ }
                return;
            }
            try {
                await this.api.lock({txId});
                if (this.crossing && this.crossing.txId === txId) { this.lockDone = true; }
            } catch (e) { /* retried with every poll until the job shows the lock */ }
        },

        async poll() {
            clearTimeout(this.pollTimer);
            if (!this.crossing) { return; }
            const id = this.crossing.job || this.crossing.txId;
            let next = 2500;
            try {
                const raw = await this.api.job(id);
                if (!this.crossing || (this.crossing.job || this.crossing.txId) !== id) { return; }
                const job = normalizeJob(raw, id);
                this.noteArrivals(job);
                if (!this.job || this.job.state !== job.state) { this.loadHistory(); }
                this.job = job;
                this.jobNote = '';
                if (isLocked(job.state)) { this.lockDone = true; } else { this.sendLock(); }
                if (job.state === 'done') {
                    this.finishCrossing();
                    return;
                }
                if (job.state === 'awaiting_payment' && this.sol.payer && this.pay.balance === null) { this.checkSol(); }
                if (job.state === 'expired' || (job.state === 'failed' && !this.sentHere)) { return; }
                if (['failed', 'needs_review', 'awaiting_payment', 'quoted'].indexOf(job.state) >= 0 || this.notSent) { next = 12000; }
            } catch (e) {
                if (!this.crossing || (this.crossing.job || this.crossing.txId) !== id) { return; }
                if (e && e.status === 404) {
                    this.jobNote = 'The portal is picking up your crossing…';
                } else {
                    this.jobNote = 'The arrival desk is not answering right now. Your items are safe in the portal and will arrive as soon as it is back. This page keeps checking.';
                    next = 8000;
                }
                this.sendLock();
            }
            this.pollTimer = setTimeout(() => this.poll(), next);
        },

        noteArrivals(job) {
            let fresh = 0;
            job.items.forEach((it) => {
                if (it.status === 'done' && !this.seen[it.key]) { this.seen[it.key] = true; fresh++; }
            });
            if (fresh && this.scene) { this.scene.burst(18 + fresh * 6); }
        },

        finishCrossing() {
            const saved = readStore();
            if (saved.crossing && this.crossing && saved.crossing.job === this.crossing.job) {
                writeStore({crossing: {...saved.crossing, closed: true}});
            }
            this.loadHistory();
        },

        /** A job whose items are locked on Flow but whose SOL deposit is missing: pay now to complete it. */
        get needsPayment() { return this.step === 4 && !!this.job && this.job.state === 'awaiting_payment'; },
        get completePriceText() { return this.job && this.job.lamports ? fmtSol(this.job.lamports) : ''; },
        get canComplete() {
            return this.needsPayment && !!this.sol.payer && !!this.job.reference && !!this.job.relayer && this.job.lamports > 0
                && !this.pay.short && this.pay.status !== 'wallet' && this.pay.status !== 'confirming';
        },

        async payToComplete() {
            if (!this.canComplete) { return; }
            const job = this.job;
            await this.checkSol();
            if (this.pay.short) { return; }
            this.pay = {...this.pay, status: 'wallet', error: ''};
            let signature = '';
            try {
                signature = await this.deposit({job: job.id, reference: job.reference, relayer: job.relayer, lamports: job.lamports});
            } catch (e) {
                this.pay = {...this.pay, status: 'idle', error: /not connected|not signed in|did not answer|cannot send/i.test(String(e && e.message)) ? e.message : solErrorMessage(e, this.solWalletName)};
                return;
            }
            this.pay = {...this.pay, status: 'confirming', signature};
            this.crossing = {...this.crossing, job: job.id, signature, payer: this.sol.payer};
            writeStore({crossing: this.crossing});
            try {
                await this.confirmDeposit(job.id, signature);
                this.pay = {...this.pay, status: 'idle', error: ''};
            } catch (e) {
                this.pay = {...this.pay, status: 'idle', error: 'Your payment was sent, but the portal has not confirmed it yet. Your SOL is not lost: this page keeps checking.'};
            }
            this.poll();
        },

        /** After a reload: pick the crossing up where it was. */
        resume(c) {
            this.crossing = c;
            if (c.txId) {
                // sent: follow the seal, then the arrival
                this.pay = {...NO_PAY(), status: 'paid', job: c.job, lamports: c.lamports || 0, signature: c.signature || ''};
                this.tx = {...NO_TX(), id: c.txId, status: 'pending'};
                this.step = 3;
                this.awaitSeal(c.txId);
                return;
            }
            // paid (or payment sent) but not yet sent through the portal: back to step 3 with the same travellers
            this.checkResumed(c);
            this.restore = {flow: c.flow, flovatars: c.flovatarIds || [], flobits: c.flobitIds || [], flobots: c.flobotIds || [], collectibles: c.collectibleIds || [], packs: c.packIds || [], dust: c.dust || ''};
            this.picked = {
                flovatars: this.restore.flovatars.slice(), flobits: this.restore.flobits.slice(), flobots: this.restore.flobots.slice(),
                collectibles: this.restore.collectibles.slice(), packs: this.restore.packs.slice(), dust: this.restore.dust,
            };
            this.pay = {...NO_PAY(), status: c.paid ? 'paid' : 'confirming', job: c.job, lamports: c.lamports || 0, signature: c.signature || ''};
            this.agree = true;
            this.step = 3;
            if (c.sol && c.payer && c.sol !== c.payer) { this.sol.other = c.sol; this.sol.useOther = true; }
            if (!c.paid) { this.settleDeposit(); }
        },

        /** A paid crossing found after a reload may have moved on meanwhile (sent from another tab, expired and refunded). */
        async checkResumed(c) {
            try {
                const job = normalizeJob(await this.api.job(c.job), c.job);
                if (!this.crossing || this.crossing.job !== c.job || this.step !== 3) { return; }
                if (isLocked(job.state) || job.state === 'expired' || job.txId) { this.openCrossing(c.job, c); }
            } catch (e) {
                if (e && e.status === 404 && this.crossing && this.crossing.job === c.job && !c.paid && !c.signature) { this.again(); }
            }
        },

        /** Open a crossing from the history list or a ?job= link (job id or Flow transaction id). */
        openCrossing(id, known) {
            clearTimeout(this.pollTimer);
            this.crossing = known || {job: id, txId: '', flow: '', sol: '', payer: '', travellers: [], created: 0, mock: this.mock};
            this.job = null;
            this.jobNote = '';
            this.seen = {};
            this.lockDone = true;
            this.pay = NO_PAY();
            this.tx = NO_TX();
            this.step = 4;
            this.setJobInUrl(id);
            this.poll();
            this.focusStep(4);
        },

        again() {
            clearTimeout(this.pollTimer);
            writeStore({crossing: null});
            this.crossing = null;
            this.restore = null;
            this.job = null;
            this.jobNote = '';
            this.seen = {};
            this.lockDone = false;
            this.tx = NO_TX();
            this.pay = NO_PAY();
            this.agree = false;
            this.picked = NO_PICKS();
            this.setJobInUrl('');
            this.step = this.sol.payer ? 2 : 1;
            if (this.flow.addr) { this.loadItems(); }
            this.loadHistory();
            this.focusStep(this.step);
        },

        setJobInUrl(id) {
            try {
                const url = new URL(window.location.href);
                url.searchParams.delete('tx');
                if (id) { url.searchParams.set('job', id); } else { url.searchParams.delete('job'); }
                window.history.replaceState(null, '', url.toString());
            } catch (e) { /* cosmetic */ }
        },

        get progress() { return jobProgress(this.job); },
        get jobState() { return this.job ? this.job.state : 'waiting_seal'; },
        get jobStateLabel() {
            // the Flow transaction was sent from this page, the service has not verified it yet
            const labels = REHEARSAL ? {...STATE_LABEL, ...REHEARSAL_STATE_LABEL} : STATE_LABEL;
            if (this.sentHere && (this.jobState === 'quoted' || this.jobState === 'funded')) { return labels.verifying; }
            return labels[this.jobState] || labels.verifying;
        },
        get arrived() { return !!this.job && this.job.state === 'done'; },
        /** The items landed in the Solana account that is signed in here (else: the wallet instructions). */
        get arrivedInFace() { return this.isFace && !!this.sol.payer && this.destination === this.sol.payer; },
        get sentHere() { return !!(this.crossing && this.crossing.txId) || !!(this.job && this.job.txId); },
        /** A job that was priced (or paid) but whose Flow transaction never came. */
        get notSent() { return this.step === 4 && !!this.job && (this.job.state === 'quoted' || this.job.state === 'funded') && !this.sentHere; },
        get stuck() { return ['needs_review', 'failed', 'expired'].indexOf(this.jobState) >= 0; },

        /** Money line of the arrival: what the trip cost and what came back. */
        get costText() {
            const j = this.job;
            if (!j || j.spent === null) { return ''; }
            return fmtSol(j.spent);
        },
        get refundText() {
            const j = this.job;
            return j && j.refund ? fmtSol(j.refund) : '';
        },
        get refundUrl() { return this.job && this.job.refundSig ? explorerTxUrl(this.config && this.config.solana, this.job.refundSig) : ''; },
        get depositUrl() {
            const sig = this.pay.signature || (this.crossing && this.crossing.signature) || (this.job && this.job.depositSig) || '';
            return sig && !this.mock ? explorerTxUrl(this.config && this.config.solana, sig) : '';
        },

        /** Rows of the arrival list: Flovatars, each followed by the Flobits it wears, then loose Flobits. */
        get arrivals() {
            const rows = [];
            if (this.job && this.job.items.length) {
                const items = this.job.items;
                const row = (it, rider) => ({
                    key: it.key, kind: it.kind, name: it.name, image: it.image, rider, status: it.status, error: it.error,
                    link: it.asset ? explorerUrl(this.config && this.config.solana, it.asset) : '',
                    // rehearsal: the original stays on Flow mainnet (flovatar.com); worn Flobits have no page of their own
                    flowLink: REHEARSAL && !rider ? this.flowItemUrl(it.kind, it.flowId) : '',
                    sub: rider ? 'Travels with ' + (it.hostKind === 3 ? 'Flobot #' : 'Flovatar #') + it.equippedIn : (it.kind === 'dust' ? 'ĐUST, released on Solana' : KIND_LABEL[it.kind][0] + ' #' + it.flowId),
                });
                const riders = items.filter((it) => it.equippedIn !== null);
                const used = new Set();
                const hosts = {flovatar: 1, flobot: 3};
                items.filter((it) => it.equippedIn === null && it.kind === 'flovatar').forEach((f) => {
                    rows.push(row(f, false));
                    riders.filter((r) => r.hostKind === 1 && r.equippedIn === f.flowId).forEach((r) => { used.add(r.key); rows.push(row(r, true)); });
                });
                const loose = items.filter((it) => it.equippedIn === null && it.kind !== 'flovatar');
                loose.filter((b) => b.kind === 'flobot').forEach((b) => {
                    rows.push(row(b, false));
                    riders.filter((r) => r.hostKind === hosts.flobot && r.equippedIn === b.flowId).forEach((r) => { used.add(r.key); rows.push(row(r, true)); });
                });
                riders.filter((r) => !used.has(r.key)).forEach((r) => rows.push(row(r, true)));
                loose.filter((b) => b.kind !== 'flobot').forEach((b) => rows.push(row(b, false)));
                return rows;
            }
            ((this.crossing && this.crossing.travellers) || []).forEach((t) => {
                rows.push({key: t.kind + ':' + t.id, kind: t.kind, name: t.name, image: t.image, rider: false, status: 'queued', error: '', link: '', sub: t.kind === 'dust' ? 'ĐUST' : (KIND_LABEL[t.kind] || KIND_LABEL.flobit)[0] + ' #' + t.id});
                (t.riders || []).forEach((r, i) => rows.push({key: t.kind + ':' + t.id + ':r' + i, kind: 'flobit', name: r.name, image: r.image, rider: true, status: 'queued', error: '', link: '', sub: 'Travels with Flovatar #' + t.id}));
            });
            return rows;
        },

        statusText(status) {
            return {queued: 'In the portal', minting: 'Arriving…', done: 'Arrived', failed: 'Held up'}[status] || 'In the portal';
        },

        // ------------------------------------------------------------------ history

        async loadHistory() {
            const flow = this.flow.addr;
            const solana = this.sol.payer;
            // crossings sent to another address are filed under that address
            const other = this.sol.useOther && isSolanaAddress(this.sol.other) && String(this.sol.other).trim() !== solana ? String(this.sol.other).trim() : '';
            if (!this.api || (!flow && !solana)) { this.history = []; this.historyState = 'idle'; return; }
            const token = ++this.historyToken;
            if (!this.history.length) { this.historyState = 'loading'; }
            const ask = (params) => this.api.history(params).then((rows) => ({rows})).catch((error) => ({error}));
            const answers = await Promise.all([flow ? ask({flow}) : null, solana ? ask({solana}) : null, other ? ask({solana: other}) : null].filter(Boolean));
            if (token !== this.historyToken) { return; }
            const good = answers.filter((a) => a.rows);
            if (!good.length) { this.historyState = 'down'; return; }
            this.history = mergeHistory(...good.map((a) => a.rows));
            this.historyState = 'ok';
        },

        historyDate(row) {
            if (!row.time) { return ''; }
            try {
                return new Date(row.time).toLocaleString(undefined, {day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit'});
            } catch (e) { return ''; }
        },
        historyLabel(row) {
            // paid and already sent from here (or seen by the service): the Flow transaction is being checked
            const sent = !!row.txId || !!(this.crossing && this.crossing.job === row.job && this.crossing.txId);
            const labels = REHEARSAL ? {...STATE_LABEL, ...REHEARSAL_STATE_LABEL} : STATE_LABEL;
            if (sent && (row.state === 'funded' || row.state === 'quoted')) { return labels.verifying; }
            return labels[row.state] || labels.verifying;
        },
        historyAction(row) { return row.state === 'awaiting_payment' ? 'Pay to complete' : 'Open'; },
        get canOpenHistory() { return ['wallet', 'confirming'].indexOf(this.pay.status) < 0 && this.tx.status !== 'wallet' && this.tx.status !== 'pending'; },
        openHistory(row) {
            if (!this.canOpenHistory) { return; }
            const saved = readStore().crossing;
            this.openCrossing(row.job, saved && saved.job === row.job ? saved : null);
        },

        // ------------------------------------------------------------------ view helpers

        short(addr) { return shortAddr(addr); },
        sol9(lamports) { return fmtSol(lamports); },
        // (rehearsal: there is no Flow transaction, the page never links one)
        flowTxUrl(txId) { return REHEARSAL ? '' : (BOOT.flowscan || 'https://www.flowscan.io') + '/tx/' + txId; },
        /** "View on Flow" for an item of the Portal's Flow network (rehearsal: flovatar.com, mainnet). */
        flowItemUrl(kind, id) {
            const base = BOOT.flowSite || '';
            const path = {flovatar: '/flovatars/', flobit: '/components/', island: '/components/', fub: '/components/', flobot: '/flobots/', collectible: '/collectibles/'}[kind];
            return base && path && /^\d{1,20}$/.test(String(id)) ? base + path + id : '';
        },
        exitDemoUrl() { return window.location.pathname; },
        demoUrl() { return window.location.pathname + '?mock=1'; },

        canGoto(n) {
            if (this.locked) { return false; }
            if (n === 1) { return true; }
            if (n === 2) { return !!this.sol.payer; }
            if (n === 3) { return !!this.sol.payer && this.plan.count > 0 && (!REHEARSAL || (this.proved && !this.gateClosed)); }
            return false;
        },
        goto(n) {
            if (n === this.step || !this.canGoto(n)) { return; }
            if (n === 3) { this.toSummary(); return; }
            this.step = n;
            this.focusStep(n);
        },
        stepState(n) {
            if (n === this.step) { return 'active'; }
            if (n < this.step) { return 'done'; }
            return 'todo';
        },
        focusStep(n) {
            this.$nextTick(() => {
                const el = this.$root.querySelector('[data-step="' + n + '"]');
                if (!el) { return; }
                // on phones the portal bar is pinned to the top from step 2 on: land just below it
                const bar = !this.wide && this.step > 1 && this.$refs.stage ? this.$refs.stage.offsetHeight : 0;
                const top = el.getBoundingClientRect().top - bar;
                if (top < 0 || top > window.innerHeight * 0.5) {
                    const reduce = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
                    // never past the end of this page's own content: under the site's navigation a footer follows it,
                    // and scrolling into the footer would push the pinned portal out of sight
                    const end = Math.max(0, window.scrollY + this.$root.getBoundingClientRect().bottom - this.viewBottom());
                    window.scrollTo({top: Math.min(window.scrollY + top - 12, end), behavior: reduce ? 'auto' : 'smooth'});
                }
            });
        },

        /**
         * The page's content gets shorter (a step closes, a list empties) while its end is at the bottom of the window:
         * stay at its end. A browser does this by itself when the content is the end of the document; under the site's
         * navigation a footer follows, which would slide into view and push the pinned portal out of sight. A holder who
         * scrolled to the footer on purpose is left there.
         */
        /** Bottom of the usable window: above the fixed environment bar of test deployments. */
        viewBottom() {
            const bar = document.getElementById('env-banner');
            return window.innerHeight - (bar ? bar.offsetHeight : 0);
        },
        holdPageEnd() {
            if (typeof ResizeObserver !== 'function') { return; }
            let height = this.$root.offsetHeight;
            new ResizeObserver(() => {
                const now = this.$root.offsetHeight;
                const shrunk = height - now;
                height = now;
                if (shrunk <= 0) { return; }
                const bottom = this.$root.getBoundingClientRect().bottom;
                const edge = this.viewBottom();
                if (bottom < edge && bottom + shrunk >= edge - 1 && window.scrollY > 0) {
                    window.scrollBy({top: bottom - edge, behavior: 'instant'});
                }
            }).observe(this.$root);
        },

        /**
         * The portal scene. The WebGL porthole (porthole.js, its own chunk) when the browser can draw it; otherwise, and
         * whenever its context is lost, the flat ring of the stylesheet with the 2D sparks (scene.js). `?gl=0` forces the
         * flat ring. The gate carries `is-gl-wait` (nothing drawn yet) from the markup, then `is-gl` or neither.
         */
        bootScene() {
            // (a page cached before the porthole existed has neither ref: it keeps the flat ring)
            const gate = this.$refs.gate || this.$root.querySelector('.pt-gate'), canvas = this.$refs.gl;
            let flatScene = null, porthole = null;
            this.scene = {setPhase() {}, burst() {}, destroy() {}};
            const flat = () => {
                gate.classList.remove('is-gl', 'is-gl-wait');
                if (!flatScene) { flatScene = createScene(this.$refs.sparks); }
                this.scene = flatScene;
                flatScene.setPhase(this.phase);
            };
            const live = () => {
                if (flatScene) { flatScene.destroy(); flatScene = null; }
                this.scene = porthole;
                porthole.setPhase(this.phase);
                gate.classList.remove('is-gl-wait');
                gate.classList.add('is-gl');
            };
            const supported = !!(canvas && (window.WebGL2RenderingContext || window.WebGLRenderingContext));
            if (!supported || QUERY.get('gl') === '0') { flat(); return; }
            import(/* webpackChunkName: "portal-gl" */ './porthole.js').then(({createPorthole}) => {
                porthole = createPorthole(canvas, {gate, span: 2.5, onLost: flat, onRestored: live});
                if (porthole) { live(); } else { flat(); }
            }).catch(flat);
        },

        /** What the scene shows: idle | locked | ready | crossing | arriving | arrived */
        get phase() {
            if (this.step === 4) {
                if (this.arrived) { return 'arrived'; }
                if (this.notSent) { return 'ready'; }
                if (this.stuck || this.needsPayment) { return 'locked'; }
                return this.job && (['minting', 'refunding'].indexOf(this.job.state) >= 0 || this.progress.done > 0) ? 'arriving' : 'crossing';
            }
            if (this.tx.status === 'pending') { return 'crossing'; }
            if (this.plan.count > 0 && this.step >= 2) { return 'ready'; }
            return this.sol.payer ? 'locked' : 'idle';
        },

        get phaseText() {
            return {
                idle: 'The portal is waiting for a destination',
                locked: this.step === 4 ? 'The portal is holding this crossing' : 'Destination locked. Who is travelling?',
                ready: this.plan.count + (this.plan.count === 1 ? ' traveller' : ' travellers') + ' at the gate',
                crossing: 'Crossing…',
                arriving: this.progress.done + ' of ' + this.progress.total + ' arrived',
                arrived: 'Everyone made it across',
            }[this.phase];
        },

        /** Travellers around the ring: at the gate (wait), inside the portal (in), out on the Solana side (out). */
        get orbiters() {
            let list = [];
            if (this.step === 4 || this.tx.status === 'pending') {
                const jobItems = this.job ? this.job.items.filter((it) => it.equippedIn === null) : [];
                const inside = this.notSent ? 'wait' : 'in';
                if (jobItems.length) {
                    list = jobItems.map((it) => ({key: kindOf(it.kind) + ':' + it.flowId, image: it.image, kind: it.kind, state: it.status === 'done' ? 'out' : inside}));
                } else {
                    list = ((this.crossing && this.crossing.travellers) || []).map((t) => ({key: t.kind + ':' + t.id, image: t.image, kind: t.kind, state: inside}));
                }
            } else if (this.step >= 2) {
                const p = this.plan;
                list = [...p.flovatars, ...p.flobits].map((c) => ({key: c.kind + ':' + c.id, image: c.image, kind: c.kind, state: 'wait'}));
            }
            // waiting on the Flow side (an arc on the left of the ring), arriving on the Solana side (the mirrored arc)
            const shown = list.slice(0, this.orbitMax);
            const n = shown.length;
            const gap = n > 1 ? Math.min(this.wide ? 30 : 22, (this.wide ? 112 : 80) / (n - 1)) : 0;
            return shown.map((o, i) => {
                const offset = (i - (n - 1) / 2) * gap;
                return {...o, index: i, angle: Math.round(180 + offset), out: Math.round(-offset)};
            });
        },
        get orbitMax() { return this.wide ? 9 : 5; },
        get orbitExtra() {
            const total = (this.step === 4 || this.tx.status === 'pending')
                ? ((this.job && this.job.items.filter((it) => it.equippedIn === null).length) || ((this.crossing && this.crossing.travellers) || []).length)
                : this.plan.count;
            return Math.max(0, total - this.orbitMax);
        },
    };
}

document.addEventListener('alpine:init', () => {
    window.Alpine.data('portal', portal);
});
