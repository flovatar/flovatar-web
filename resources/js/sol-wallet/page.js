/**
 * /wallet of the Solana host (resources/views/sol-wallet/page.blade.php, docs/SOLANA-SITE.md §Wallet page): address +
 * QR, SOL / ĐUST / other token balances, item counts, Add SOL, Send SOL, Send ĐUST, Export key (email account).
 * Built to public/js/sol-wallet-page.js, loaded before app.js on that page only. Reads go through the /sol/rpc proxy,
 * sends are built here, simulated through POST /sol/api/wallet/simulate, signed in the wallet and broadcast through the
 * narrow wallet relay (POST /sol/api/wallet/send, App\Chain\Solana\WalletSendGuard) by FlovatarWallet.signAndSend
 * (send.mjs: fresh blockhash right before the wallet, re-broadcast until confirmed). web3.js is a lazy chunk.
 */
import {createProxyRpc, readBalances, formatSol, formatUnits, parseUnits, itemCounts} from './balances.mjs';
import {buildSolTransfer, buildTokenTransfer, associatedTokenAddress, recipientProblem, sendCost, solSendProblem,
    createWalletRelay, simulationText, SIGNATURE_FEE, TOKEN_2022_ACCOUNT_SIZE} from './transfer.mjs';

const W = () => window.FlovatarWallet;
const KIT = () => (window.SOL_WALLET && window.SOL_WALLET.kit) || {};
const web3 = () => import(/* webpackChunkName: "sol-web3" */ '@solana/web3.js');
const shortKey = (k) => (k ? String(k).slice(0, 4) + '\u2026' + String(k).slice(-4) : '');

function friendly(e) {
    const m = String((e && e.message) || e || '');
    if (/User rejected|rejected the request|declined|cancell?ed|denied|closed/i.test(m)) { return 'You cancelled in your wallet. Nothing was sent.'; }
    if (/insufficient lamports|insufficient funds|no record of a prior credit/i.test(m)) { return 'Not enough SOL in this wallet for this send and its fee.'; }
    if (/refused/i.test(m)) { return 'The site refused to send this transaction (' + m.replace(/^refused:\s*/, '') + '). Nothing was sent.'; }
    return m.length > 240 ? m.slice(0, 240) + '\u2026' : m;
}

