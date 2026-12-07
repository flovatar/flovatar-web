/**
 * The site's wallet API on the Solana host: `window.FlovatarWallet` {connect, disconnect, address, signMessage,
 * signAndSend} (track W1 owns it: wallet-standard Phantom / Solflare / Backpack + Privy email). Until it lands, a minimal
 * stand-in over the injected providers (no Privy) is installed here with the same API, so the pages code against ONE
 * contract. Whatever is installed first wins; W1's real object replaces the stand-in (we never overwrite a real one).
 *
 * Contract used by resources/js/sol-site:
 *   await w.connect()            → address (base58) | throws
 *   w.address                    → string | null   (property or function, both handled by addressOf())
 *   await w.signAndSend(tx)      → signature (base58) | {signature}   tx = an unsigned VersionedTransaction, payer = owner
 *   events: window 'sol-wallet-change' (W1: detail = snapshot {address, signedIn, …}); the stand-in also fires
 *           'flovatar-wallet:change' {detail: {address}}
 * W1 (feature/solana-site-w1, public/js/sol-wallet.js) loads before app.js on the Solana host, so on a full build the
 * stand-in is never installed; it remains for pages/tests without W1's script.
 */
const PROVIDERS = [
    ['Phantom', () => (window.phantom && window.phantom.solana && window.phantom.solana.isPhantom ? window.phantom.solana : null)],
    ['Solflare', () => (window.solflare && window.solflare.isSolflare ? window.solflare : null)],
    ['Backpack', () => (window.backpack ? (window.backpack.solana || window.backpack) : null)],
];

const STORE = 'flovatar.sol-wallet.last';

export function addressOf(w) {
    if (!w) { return null; }
    const a = typeof w.address === 'function' ? w.address() : w.address;
    return a ? String(a) : null;
}

export function signatureOf(out) {
    if (!out) { return null; }
    if (typeof out === 'string') { return out; }
    return out.signature ? String(out.signature) : null;
}

function emit(address) {
    window.dispatchEvent(new CustomEvent('flovatar-wallet:change', {detail: {address}}));
    window.dispatchEvent(new CustomEvent('sol-wallet-change', {detail: {address, signedIn: false}}));
}

export function createStandIn() {
    let provider = null;
    let address = null;
    const pick = (name) => {
        const list = PROVIDERS.filter(([n, get]) => get() && (!name || n === name));
        return list.length ? list[0] : null;
    };
    const w = {
        standIn: true,
        get address() { return address; },
        available() { return PROVIDERS.filter(([, get]) => get()).map(([n]) => n); },
        async connect(opts = {}) {
            const found = pick(opts.wallet || null);
            if (!found) { throw new Error('No Solana wallet found in this browser. Install Phantom, Solflare or Backpack.'); }
            provider = found[1]();
            const res = await provider.connect(opts.onlyIfTrusted ? {onlyIfTrusted: true} : undefined);
            const key = (res && res.publicKey) || provider.publicKey;
            address = key ? key.toString() : null;
            if (!address) { throw new Error(found[0] + ' did not share an address.'); }
            try { window.localStorage.setItem(STORE, found[0]); } catch (e) { /* private mode */ }
            if (provider.on) {
                try { provider.on('accountChanged', (k) => { address = k ? k.toString() : null; emit(address); }); } catch (e) { /* ignore */ }
            }
            emit(address);
            return address;
        },
        async disconnect() {
            try { if (provider && provider.disconnect) { await provider.disconnect(); } } catch (e) { /* ignore */ }
            address = null;
            try { window.localStorage.removeItem(STORE); } catch (e) { /* ignore */ }
            emit(null);
        },
        async signMessage(bytes) {
            if (!provider || !provider.signMessage) { throw new Error('Connect a wallet first.'); }
            const out = await provider.signMessage(bytes, 'utf8');
            return out && out.signature ? out.signature : out;
        },
        async signAndSend(tx) {
            if (!provider) { throw new Error('Connect a wallet first.'); }
            if (typeof provider.signAndSendTransaction !== 'function') { throw new Error('This wallet cannot send transactions.'); }
            const out = await provider.signAndSendTransaction(tx, {preflightCommitment: 'confirmed'});
            return signatureOf(out);
        },
        /** silent reconnect of the last wallet that was trusted */
        async restore() {
            let last = null;
            try { last = window.localStorage.getItem(STORE); } catch (e) { /* ignore */ }
            if (!last || !pick(last)) { return null; }
            try { return await w.connect({wallet: last, onlyIfTrusted: true}); } catch (e) { return null; }
        },
    };
    return w;
}

/** The page's wallet: W1's window.FlovatarWallet when present, else the stand-in (installed once). */
export function wallet() {
    if (!window.FlovatarWallet) {
        window.FlovatarWallet = createStandIn();
        window.FlovatarWallet.restore();
    }
    return window.FlovatarWallet;
}
