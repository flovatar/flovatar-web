// Solana wallets for the FUB pages (docs/SOLANA-FUB.md §Wallets): the Face ID account (Privy embedded wallet from the
// portal's own package, loaded only when used) and Phantom / Solflare / Backpack. One small interface for the page:
//   {id, name, address, connect(), signMessage(bytes) -> Uint8Array(64), signTransaction(VersionedTransaction) -> wire bytes, disconnect()}
// The page broadcasts the signed bytes itself (chain.sendSigned) so every wallet behaves the same and the cluster is
// always the site's (devnet).
import {VersionedTransaction} from '@solana/web3.js';

export const WALLETS = [
    {id: 'phantom', name: 'Phantom', site: 'https://phantom.com/download', deeplink: (url) => 'https://phantom.app/ul/browse/' + encodeURIComponent(url) + '?ref=' + encodeURIComponent(window.location.origin),
        provider: () => (window.phantom && window.phantom.solana && window.phantom.solana.isPhantom ? window.phantom.solana : null)},
    {id: 'solflare', name: 'Solflare', site: 'https://solflare.com/download', deeplink: (url) => 'https://solflare.com/ul/v1/browse/' + encodeURIComponent(url) + '?ref=' + encodeURIComponent(window.location.origin),
        provider: () => (window.solflare && window.solflare.isSolflare ? window.solflare : null)},
    {id: 'backpack', name: 'Backpack', site: 'https://backpack.app/download', deeplink: null,
        provider: () => (window.backpack ? (window.backpack.solana || window.backpack) : null)},
];

const sigBytes = (r) => {
    const s = r && r.signature !== undefined ? r.signature : r;
    if (s instanceof Uint8Array) { return s; }
    if (Array.isArray(s)) { return Uint8Array.from(s); }
    if (s && s.data) { return Uint8Array.from(s.data); }
    throw new Error('The wallet did not return a signature.');
};

/** A browser-extension wallet (Phantom / Solflare / Backpack). */
export function extensionWallet(def) {
    let provider = null;
    let address = null;
    return {
        id: def.id, name: def.name, kind: 'extension',
        get address() { return address; },
        available: () => !!def.provider(),
        async connect() {
            provider = def.provider();
            if (!provider) { throw new Error(def.name + ' is not installed in this browser.'); }
            const r = await provider.connect();
            const pk = (r && r.publicKey) || provider.publicKey;
            if (!pk) { throw new Error(def.name + ' did not share an account.'); }
            address = pk.toBase58 ? pk.toBase58() : String(pk);
            return address;
        },
        async signMessage(bytes) {
            if (!provider || typeof provider.signMessage !== 'function') { throw new Error(def.name + ' cannot sign messages.'); }
            return sigBytes(await provider.signMessage(bytes, 'utf8'));
        },
        async signTransaction(tx) {
            if (!provider || typeof provider.signTransaction !== 'function') { throw new Error(def.name + ' cannot sign this transaction.'); }
            const signed = await provider.signTransaction(tx);
            return signed instanceof VersionedTransaction ? signed.serialize() : (signed.serialize ? signed.serialize() : signed);
        },
        onChange(cb) { if (provider && provider.on) { provider.on('accountChanged', (pk) => cb(pk ? (pk.toBase58 ? pk.toBase58() : String(pk)) : null)); } },
        async disconnect() { try { if (provider && provider.disconnect) { await provider.disconnect(); } } catch (e) { /* ignore */ } address = null; },
    };
}

/**
 * The Face ID account: the portal's Privy package (window.SOLFUB.privy.chunk), imported on first use. The provider
 * must offer signMessage (sign-in) and signTransaction; both come from resources/portal-privy.
 */
export function faceWallet(privyBoot, cluster, loader = (url) => import(/* webpackIgnore: true */ url)) {
    let provider = null;
    let address = null;
    const load = async () => {
        if (provider) { return provider; }
        const mod = await loader(privyBoot.chunk);
        provider = mod.createPrivyProvider({appId: privyBoot.appId, clientId: privyBoot.clientId || '', cluster});
        await provider.init();
        return provider;
    };
    return {
        id: 'privy', name: 'Face ID account', kind: 'face',
        get address() { return address; },
        available: () => !!privyBoot,
        load,
        provider: () => provider,
        async restore() { const p = await load(); const s = await p.restore(); if (s && s.address) { address = s.address; } return s; },
        async sendCode(email) { const p = await load(); await p.sendCode(email); },
        async verifyCode(code) { const p = await load(); return p.verifyCode(code); },
        async savePasskey() { const p = await load(); await p.savePasskey(); },
        async signInWithPasskey() { const p = await load(); const s = await p.signInWithPasskey(); if (s && s.address) { address = s.address; } return s; },
        async connect() { const p = await load(); address = await p.ensureWallet(); return address; },
        async signMessage(bytes) {
            const p = await load();
            if (typeof p.signMessage !== 'function') { throw new Error('This Face ID account build cannot sign in yet (rebuild the portal-privy package).'); }
            return sigBytes(await p.signMessage(bytes));
        },
        async signTransaction(tx) { const p = await load(); return p.signTransaction(tx.serialize()); },
        async disconnect() { if (provider) { await provider.logout(); } address = null; },
    };
}

export const b64 = (bytes) => { let s = ''; for (let i = 0; i < bytes.length; i++) { s += String.fromCharCode(bytes[i]); } return window.btoa(s); };
