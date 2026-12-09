/**
 * Flovatar market on Solana: the page's API client (/market/api, SolanaMarketController) and the demo service of
 * `?mock=1` (no wallet, nothing signed or sent; demo listings live in localStorage).
 */
import {relayFromApi} from '../sol-wallet/send.mjs';

export function createApi(base) {
    const call = async (path, body, timeout = 25000) => {
        const ctl = typeof AbortController === 'function' ? new AbortController() : null;
        const timer = ctl ? setTimeout(() => ctl.abort(), timeout) : null;
        let res;
        try {
            res = await fetch(base + path, {method: body === undefined ? 'GET' : 'POST', credentials: 'same-origin', signal: ctl ? ctl.signal : undefined,
                headers: {Accept: 'application/json', ...(body === undefined ? {} : {'Content-Type': 'application/json'})},
                body: body === undefined ? undefined : JSON.stringify(body)});
        } catch (e) {
            const err = new Error('The market service cannot be reached. Check your connection.');
            err.status = 0;
            throw err;
        } finally {
            if (timer) { clearTimeout(timer); }
        }
        let data = null;
        try { data = await res.json(); } catch (e) { data = null; }
        if (!res.ok || !data) {
            const err = new Error((data && data.error) || 'The market service answered ' + res.status + '.');
            err.status = res.status;
            err.logs = data && data.logs;
            throw err;
        }
        return data;
    };
    return {
        isMock: false,
        config: () => call('/config'),
        listings: (fresh) => call('/listings' + (fresh ? '?fresh=1' : '')),
        item: (asset) => call('/item/' + encodeURIComponent(asset)),
        wallet: (address) => call('/wallet/' + encodeURIComponent(address)),
        activity: () => call('/activity'),
        rpc: (method, params) => call('/rpc', {method, params}).then((d) => d.result),
        send: (transaction) => call('/send', {transaction}, 45000),
        artUrl: (asset) => base + '/art/' + encodeURIComponent(asset),
    };
}

/** 10^n as BigInt without `**` (the site's Babel turns `**` into Math.pow, which throws on BigInt). */
export function pow10(n) { let v = 1n; for (let i = 0; i < n; i++) { v *= 10n; } return v; }

/** "1.5" -> 150000000n for 8 decimals; null when not a positive amount with at most `decimals` decimals. */
export function parseAmount(text, decimals) {
    const s = String(text || '').trim().replace(',', '.');
    if (!/^\d+(\.\d+)?$/.test(s)) { return null; }
    const [i, f = ''] = s.split('.');
    if (f.length > decimals) { return null; }
    const v = BigInt(i) * pow10(decimals) + BigInt((f + '0'.repeat(decimals)).slice(0, decimals) || '0');
    return v > 0n ? v : null;
}

/** 160500000n, 8 -> "1.605" (no trailing zeros, thousands separators on the integer part when `group`). */
export function formatAmount(v, decimals, group = false) {
    const n = BigInt(v);
    const base = pow10(decimals);
    const i = n / base;
    let f = (n % base).toString().padStart(decimals, '0').replace(/0+$/, '');
    const is = group ? i.toLocaleString('en-US') : i.toString();
    return f ? is + '.' + f : is;
}

export const DEMO_ADDRESS = 'DemoMarket1F1ovatarDust111111111111111111111';
const KEY = 'flovatar.sol-market.demo.v1';

// real devnet assets used only for their art in the demo
const ART = ['3NqeJT9mEQoVzmaV3B1XZA4nRtqyCDg8XTEnFhxLBCVF', '4gcGxRQuuYuProoBjtRcBF82tDzCKknwYighuXRzHWCB', '8zEpcYh4JMzr78dnJsbPJGio6DZUqpD4wg5Zb8bxavY2'];
function fresh() {
    const seller = 'DemoSe11er1111111111111111111111111111111111';
    const mk = (n, kind, name, art) => ({asset: 'DemoAsset' + String(n).padStart(3, '0') + 'x'.repeat(31), kind, name, flowId: String(n), art, collection: 'demo-' + kind,
        royaltyBps: 500, creators: ['DemoTreasury11111111111111111111111111111111'], attributes: kind === 'flovatar' ? {Rarity: n % 2 ? 'epic' : 'common'} : {Rarity: 'common'}});
    const items = [mk(1, 'flovatar', 'Flovatar #1 · demo', ART[0]), mk(2, 'flovatar', 'Flovatar #2 · demo', ART[1]), mk(3, 'flobit', 'Flobit #72103 · demo', null), mk(4, 'flobit', 'Flobit #14 · demo', null)];
    const forSale = [mk(11, 'flovatar', 'Flovatar #4', ART[2]), mk(12, 'flobit', 'Flobit #49869', null), mk(13, 'flobot', 'Flobot #1', null), mk(14, 'collectible', 'Stardust Collectible #1', null)];
    const listings = forSale.map((it, i) => ({...it, owner: seller, amount: String([1_000_000_000n, 150_000_000n, 25_000_000n, 3_000_000_000n][i]),
        currency: i === 2 ? null : 'DUST', makerBroker: 'DemoTreasury11111111111111111111111111111111', venue: i === 3 ? 'tensor' : 'flovatar', expiry: '0'}));
    return {items: items.map((it) => ({...it, owner: DEMO_ADDRESS})), listings, events: []};
}