function solWalletPage() {
    return {
        address: '', signedIn: false, walletName: '', walletKind: '', canSign: false, canExport: false,
        loading: false, error: '', loadedAt: 0,
        sol: '0', dust: [], others: [], items: [], itemsError: '',
        copied: false,
        send: {open: false, kind: 'sol', mint: '', to: '', amount: '', step: 'form', problem: '', busy: '', status: '', error: '', sig: '', review: null},
        exportError: '',
        init() {
            const apply = (s) => {
                const was = this.address;
                this.address = (s && s.address) || '';
                this.signedIn = !!(s && s.signedIn);
                this.walletName = s && s.wallet ? s.wallet.name : '';
                this.walletKind = s && s.wallet ? s.wallet.kind : '';
                this.canSign = !!(s && s.wallet);
                this.canExport = !!(W() && W().canExport);
                if (this.address && this.address !== was) { this.load(); }
                if (!this.address) { this.sol = '0'; this.dust = []; this.others = []; this.items = []; }
            };
            const boot = () => {
                apply(W().snapshot());
                W().on('change', apply);
                W().ready.then((s) => apply(s || W().snapshot()));
            };
            if (W()) { boot(); } else { window.addEventListener('DOMContentLoaded', () => W() && boot()); }
            window.addEventListener('sol-wallet-balances-stale', () => { if (this.address) { setTimeout(() => this.load(), 800); } });
        },
        get rpc() { return createProxyRpc(KIT().rpc || '/sol/rpc'); },
        get solText() { return formatSol(this.sol); },
        get explorer() { return this.address && W() ? W().explorerAddress(this.address) : '#'; },
        get qr() { return this.address && KIT().qr ? KIT().qr + this.address + '.svg' : ''; },
        get collection() { return this.address ? '/collection/' + this.address : '#'; },
        get transactions() { return this.address && KIT().transactions ? KIT().transactions + this.address : ''; },
        get canFund() { return !!(KIT().funding && KIT().funding.mode !== 'off'); },
        get tokens() { return (KIT().tokens || []); },
        shortKey,
        formatSolText: (v) => formatSol(v, {maxFrac: 9}),
        tokenExplorer(mint) { return W() ? W().explorerAddress(mint) : '#'; },
        async load() {
            const address = this.address;
            if (!address || this.loading) { return; }
            this.loading = true;
            this.error = '';
            try {
                const out = await readBalances(this.rpc, address, this.tokens, {withOthers: true});
                if (address !== this.address) { return; }
                this.sol = out.sol;
                this.dust = out.dust.map((t) => ({...t, text: formatUnits(t.amount, t.decimals, {maxFrac: 4})}));
                this.others = out.others.map((t) => ({...t, text: formatUnits(t.amount, t.decimals, {maxFrac: 6}), programName: t.program === 'TokenzQdBNbLqP5VEhdkAS6EPFLC1PHnBqCXEpPxuEb' ? 'Token-2022' : 'SPL Token'}));
                this.loadedAt = Date.now();
            } catch (e) {
                this.error = 'Your balances could not be read right now. Try again in a moment.';
            } finally {
                this.loading = false;
            }
            if (KIT().items) {
                try {
                    const r = await fetch(KIT().items + address, {headers: {Accept: 'application/json'}, credentials: 'same-origin'});
                    const data = r.ok ? await r.json() : null;
                    this.items = data ? itemCounts(data, KIT().kinds || {}) : [];
                    this.itemsError = data ? '' : 'Your items could not be read right now.';
                } catch (e) { this.itemsError = 'Your items could not be read right now.'; }
            }
        },
        copy() {
            if (navigator.clipboard && this.address) {
                navigator.clipboard.writeText(this.address).then(() => { this.copied = true; setTimeout(() => { this.copied = false; }, 1500); }).catch(() => {});
            }
        },
        connect() { if (W()) { W().connect().catch(() => null); } },
        async verify() { try { await W().signIn(); } catch (e) { this.error = friendly(e); } },
        addSol() { if (W()) { W().addSol({}); } },
        async exportKey() {
            this.exportError = '';
            try { await W().exportKey(); } catch (e) { this.exportError = friendly(e) || 'The export window could not open.'; }
        },

        // ---- send
        openSend(kind, mint = '') {
            if (!this.canSign) { this.connect(); return; }
            this.send = {open: true, kind, mint: mint || (kind === 'token' && this.dust[0] ? this.dust[0].mint : ''), to: '', amount: '', step: 'form', problem: '', busy: '', status: '', error: '', sig: '', review: null};
            this.$nextTick(() => { const el = this.$root.querySelector('[data-sol-send=to]'); if (el) { el.focus(); } });
        },
        closeSend() { if (!this.send.busy) { this.send.open = false; } },
        get sendToken() { return this.send.kind === 'token' ? this.dust.find((t) => t.mint === this.send.mint) || null : null; },
        get sendLabel() { return this.send.kind === 'sol' ? 'SOL' : (this.sendToken ? this.sendToken.label : 'ĐUST'); },
        get sendMaxText() { return this.send.kind === 'sol' ? this.solText : (this.sendToken ? this.sendToken.text : '0'); },
        setMax() {
            if (this.send.kind === 'token' && this.sendToken) { this.send.amount = formatUnits(this.sendToken.amount, this.sendToken.decimals, {maxFrac: this.sendToken.decimals, group: false}); return; }
            const left = BigInt(this.sol) - BigInt(SIGNATURE_FEE);
            this.send.amount = left > 0n ? formatUnits(left, 9, {maxFrac: 9, group: false}) : '0';
        },
        /** form → review: checks, recipient's token account, fee, simulation (nothing signed yet) */
        async review() {
            const s = this.send;
            s.problem = ''; s.error = '';
            const lib = await web3();
            const to = String(s.to || '').trim();
            const token = s.kind === 'token';
            const problem = recipientProblem(lib, this.address, to, {token});
            if (problem) { s.problem = problem; return; }
            const decimals = token ? (this.sendToken ? this.sendToken.decimals : 8) : 9;
            const amount = parseUnits(s.amount, decimals);
            if (amount === null) { s.problem = 'Type an amount above 0' + (decimals ? ' (at most ' + decimals + ' decimals).' : '.'); return; }
            s.busy = 'Checking\u2026';
            try {
                await this.load();
                let rent = 0;
                let hasAccount = true;
                if (token) {
                    if (!this.sendToken || BigInt(this.sendToken.amount) < amount) { s.problem = 'This wallet holds only ' + this.sendMaxText + ' ' + this.sendLabel + '.'; return; }
                    const ata = associatedTokenAddress(lib, to, s.mint);
                    const info = await this.rpc.call('getAccountInfo', [ata, {encoding: 'base64', commitment: 'confirmed', dataSlice: {offset: 0, length: 0}}]);
                    hasAccount = !!(info && info.value);
                    if (!hasAccount) { rent = Number(await this.rpc.call('getMinimumBalanceForRentExemption', [TOKEN_2022_ACCOUNT_SIZE])) || 2074080; }
                    const cost = sendCost({kind: 'token', recipientHasAccount: hasAccount, rentLamports: rent});
                    if (BigInt(this.sol) < BigInt(cost)) { s.problem = 'Not enough SOL for the network fee' + (rent ? ' and the recipient\u2019s ĐUST account (' + formatSol(cost) + ' SOL)' : '') + '.'; return; }
                } else {
                    const p = solSendProblem({balance: this.sol, lamports: amount});
                    if (p) { s.problem = p; return; }
                }
                const relay = this.relay();
                const bh = await this.rpc.call('getLatestBlockhash', [{commitment: 'confirmed'}]);
                const tx = this.build(lib, {to, amount, decimals, blockhash: bh.value.blockhash});
                const sim = await relay.simulate(tx.serialize());
                const simProblem = simulationText(sim);
                if (simProblem) { s.problem = simProblem; return; }
                s.review = {to, amount: amount.toString(), decimals, amountText: formatUnits(amount, decimals, {maxFrac: decimals}), label: this.sendLabel,
                    fee: SIGNATURE_FEE, rent, hasAccount, costText: formatSol(sendCost({kind: s.kind, recipientHasAccount: hasAccount, rentLamports: rent}), {maxFrac: 9})};
                s.step = 'review';
            } catch (e) {
                s.problem = friendly(e);
            } finally {
                s.busy = '';
            }
        },
        build(lib, {to, amount, decimals, blockhash}) {
            if (this.send.kind === 'sol') { return buildSolTransfer(lib, {from: this.address, to, lamports: amount, blockhash}); }
            const src = this.sendToken && this.sendToken.accounts && this.sendToken.accounts.length === 1 ? this.sendToken.accounts[0] : null;
            return buildTokenTransfer(lib, {from: this.address, to, mint: this.send.mint, amount, decimals, blockhash, source: src});
        },
        relay() {
            const k = KIT();
            return createWalletRelay({rpc: this.rpc, sendUrl: k.send ? k.send.send : '/sol/api/wallet/send', simulateUrl: k.send ? k.send.simulate : '/sol/api/wallet/simulate'});
        },
        back() { if (!this.send.busy) { this.send.step = 'form'; this.send.review = null; } },
        /** review → the wallet signs → relay → confirmed */
        async confirmSend() {
            const s = this.send;
            const r = s.review;
            if (!r || s.busy) { return; }
            s.error = ''; s.step = 'sending'; s.busy = 'Approve the transaction in your wallet\u2026';
            try {
                const lib = await web3();
                const amount = BigInt(r.amount);
                const sig = await W().signAndSend(({blockhash}) => this.build(lib, {to: r.to, amount, decimals: r.decimals, blockhash}), {
                    relay: this.relay(),
                    onStatus: (stage, text) => { s.busy = text; },
                    onSent: (signature) => { s.sig = signature; },
                });
                s.sig = sig;
                s.step = 'done';
                s.status = 'Sent ' + r.amountText + ' ' + r.label + ' to ' + shortKey(r.to) + '.';
                window.dispatchEvent(new CustomEvent('sol-wallet-balances-stale'));
                this.load();
            } catch (e) {
                s.step = 'review';
                s.error = friendly(e) + (e && e.signature ? '' : '');
            } finally {
                s.busy = '';
            }
        },
        get sendExplorer() { return this.send.sig && W() ? W().explorerTx(this.send.sig) : ''; },
    };
}

document.addEventListener('alpine:init', () => {
    window.Alpine.data('solWalletPage', solWalletPage);
});
