/**
 * ĐUST page of the Solana host, wallet part (resources/views/sol-w1/dust-panel.blade.php, docs/SOLANA-SITE.md §ĐUST):
 * follows the site wallet (window.FlovatarWallet, event `sol-wallet-change`), reads /sol/api/dust/{address} (balance +
 * drip per Flovatar from the index; no RPC from the browser) and, behind SOLANA_BUILDERS, claims a Flovatar's drip
 * with claim_drip (./claim.mjs): blockhash + Config account through the server RPC proxy (/sol/api/rpc), the wallet
 * signs, FlovatarWallet.signAndSend broadcasts through the server relay. Registered on the site's Alpine (alpine:init).
 */


const BOOT = window.SOL_DUST || {};
let web3Promise = null;
const web3 = () => (web3Promise = web3Promise || import(/* webpackChunkName: "sol-web3" */ '@solana/web3.js'));
let claimPromise = null; // ./claim.mjs pulls web3 in through the builders module: loaded on the first claim only
const claimLib = () => (claimPromise = claimPromise || import(/* webpackChunkName: "sol-dust-claim" */ './claim.mjs'));

async function rpc(method, params) {
    const res = await fetch('/sol/api/rpc', {method: 'POST', headers: {'Content-Type': 'application/json', Accept: 'application/json'}, credentials: 'same-origin', body: JSON.stringify({method, params})});
    const data = await res.json().catch(() => null);
    if (!data || data.error) { throw new Error((data && data.error && data.error.message) || 'Solana did not answer. Try again.'); }
    return data.result;
}

function b64bytes(s) {
    const bin = atob(s);
    const out = new Uint8Array(bin.length);
    for (let i = 0; i < bin.length; i++) { out[i] = bin.charCodeAt(i); }
    return out;
}

function solDust() {
    return {
        address: '',
        loading: false,
        error: '',
        data: null,
        busy: '',
        done: {},
        paid: {},
        claimOn: !!BOOT.claim && !!BOOT.program,
        init() {
            const w = window.FlovatarWallet;
            const sync = (s) => {
                const a = (s && s.address) || '';
                if (a !== this.address) { this.address = a; this.load(); }
            };
            window.addEventListener('sol-wallet-change', (e) => sync(e.detail));
            if (w) { sync(w.snapshot()); }
        },
        connect() { if (window.FlovatarWallet) { window.FlovatarWallet.connect().catch(() => null); } },
        async load() {
            this.data = null; this.error = '';
            if (!this.address) { return; }
            this.loading = true;
            const a = this.address;
            try {
                const res = await fetch('/sol/api/dust/' + encodeURIComponent(a), {headers: {Accept: 'application/json'}, credentials: 'same-origin'});
                if (!res.ok) { throw new Error('Could not read your ĐUST (' + res.status + ').'); }
                const d = await res.json();
                if (a === this.address) { this.data = d; }
            } catch (e) {
                this.error = (e && e.message) || String(e);
            } finally {
                this.loading = false;
            }
        },
        async claim(f) {
            if (!this.claimOn || this.busy || !window.FlovatarWallet) { return; }
            this.error = ''; this.busy = f.flow_id;
            try {
                const w3 = await web3();
                const {buildClaimTx, dustMintFromConfig} = await claimLib();
                const program = BOOT.program;
                const cfgPda = w3.PublicKey.findProgramAddressSync([new TextEncoder().encode('config')], new w3.PublicKey(program))[0].toBase58();
                const acc = await rpc('getAccountInfo', [cfgPda, {encoding: 'base64', commitment: 'confirmed'}]);
                if (!acc || !acc.value) { throw new Error('The ĐUST drip is not open on this network yet.'); }
                const dustMint = dustMintFromConfig(w3, b64bytes(acc.value.data[0]));
                const bh = await rpc('getLatestBlockhash', [{commitment: 'confirmed'}]);
                const tx = buildClaimTx(w3, {program, flovatarId: f.flow_id, owner: this.address, payer: this.address, dustMint, blockhash: bh.value.blockhash});
                const sig = await window.FlovatarWallet.signAndSend(tx);
                this.done = {...this.done, [f.flow_id]: sig};
                this.paidNote(f, sig);
                setTimeout(() => this.load(), 2500);
            } catch (e) {
                const m = (e && e.message) || String(e);
                this.error = /reject|cancel/i.test(m) ? 'You cancelled in your wallet. Nothing was sent.'
                    : (/DripCapReached/.test(m) ? 'Today\'s ĐUST drip cap is used up. Try again tomorrow; nothing was charged.'
                        : (/NothingToClaim/.test(m) ? 'Nothing to claim yet: the drip pays once more than a day has passed.' : m));
            } finally {
                this.busy = '';
            }
        },
        /** Spec v1.2: a claim bigger than what's left of the day's cap pays the whole days that fit. Say how many. */
        async paidNote(f, sig) {
            const want = Number(f.drip && f.drip.days) || 0;
            for (let i = 0; i < 4; i++) {
                try {
                    const res = await fetch('/sol/api/drip-claimed/' + encodeURIComponent(sig), {headers: {Accept: 'application/json'}, credentials: 'same-origin'});
                    const d = res.ok ? await res.json() : {events: []};
                    const ev = (d.events || []).find((e) => String(e.flow_id) === String(f.flow_id));
                    if (ev) {
                        this.paid = {...this.paid, [f.flow_id]: ev.days < want ? 'Paid ' + ev.days + ' of ' + want + ' days (today\'s ĐUST cap was reached; claim the rest tomorrow).' : 'Paid ' + ev.days + (ev.days === 1 ? ' day.' : ' days.')};
                        return;
                    }
                } catch (e) { /* the tx page link stays */ }
                await new Promise((r) => setTimeout(r, 1500));
            }
        },
        explorer(sig) { return window.FlovatarWallet ? window.FlovatarWallet.explorerTx(sig) : '#'; },
    };
}

document.addEventListener('alpine:init', () => { window.Alpine.data('solDust', solDust); });
