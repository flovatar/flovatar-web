/**
 * Browser side of the Solana site's chain access, shared by the owner tools (./index.js) and the builders
 * (../sol-builders/pages.js): the site API (/sol/api: keyed RPC proxy with a method allow-list, the /send relay with
 * TxGuard) and `run()` = build → simulate → wallet signs → relay broadcasts → wait for confirmation.
 * No RPC URL in the page (the keyed URL never leaves the server).
 */
import {buildTx, errorMessage} from './tx.mjs';
import {addressOf, signatureOf, requireWallet} from './wallet.mjs';

const cfg = () => window.SOL_SITE || {};
export const toB64 = (bytes) => { let s = ''; for (let i = 0; i < bytes.length; i++) { s += String.fromCharCode(bytes[i]); } return window.btoa(s); };
export const fromB64 = (s) => Uint8Array.from(window.atob(s), (c) => c.charCodeAt(0));

export async function api(path, opts = {}) {
    const res = await fetch((cfg().api || '/sol/api') + path, {headers: {'Accept': 'application/json', 'Content-Type': 'application/json'}, credentials: 'same-origin', ...opts});
    let body = null;
    try { body = await res.json(); } catch (e) { /* empty */ }
    if (!res.ok && res.status !== 404) { const err = new Error((body && body.error) || ('HTTP ' + res.status)); err.status = res.status; throw err; }
    return body;
}

export async function rpc(method, params) {
    const out = await api('/rpc', {method: 'POST', body: JSON.stringify({method, params})});
    if (out && out.error) { const e = new Error(out.error.message || 'RPC error'); e.data = out.error.data; throw e; }
    return out ? out.result : null;
}

/** Account data (Uint8Array) or null; `slice` = {offset, length}. */
export async function accountData(address, slice = null) {
    const opts = {encoding: 'base64', commitment: 'confirmed'};
    if (slice) { opts.dataSlice = slice; }
    const r = await rpc('getAccountInfo', [String(address), opts]);
    return r && r.value ? fromB64(r.value.data[0]) : null;
}
export async function accountsData(addresses, slice = null) {
    const opts = {encoding: 'base64', commitment: 'confirmed'};
    if (slice) { opts.dataSlice = slice; }
    const r = await rpc('getMultipleAccounts', [addresses.map(String), opts]);
    return (r && r.value ? r.value : []).map((v) => (v ? fromB64(v.data[0]) : null));
}

/**
 * Simulate (no signature check), then ask the wallet to sign, broadcast through the relay, wait for confirmation.
 * `errors` = extra program error messages ({code: text}). Returns the signature.
 */
export async function run(instructions, units, say = () => {}, errors = null) {
    const w = requireWallet();
    const owner = addressOf(w);
    if (!owner) { throw new Error('Connect your wallet first.'); }
    const explain = (s) => {
        const m = String(s).match(/custom program error: 0x([0-9a-f]+)/i) || String(s).match(/"Custom":\s*(\d+)/);
        if (m && errors) { const code = m[0].includes('0x') ? parseInt(m[1], 16) : Number(m[1]); if (errors[code]) { return errors[code]; } }
        return errorMessage(s);
    };
    const units0 = units;
    const make = (blockhash) => buildTx({payer: owner, blockhash, instructions, units: units0});
    const {value: bh} = await rpc('getLatestBlockhash', [{commitment: 'confirmed'}]);
    const tx = make(bh.blockhash);
    say('Checking the transaction…');
    const sim = await rpc('simulateTransaction', [toB64(tx.serialize()), {encoding: 'base64', sigVerify: false, replaceRecentBlockhash: true, commitment: 'confirmed'}]);
    if (sim && sim.value && sim.value.err) {
        const logs = (sim.value.logs || []).join('\n');
        throw new Error(explain(logs || JSON.stringify(sim.value.err)));
    }
    say('Approve it in your wallet…');
    window.__solLastTx = {size: tx.serialize().length, version: tx.version, lookups: tx.message.addressTableLookups.length};
    // FlovatarWallet.signAndSend (resources/js/sol-wallet/send.mjs): fresh blockhash right before the wallet, our
    // compute-unit price, one wallet request, /sol/api/send relay (keyed RPC on the server, TxGuard) with re-broadcast until
    // confirmed. The builder rebuilds the same instructions with each new blockhash.
    let sig;
    try {
        sig = signatureOf(await w.signAndSend(({blockhash}) => make(blockhash), {onStatus: (stage, text) => say(text)}));
    } catch (e) {
        if (e && e.expired) { throw e; }
        throw new Error(explain(e && e.chainError ? JSON.stringify(e.chainError) : ((e && e.message) || String(e)) + (e && e.logs && e.logs.length ? ' ' + e.logs.join('\n') : '')));
    }
    if (!sig) { throw new Error('The wallet did not return a signature.'); }
    return sig;
}

export const explorer = (type, id) => String(cfg().explorer || '').replace('{type}', type).replace('{id}', id);
