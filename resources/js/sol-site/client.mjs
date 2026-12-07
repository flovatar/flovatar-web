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
    const {value: bh} = await rpc('getLatestBlockhash', [{commitment: 'confirmed'}]);
    const tx = buildTx({payer: owner, blockhash: bh.blockhash, instructions, units});
    say('Checking the transaction…');
    const sim = await rpc('simulateTransaction', [toB64(tx.serialize()), {encoding: 'base64', sigVerify: false, replaceRecentBlockhash: true, commitment: 'confirmed'}]);
    if (sim && sim.value && sim.value.err) {
        const logs = (sim.value.logs || []).join('\n');
        throw new Error(explain(logs || JSON.stringify(sim.value.err)));
    }
    say('Approve it in your wallet…');
    window.__solLastTx = {size: tx.serialize().length, version: tx.version, lookups: tx.message.addressTableLookups.length};
    let sig;
    if (typeof w.signTransaction === 'function') {
        // sign only, then broadcast through this site's relay (keyed RPC on the server, TxGuard): no public-RPC rate limits
        const signed = await w.signTransaction(tx);
        const bytes = signed instanceof Uint8Array ? signed : (signed && typeof signed.serialize === 'function' ? signed.serialize() : new Uint8Array(signed));
        say('Sending…');
        const out = await api('/send', {method: 'POST', body: JSON.stringify({tx: toB64(bytes)})});
        if (!out || !out.signature) { throw new Error(explain((out && (out.error + ' ' + JSON.stringify(out.data || ''))) || 'Not sent.')); }
        sig = out.signature;
    } else {
        sig = signatureOf(await w.signAndSend(tx));
    }
    if (!sig) { throw new Error('The wallet did not return a signature.'); }
    say('Sent. Waiting for Solana…');
    for (let i = 0; i < 45; i++) {
        const st = await rpc('getSignatureStatuses', [[sig]]);
        const s = st && st.value && st.value[0];
        if (s && s.err) { throw new Error(explain(JSON.stringify(s.err))); }
        if (s && (s.confirmationStatus === 'confirmed' || s.confirmationStatus === 'finalized')) { return sig; }
        await new Promise((r) => setTimeout(r, 1500));
    }
    throw new Error('Not confirmed yet. Check the explorer and reload in a minute.');
}

export const explorer = (type, id) => String(cfg().explorer || '').replace('{type}', type).replace('{id}', id);
