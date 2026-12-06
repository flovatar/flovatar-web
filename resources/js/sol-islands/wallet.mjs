/**
 * Asteroid Islands on Solana: wallets (docs/SOLANA-ISLANDS.md).
 *
 *  - "Your Solana account with Face ID" = the Portal's Privy embedded wallet (same script, public/js/portal-privy, same
 *    App ID): it only SIGNS; the page hands the signed bytes to /islands/api/send (islands instructions only).
 *  - Phantom / Solflare / Backpack (injected providers): they sign AND send (`signAndSendTransaction`).
 *  - `?mock=1`: a demo account; nothing is signed or sent (mock.mjs answers).
 * Every adapter: {id, name, address, send(tx: VersionedTransaction) → signature (base58)}.
 */
export const WALLETS = [
    {id: 'phantom', name: 'Phantom', site: 'https://phantom.com/download',
        deeplink: (url, ref) => 'https://phantom.app/ul/browse/' + encodeURIComponent(url) + '?ref=' + encodeURIComponent(ref),
        provider: () => (window.phantom && window.phantom.solana && window.phantom.solana.isPhantom ? window.phantom.solana : null)},
    {id: 'solflare', name: 'Solflare', site: 'https://solflare.com/download',
        deeplink: (url, ref) => 'https://solflare.com/ul/v1/browse/' + encodeURIComponent(url) + '?ref=' + encodeURIComponent(ref),
        provider: () => (window.solflare && window.solflare.isSolflare ? window.solflare : null)},
    {id: 'backpack', name: 'Backpack', site: 'https://backpack.app/download', deeplink: null,
        provider: () => (window.backpack ? (window.backpack.solana || window.backpack) : null)},
];

export const walletDef = (id) => WALLETS.find((w) => w.id === id) || null;

const toB64 = (bytes) => { let s = ''; for (let i = 0; i < bytes.length; i++) { s += String.fromCharCode(bytes[i]); } return window.btoa(s); };

/** Injected wallet: connect shares the address; send = signAndSendTransaction (the wallet broadcasts). */
export async function connectInjected(def, onlyIfTrusted = false) {
    const provider = def.provider();
    if (!provider) { throw new Error(def.name + ' is not installed in this browser.'); }
    const res = await provider.connect(onlyIfTrusted ? {onlyIfTrusted: true} : undefined);
    const key = (res && res.publicKey) || provider.publicKey;
    const address = key && key.toString ? key.toString() : String(key || '');
    if (!address) { throw new Error(def.name + ' did not share an address.'); }
    return {
        id: def.id, name: def.name, address, provider,
        async send(tx) {
            if (typeof provider.signAndSendTransaction !== 'function') { throw new Error('This wallet cannot send transactions.'); }
            const out = await provider.signAndSendTransaction(tx, {preflightCommitment: 'confirmed'});
            const sig = typeof out === 'string' ? out : out && out.signature;
            if (!sig) { throw new Error('The wallet did not return a transaction signature.'); }
            return typeof sig === 'string' ? sig : bs58(sig);
        },
        async disconnect() { try { await provider.disconnect(); } catch (e) { /* ignore */ } },
    };
}

/** Face ID account (Privy): sign only, then POST /islands/api/send. */
export function privyAdapter(provider, address, api) {
    return {
        id: 'privy', name: 'Your Solana account with Face ID', address, provider,
        async send(tx) {
            const signed = await provider.signTransaction(tx.serialize());
            const res = await api.send(toB64(signed instanceof Uint8Array ? signed : new Uint8Array(signed)));
            return res.signature;
        },
        async disconnect() { try { await provider.logout(); } catch (e) { /* ignore */ } },
    };
}

let facePromise = null;
/** Imports the Portal's Privy script (only on first use) and initialises it. */
export function loadFace(privy, cluster) {
    if (!privy || !privy.chunk) { return Promise.reject(new Error('The Face ID account is not available here.')); }
    if (!facePromise) {
        facePromise = import(/* webpackIgnore: true */ privy.chunk)
            .then((mod) => {
                const provider = mod.createPrivyProvider({appId: privy.appId, clientId: privy.clientId, cluster});
                return provider.init().then(() => provider);
            })
            .catch((e) => { facePromise = null; const err = new Error('The Face ID sign-in could not load. Check your connection and try again.'); err.load = true; err.cause = e; throw err; });
    }
    return facePromise;
}

const ALPHABET = '123456789ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz';
export function bs58(bytes) {
    const b = Array.from(bytes);
    let zeros = 0;
    while (zeros < b.length && b[zeros] === 0) { zeros++; }
    const digits = [0];
    for (const byte of b) {
        let carry = byte;
        for (let i = 0; i < digits.length; i++) { carry += digits[i] << 8; digits[i] = carry % 58; carry = (carry / 58) | 0; }
        while (carry) { digits.push(carry % 58); carry = (carry / 58) | 0; }
    }
    if (zeros === b.length) { return '1'.repeat(zeros); }
    let s = '1'.repeat(zeros);
    for (let i = digits.length - 1; i >= 0; i--) { s += ALPHABET[digits[i]]; }
    return s;
}

export function isSolanaAddress(s) {
    return typeof s === 'string' && /^[1-9A-HJ-NP-Za-km-z]{32,44}$/.test(s);
}

export function shortAddr(a) {
    const s = String(a || '');
    return s.length > 12 ? s.slice(0, 4) + '…' + s.slice(-4) : s;
}

export function faceErrorMessage(e, stage) {
    const t = String((e && (e.message || e)) || '');
    if (e && e.load) { return e.message; }
    if (/invalid.*code|code.*invalid|incorrect/i.test(t)) { return 'That code is not right. Check the email and type it again.'; }
    if (/too.many|rate/i.test(t)) { return 'Too many tries. Wait a minute and try again.'; }
    if (/NotAllowed|abort|cancel/i.test(t)) { return stage === 'passkey' ? 'Face ID was cancelled. Tap the button to try again.' : 'Cancelled.'; }
    if (/origin|not allowed/i.test(t)) { return 'The Face ID account is not enabled for this address yet.'; }
    return 'Something went wrong with the Face ID account. Try again.';
}
