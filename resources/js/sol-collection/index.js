/**
 * Collection page of the Solana host (docs/SOLANA-SITE.md §Collection page). The page is testnet's Flow collection page
 * (resources/views/collection.blade.php, Alpine `collectionData` of resources/js/app/collection.js, registered through
 * chainData). This module installs the `collectionData` chain mixin (window.FlovatarChainMixins, read when app.js
 * registers the component): same UI, the data and the actions swapped for Solana —
 *   data      GET /sol/api/collection/{address} (server indexes + server RPC) → the Flow shapes (./adapter.mjs)
 *   ĐUST      balances of the site's mint (+ the devnet test mint) through the site's RPC proxy (POST /sol/rpc), never a
 *             public RPC from the browser; Daily / Earned ĐUST = the builders program's drip for the wallet's Flovatars
 *   claim     Claim ĐUST = claim_drip for up to DRIP_PER_TX Flovatars in ONE transaction (idempotent ĐUST account
 *             first), signed by window.FlovatarWallet (send.mjs: fresh blockhash, our CU price, one wallet request,
 *             /sol/api/send relay); "Paid N of M days" from the DripClaimed events
 *   airdrops  Flow's Inbox airdrops have no Solana counterpart: 0, button disabled, note in the page
 *   send      Send ĐUST = Token-2022 transfer of the site's mint through the wallet relay (/sol/api/wallet/send)
 *   packs     the Flow pack modal; "Open pack" = open_pack (sol-packs) with the Portal's contents
 * Flow host: nothing here runs (no window.SOL_SITE.collection), the Flow component is unchanged.
 */
import * as web3 from '@solana/web3.js';
import {toFlowShapes, dustNumber, dripPlan, dripUnits, nextDrip, claimError, DRIP_PER_TX} from './adapter.mjs';
import * as B from '../sol-builders/tx.mjs';
import {configPda} from '../sol-site/tx.mjs';
import {run, accountData, explorer} from '../sol-site/client.mjs';
import {wallet, addressOf, requireWallet} from '../sol-site/wallet.mjs';
import {createProxyRpc, readBalances, formatUnits, parseUnits} from '../sol-wallet/balances.mjs';
import {buildTokenTransfer, createWalletRelay, recipientProblem} from '../sol-wallet/transfer.mjs';
import {buildOpenPackTx} from '../sol-packs/tx.mjs';

const ccfg = () => ((window.SOL_SITE || {}).collection) || null;
const fire = (name, detail = {}) => window.dispatchEvent(new CustomEvent(name, {detail}));
const proxy = () => createProxyRpc('/sol/rpc');
const fmtDate = (unix) => new Date(unix * 1000).toLocaleString(undefined, {dateStyle: 'medium', timeStyle: 'short'});

async function getJson(url) {
    const res = await fetch(url, {headers: {Accept: 'application/json'}, credentials: 'same-origin'});
    const body = await res.json().catch(() => null);
    if (!res.ok) { throw new Error((body && (body.message || body.error)) || ('HTTP ' + res.status)); }
    return body;
}

/** The v2 layout's loader + error modal around one wallet action (same events as the Flow actions). */
async function act(label, fn) {
    fire('loading-start', {kind: 'work', label});
    try {
        const out = await fn((msg) => fire('loading-progress', {label: msg}));
        fire('loading-completed');
        return out;
    } catch (e) {
        fire('loading-completed');
        fire('transaction-error', {message: claimError(e)});
        return null;
    }
}

/** [idempotent ĐUST account of the owner, claim_drip × ids]: one transaction claims several Flovatars (payer = owner). */
export function dripIxs({program, owner, ids, dustMint}) {
    return [B.createAtaIdempotentIx({payer: owner, owner, mint: dustMint}),
        ...ids.map((id) => B.claimDripIx({program, payer: owner, owner, flovatarId: id, dustMint}))];
}