export function createMockApi(real, opts = {}) {
    const storage = opts.storage || (typeof window !== 'undefined' ? window.localStorage : null);
    const speed = Math.max(0.2, Number(opts.speed) || 1);
    const pause = (ms) => new Promise((r) => setTimeout(r, ms / speed));
    const read = () => { try { return JSON.parse(storage.getItem(KEY)) || fresh(); } catch (e) { return fresh(); } };
    const write = (s) => { try { storage.setItem(KEY, JSON.stringify(s)); } catch (e) { /* memory only */ } };
    let cfgCache = null;
    const cfg = async () => (cfgCache = cfgCache || await real.config());
    const ev = (s, type, l, extra = {}) => s.events.unshift({type, asset: l.asset, name: l.name, kind: l.kind, price: l.amount, currency: l.currency, signature: 'demo', time: Math.floor(Date.now() / 1000), ...extra});
    return {
        isMock: true,
        config: () => cfg(),
        artUrl: (asset) => real.artUrl(asset),
        async listings() { await pause(200); return {listings: read().listings, updatedAt: Math.floor(Date.now() / 1000)}; },
        async item(asset) {
            await pause(150);
            const s = read();
            const l = s.listings.find((x) => x.asset === asset);
            const i = l || s.items.find((x) => x.asset === asset);
            if (!i) { const e = new Error('unknown item'); e.status = 404; throw e; }
            return {...i, listing: l || null};
        },
        async wallet(address) {
            await pause(250);
            const s = read();
            return {address, balance: 250000000, dust: '52550000000', items: s.items, listings: s.listings.filter((l) => l.owner === address)};
        },
        async activity() { await pause(150); return {events: read().events}; },
        rpc: () => Promise.reject(new Error('demo')),
        send: () => Promise.reject(new Error('the demo never sends')),
        /** {kind: 'list'|'edit'|'delist'|'buy', asset, amount?, currency?} */
        async apply(a) {
            await pause(700);
            const s = read();
            const c = await cfg();
            const cur = a.currency ? (a.currency === 'DUST' ? 'DUST' : c.dust && c.dust.mint) : null;
            if (a.kind === 'list') {
                const i = s.items.findIndex((x) => x.asset === a.asset);
                if (i < 0) { throw new Error('You do not hold this item.'); }
                const l = {...s.items[i], owner: DEMO_ADDRESS, amount: String(a.amount), currency: a.currency ? cur : null, makerBroker: c.treasury, venue: 'flovatar', expiry: '0'};
                s.items.splice(i, 1); s.listings.unshift(l); ev(s, 'list', l);
            } else if (a.kind === 'edit') {
                const l = s.listings.find((x) => x.asset === a.asset && x.owner === DEMO_ADDRESS);
                if (!l) { throw new Error('Not your listing.'); }
                l.amount = String(a.amount); l.currency = a.currency ? cur : null; ev(s, 'edit', l);
            } else if (a.kind === 'delist') {
                const i = s.listings.findIndex((x) => x.asset === a.asset && x.owner === DEMO_ADDRESS);
                if (i < 0) { throw new Error('Not your listing.'); }
                const [l] = s.listings.splice(i, 1);
                s.items.unshift({...l, owner: DEMO_ADDRESS}); ev(s, 'delist', l);
            } else if (a.kind === 'buy') {
                const i = s.listings.findIndex((x) => x.asset === a.asset);
                if (i < 0) { throw new Error('This item is not listed any more.'); }
                const [l] = s.listings.splice(i, 1);
                s.items.unshift({...l, owner: DEMO_ADDRESS}); ev(s, 'buy', l, {from: l.owner, to: DEMO_ADDRESS});
            }
            write(s);
            return {signature: 'demo'};
        },
        reset() { write(fresh()); },
    };
}

const toBase64 = (bytes) => {
    let s = '';
    for (let i = 0; i < bytes.length; i++) { s += String.fromCharCode(bytes[i]); }
    return typeof btoa === 'function' ? btoa(s) : Buffer.from(bytes).toString('base64');
};

/**
 * Send a market transaction with the site wallet (window.FlovatarWallet). With the market's read RPC (`rpcApi`) it goes
 * through FlovatarWallet.signAndSend with the market relay (resources/js/sol-wallet/send.mjs: fresh blockhash right
 * before the wallet, our compute-unit price, one wallet request, /market/api/send with skipPreflight + re-broadcast until confirmed;
 * TxGuard = TCMP only). Without it (older callers): sign, then one broadcast through /market/api/send. A wallet without
 * signTransaction falls back to signAndSend. Resolves with the signature (base58).
 */
export async function sendWithSiteWallet(w, tx, sendApi, rpcApi = null, opts = {}) {
    if (rpcApi && typeof w.signAndSend === 'function' && typeof w.signTransaction === 'function') {
        const out = await w.signAndSend(tx, {...opts, relay: relayFromApi({rpc: rpcApi, send: sendApi}, toBase64)});
        return typeof out === 'string' ? out : out && out.signature;
    }
    if (typeof w.signTransaction === 'function') {
        const signed = await w.signTransaction(tx);
        const bytes = signed instanceof Uint8Array ? signed : (signed && typeof signed.serialize === 'function' ? signed.serialize() : new Uint8Array(signed));
        const out = await sendApi(toBase64(bytes));
        if (!out || !out.signature) { throw new Error((out && out.error) || 'The transaction was not sent.'); }
        return out.signature;
    }
    const out = await w.signAndSend(tx);
    return typeof out === 'string' ? out : out && out.signature;
}
