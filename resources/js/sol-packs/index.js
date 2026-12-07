/**
 * Solana /pack page (resources/views/sol-w1/packs.blade.php, docs/SOLANA-SITE.md §Packs). Follows the site wallet
 * (window.FlovatarWallet, `sol-wallet-change`):
 *  - "Your packs": /sol/api/packs/{address} (read model); Open = /sol/api/pack-open/{id} (salt + contents from the
 *    Portal, checked by the server against the pack's on-chain commitment) → open_pack (./tx.mjs) → the wallet signs →
 *    FlovatarWallet.signAndSend (server relay). The Flobits inside are shown once the transaction is confirmed.
 *  - "Buy packs" (SOLANA_BUILDERS only): /sol/api/pack-sales → buy_pack with max_price = the shown price.
 * Blockhash through the server RPC proxy (/sol/api/rpc); no RPC key in the browser.
 */
import {buildBuyPackTx, buildOpenPackTx} from './tx.mjs';

const BOOT = window.SOL_PACKS || {};
let web3Promise = null;
const web3 = () => (web3Promise = web3Promise || import(/* webpackChunkName: "sol-web3" */ '@solana/web3.js'));

async function getJson(url) {
    const res = await fetch(url, {headers: {Accept: 'application/json'}, credentials: 'same-origin'});
    const data = await res.json().catch(() => null);
    if (!res.ok) { throw new Error((data && data.message) || 'Could not read the packs (' + res.status + ').'); }
    return data;
}

async function blockhash() {
    const res = await fetch('/sol/api/rpc', {method: 'POST', headers: {'Content-Type': 'application/json', Accept: 'application/json'}, credentials: 'same-origin',
        body: JSON.stringify({method: 'getLatestBlockhash', params: [{commitment: 'confirmed'}]})});
    const data = await res.json().catch(() => null);
    if (!data || data.error || !data.result) { throw new Error('Solana did not answer. Try again.'); }
    return data.result.value.blockhash;
}

const cancelled = (e) => /reject|cancel|denied/i.test(String(e && e.message));

export function formatSol(lamports) {
    const n = BigInt(lamports || 0);
    const whole = n / 1000000000n;
    const frac = (n % 1000000000n).toString().padStart(9, '0').replace(/0+$/, '');
    return whole.toString() + (frac ? '.' + frac : '') + ' SOL';
}

export function formatDust(units) {
    const n = BigInt(units || 0);
    const whole = n / 100000000n;
    const frac = (n % 100000000n).toString().padStart(8, '0').replace(/0+$/, '');
    return whole.toLocaleString('en-US') + (frac ? '.' + frac : '') + ' Đ';
}

function solPacks() {
    return {
        address: '',
        loading: false,
        error: '',
        packs: null,
        busy: '',
        opened: {},
        buyOn: !!BOOT.buy,
        sales: null,
        bought: {},
        init() {
            const w = window.FlovatarWallet;
            const sync = (s) => {
                const a = (s && s.address) || '';
                if (a !== this.address) { this.address = a; this.load(); }
            };
            window.addEventListener('sol-wallet-change', (e) => sync(e.detail));
            if (w) { sync(w.snapshot()); }
            if (this.buyOn) { this.loadSales(); }
        },
        connect() { if (window.FlovatarWallet) { window.FlovatarWallet.connect().catch(() => null); } },
        async load() {
            this.packs = null; this.error = '';
            if (!this.address) { return; }
            this.loading = true;
            const a = this.address;
            try {
                const d = await getJson('/sol/api/packs/' + encodeURIComponent(a));
                if (a === this.address) { this.packs = d.packs; }
            } catch (e) {
                this.error = (e && e.message) || String(e);
            } finally {
                this.loading = false;
            }
        },
        async loadSales() {
            try {
                const d = await getJson('/sol/api/pack-sales');
                this.sales = d;
            } catch (e) {
                this.sales = {sales: [], error: (e && e.message) || String(e)};
            }
        },
        async open(p) {
            if (this.busy || !window.FlovatarWallet || !this.address) { return; }
            this.error = ''; this.busy = 'open:' + p.flow_id;
            try {
                const d = await getJson('/sol/api/pack-open/' + encodeURIComponent(p.flow_id));
                if (d.owner && d.owner !== this.address) { throw new Error('This pack belongs to another wallet.'); }
                const w3 = await web3();
                const tx = buildOpenPackTx(w3, {program: BOOT.program, owner: this.address, packId: d.pack_id, items: d.items, salt: d.salt, blockhash: await blockhash()});
                const sig = await window.FlovatarWallet.signAndSend(tx);
                this.opened = {...this.opened, [p.flow_id]: {sig, show: d.show || []}};
                setTimeout(() => this.load(), 3000);
            } catch (e) {
                this.error = cancelled(e) ? 'You cancelled in your wallet. Nothing was sent.' : ((e && e.message) || String(e));
            } finally {
                this.busy = '';
            }
        },
        price(sale) { return BigInt(sale.price_lamports) > 0n ? formatSol(sale.price_lamports) : formatDust(sale.price_dust); },
        canBuy(sale) { return !sale.paused && !sale.reservation && sale.packs.length > 0; },
        async buy(sale) {
            if (this.busy || !window.FlovatarWallet) { return; }
            if (!this.address) { this.connect(); return; }
            const pack = sale.packs.find((x) => !this.bought[x.flow_id]);
            if (!pack) { return; }
            this.error = ''; this.busy = 'buy:' + sale.sale_id;
            try {
                const dust = BigInt(sale.price_dust) > 0n;
                const w3 = await web3();
                const tx = buildBuyPackTx(w3, {program: this.sales.program, buyer: this.address, saleId: sale.sale_id, packId: pack.flow_id,
                    price: dust ? sale.price_dust : sale.price_lamports, dust, treasury: this.sales.treasury, dustMint: this.sales.dust_mint, blockhash: await blockhash()});
                const sig = await window.FlovatarWallet.signAndSend(tx);
                this.bought = {...this.bought, [pack.flow_id]: sig};
                setTimeout(() => { this.load(); this.loadSales(); }, 3000);
            } catch (e) {
                const m = (e && e.message) || String(e);
                this.error = cancelled(e) ? 'You cancelled in your wallet. Nothing was sent.' : (/PriceTooHigh/.test(m) ? 'The price changed. Reload the page to see the new one; nothing was charged.' : m);
            } finally {
                this.busy = '';
            }
        },
        explorer(sig) { return window.FlovatarWallet ? window.FlovatarWallet.explorerTx(sig) : '#'; },
    };
}

document.addEventListener('alpine:init', () => { window.Alpine.data('solPacks', solPacks); });