export function collectionMixin(base) {
    return {
        ...base,
        solMe: null,
        solLoaded: false,
        solError: '',
        solIslands: [],
        solFuns: [],
        solDrip: null,
        solDust: [],
        solDustExtra: [],
        solPackInfo: {},
        solClaim: {busy: false, text: '', sig: ''},
        init() {
            base.init.call(this);
            const sync = (s) => { this.solMe = (s && s.address) || addressOf(wallet()); };
            window.addEventListener('sol-wallet-change', (e) => sync(e.detail));
            sync(null);
            // the Flow pack modal's "Open pack" button calls window.openPack(id)
            window.openPack = (id) => this.solOpenPack(id);
        },
        // x-init of the Flow view: initCollection($dispatch, address, name, dustEnabled) — this one reads Solana
        initCollection(dispatch) {
            window.dispatch = dispatch;
            this.solLoad(false);
            this.solBalances();
        },
        async solLoad(fresh) {
            const c = ccfg();
            if (!c) { return; }
            try {
                const data = await getJson(c.api + (fresh ? '?fresh=1' : ''));
                const s = toFlowShapes(data, window.templates || this.templates);
                this.solPackInfo = s.packInfo;
                this.solIslands = s.islands;
                this.solFuns = s.funs;
                this.solDrip = data.drip || null;
                this.loadCollectionsFlovatar({flovatars: s.flovatars});
                this.loadCollectionsFlovatarSale({flovatarSales: s.flovatarSales});
                this.loadCollectionsFlobot({flobots: s.flobots});
                this.loadCollectionsFlobotSale({flobotSales: s.flobotSales});
                this.loadCollectionsCollectible({collectibles: s.collectibles});
                this.componentSalesTemp = s.componentSales;
                this.loadCollectionsComponent({components: s.components});
                this.loadCollectionsPack({packs: s.packs});
                this.solError = (data.errors || []).length ? 'Part of this wallet could not be read right now. Reload in a moment.' : '';
            } catch (e) {
                this.solError = 'Solana is not answering right now. Try again in a moment.';
            }
            this.solLoaded = true;
        },
        async solBalances() {
            const c = ccfg();
            if (!c || !c.dust || !c.dust.length) { return; }
            try {
                const b = await readBalances(proxy(), this.address, c.dust, {withOthers: false});
                this.solDust = b.dust.map((t) => ({...t, text: formatUnits(t.amount, t.decimals, {maxFrac: 2})}));
                this.solDustExtra = this.solDust.filter((t) => !t.primary);
            } catch (e) { /* the box keeps Đ 0.00 */ }
        },

        // ---------------------------------------------------------------------------------------- Flow hooks, Solana side
        isCollectionOwner() { return !!this.solMe && this.solMe === this.address; },
        currentAddressCollection() { return this.solMe; },
        isDapperWallet() { return false; },
        loggedIn() { return !!this.solMe; },
        hasParentAccount() { return false; },
        hasChildAccounts() { return false; },
        refreshFlowWallet() { return Promise.resolve(null); },
        refreshClaimables() { return this.solLoad(true); },
        loadRewindPacks() {},
        getSportvatarCodes() {},
        dustBalance() {
            const p = this.solDust.find((t) => t.primary);
            return p ? dustNumber(p.amount) : 0;
        },
        dailyDust() { return this.solDrip ? dustNumber(this.solDrip.per_day_e8) : 0; },
        totalDust() { return this.solDrip ? dustNumber(this.solDrip.claimable_e8) : 0; },
        airdropFlobits() { return 0; },
        isComponentUpgradableFlobit() { return false; },
        getComponentMint(component) {
            const m = component.metadata ? component.metadata.mint : component.mint;
            const max = this.getMaxMintable(component.metadata ? component.metadata.templateId : component.templateId);
            return m ? '# ' + m + ' / ' + max : '#' + component.id;
        },
        packType(pack) { const i = this.solPackInfo[String(pack)]; return i ? i.type : 'standard'; },
        solExplorer(sig) { return explorer('tx', sig); },
        solClaimText() {
            if (this.solClaim.text) { return this.solClaim.text; }
            if (!this.isCollectionOwner() || !this.solDrip) { return ''; }
            const c = ccfg();
            if (!c || !c.claim) { return Object.keys(this.solDrip.flovatars || {}).length ? 'ĐUST claims open on this network once the builders program is live.' : ''; }
            if (!dripPlan(this.solDrip).length) {
                const next = nextDrip(this.solDrip);
                return next ? 'Your next ĐUST can be claimed from ' + fmtDate(next) + '.' : '';
            }
            return '';
        },

        // ---------------------------------------------------------------------------------------- Claim ĐUST (drip)
        claimAllDustWithIds() { return this.solClaimDrip(); },
        async solClaimDrip() {
            const c = ccfg();
            if (this.solClaim.busy || !this.isCollectionOwner()) { return; }
            if (!c || !c.claim || !c.dripProgram) { this.solClaim = {busy: false, sig: '', text: 'ĐUST claims open on this network once the builders program is live.'}; return; }
            const plan = dripPlan(this.solDrip);
            if (!plan.length) { this.solClaim = {busy: false, sig: '', text: this.solClaimText() || 'Nothing to claim yet: the drip pays once more than a day has passed.'}; return; }
            const batch = plan[0];
            const me = this.solMe;
            const program = c.dripProgram;
            this.solClaim = {busy: true, sig: '', text: ''};
            const sig = await act('Claiming ĐUST', async (say) => {
                const cfgBytes = await accountData(configPda(program).toBase58());
                if (!cfgBytes) { throw new Error('The ĐUST drip is not open on this network yet.'); }
                const dustMint = B.decodeConfig(cfgBytes).dustMint;
                return run(dripIxs({program, owner: me, ids: batch.ids, dustMint}), dripUnits(batch.ids.length), say, B.BUILDER_ERRORS);
            });
            if (!sig) { this.solClaim = {busy: false, sig: '', text: ''}; return; }
            const rest = plan.slice(1).reduce((n, p) => n + p.ids.length, 0);
            const n = batch.ids.length;
            this.solClaim = {busy: false, sig, text: 'Claimed Đ ' + window.formatPrice(dustNumber(batch.amount_e8)) + ' for ' + n + (n === 1 ? ' Flovatar.' : ' Flovatars.')
                + (rest ? ' ' + rest + ' more ' + (rest === 1 ? 'Flovatar has' : 'Flovatars have') + ' ĐUST waiting: press Claim again (up to ' + DRIP_PER_TX + ' per transaction).' : '')};
            this.solPaidNote(sig, batch);
            fire('sol-wallet-balances-stale');
            setTimeout(() => { this.solLoad(true); this.solBalances(); }, 2500);
        },
        /** Spec v1.2: a claim bigger than what's left of the day's cap pays the whole days that fit: say so. */
        async solPaidNote(sig, batch) {
            const want = {};
            const rows = (this.solDrip && this.solDrip.flovatars) || {};
            for (const id of batch.ids) { want[id] = Number((rows[id] && rows[id].days) || 0); }
            for (let i = 0; i < 4; i++) {
                try {
                    const d = await getJson('/sol/api/drip-claimed/' + encodeURIComponent(sig));
                    const ev = (d.events || []).filter((e) => want[String(e.flow_id)] !== undefined);
                    if (ev.length) {
                        const short = ev.filter((e) => e.days < want[String(e.flow_id)]);
                        if (short.length && this.solClaim.sig === sig) {
                            this.solClaim = {...this.solClaim, text: this.solClaim.text + ' Today\u2019s ĐUST cap was reached: ' + short.map((e) => '#' + e.flow_id + ' got ' + e.days + ' of ' + want[String(e.flow_id)] + ' days').join(', ') + '; claim the rest tomorrow.'};
                        }
                        return;
                    }
                } catch (e) { /* the transaction link stays */ }
                await new Promise((r) => setTimeout(r, 1500));
            }
        },

        // ---------------------------------------------------------------------------------------- Send ĐUST
        async sendDust() {
            const c = ccfg();
            const t = this.solDust.find((x) => x.primary) || (c && c.dust && c.dust[0]);
            const to = String(this.sendDustAddress || '').trim();
            const problem = !this.isCollectionOwner() ? 'Connect this wallet to send its ĐUST.'
                : (!c || !c.send ? 'Sending ĐUST is not available on this site.' : (!t ? 'No ĐUST mint on this network.' : recipientProblem(web3, this.solMe, to, {token: true})));
            const amount = t ? parseUnits(String(this.sendDustAmount), t.decimals) : null;
            if (problem || amount === null || (t.amount !== undefined && BigInt(t.amount) < amount)) {
                fire('transaction-error', {message: problem || (amount === null ? 'Type an amount above 0.' : 'This wallet holds only ' + t.text + ' ' + t.label + '.')});
                return;
            }
            const me = this.solMe;
            const relay = createWalletRelay({rpc: proxy(), sendUrl: c.send.send, simulateUrl: c.send.simulate});
            const sig = await act('Sending ĐUST', (say) => requireWallet().signAndSend(({blockhash}) => buildTokenTransfer(web3, {from: me, to, mint: t.mint, amount, decimals: t.decimals, blockhash}),
                {relay, onStatus: (stage, text) => say(text)}));
            if (sig) { this.sendDustAmount = 0; this.sendDustAddress = ''; fire('sol-wallet-balances-stale'); setTimeout(() => this.solBalances(), 2000); }
        },

        // ---------------------------------------------------------------------------------------- packs
        async solOpenPack(packId) {
            const info = this.solPackInfo[String(packId)];
            const me = this.solMe;
            const ok = await act('Opening your pack', async () => {
                if (!info || !this.isCollectionOwner()) { throw new Error('Connect the wallet that holds this pack.'); }
                const d = await getJson('/sol/api/pack-open/' + encodeURIComponent(packId));
                if (d.owner && d.owner !== me) { throw new Error('This pack belongs to another wallet.'); }
                fire('pack-opening-started');
                return requireWallet().signAndSend(({blockhash}) => buildOpenPackTx(web3, {program: info.program, owner: me, packId: d.pack_id, items: d.items, salt: d.salt, blockhash}));
            });
            if (!ok) { this.hidePackOpenBtn = false; this.showPackAnimation = false; return; }
            fire('pack-opened');
            await this.solLoad(true);
        },
    };
}

if (typeof window !== 'undefined' && ccfg()) {
    window.FlovatarChainMixins = Object.assign(window.FlovatarChainMixins || {}, {collectionData: collectionMixin});
}
