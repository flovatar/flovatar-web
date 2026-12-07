/*
 * QA test wallet for the Solana host (docs/SOLANA-SITE.md §Wallet QA). NOT part of the site bundle.
 *
 * Registers a Wallet Standard wallet named "QA Wallet" (Phantom-like: standard:connect/disconnect/events,
 * solana:signMessage, solana:signTransaction) backed by a throwaway Ed25519 key made in this browser with WebCrypto
 * (kept in sessionStorage for the tab). It exercises the real page path: picker -> connect -> SIWS signature checked by
 * the server -> session. Transactions are signed for real with the same key (devnet only, the key holds no SOL unless
 * you airdrop to it).
 *
 * Use: inject before the page scripts run, e.g. CDP `Page.addScriptToEvaluateOnNewDocument({source})`, Playwright
 * `context.addInitScript({path})`, or paste it in the console and then open the picker. Window hooks for QA:
 *   window.__qaWallet.address()      the test address (after the first connect)
 *   window.__qaWallet.reject = true  the next signature request is refused ("User rejected the request.")
 *   window.__qaWallet.log            every call [{method, ...}]
 */
(function () {
    if (window.__qaWallet) { return; }
    var B58 = '123456789ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz';
    function b58(bytes) {
        var digits = [], zeros = 0, i, j;
        while (zeros < bytes.length && bytes[zeros] === 0) { zeros++; }
        for (i = zeros; i < bytes.length; i++) {
            var carry = bytes[i];
            for (j = 0; j < digits.length; j++) { carry += digits[j] << 8; digits[j] = carry % 58; carry = (carry / 58) | 0; }
            while (carry > 0) { digits.push(carry % 58); carry = (carry / 58) | 0; }
        }
        var out = '';
        for (i = 0; i < zeros; i++) { out += '1'; }
        for (i = digits.length - 1; i >= 0; i--) { out += B58[digits[i]]; }
        return out;
    }
    var KEY = 'qa-wallet.key';
    var subtle = window.crypto.subtle;
    var keyPromise = null;
    // External signer (e2e smoke with a funded devnet key): the test runner exposes window.__qaExternal =
    // {publicKey: base58, sign: async (base64) -> base64}; the secret stays in the runner, never in the page.
    var ext = window.__qaExternal && typeof window.__qaExternal.sign === 'function' ? window.__qaExternal : null;
    function unb58(s) {
        var bytes = [0], i, j;
        for (i = 0; i < s.length; i++) {
            var carry = B58.indexOf(s[i]);
            if (carry < 0) { throw new Error('bad base58'); }
            for (j = 0; j < bytes.length; j++) { carry += bytes[j] * 58; bytes[j] = carry & 255; carry >>= 8; }
            while (carry > 0) { bytes.push(carry & 255); carry >>= 8; }
        }
        for (i = 0; i < s.length && s[i] === '1'; i++) { bytes.push(0); }
        return new Uint8Array(bytes.reverse());
    }
    function keys() {
        if (keyPromise) { return keyPromise; }
        if (ext) {
            keyPromise = Promise.resolve({pair: null, raw: unb58(ext.publicKey), address: ext.publicKey});
            return keyPromise;
        }
        keyPromise = (async function () {
            var saved = null;
            try { saved = JSON.parse(sessionStorage.getItem(KEY) || 'null'); } catch (e) { saved = null; }
            var pair;
            if (saved) {
                pair = {privateKey: await subtle.importKey('jwk', saved.priv, {name: 'Ed25519'}, true, ['sign']), publicKey: await subtle.importKey('jwk', saved.pub, {name: 'Ed25519'}, true, ['verify'])};
            } else {
                pair = await subtle.generateKey({name: 'Ed25519'}, true, ['sign', 'verify']);
                sessionStorage.setItem(KEY, JSON.stringify({priv: await subtle.exportKey('jwk', pair.privateKey), pub: await subtle.exportKey('jwk', pair.publicKey)}));
            }
            var raw = new Uint8Array(await subtle.exportKey('raw', pair.publicKey));
            return {pair: pair, raw: raw, address: b58(raw)};
        })();
        return keyPromise;
    }
    var sign = async function (bytes) {
        if (ext) {
            var s = ''; for (var i = 0; i < bytes.length; i++) { s += String.fromCharCode(bytes[i]); }
            var out = atob(await ext.sign(btoa(s)));
            return Uint8Array.from(out, function (c) { return c.charCodeAt(0); });
        }
        var k = await keys(); return new Uint8Array(await subtle.sign({name: 'Ed25519'}, k.pair.privateKey, bytes));
    };
    var listeners = [];
    var qa = {reject: false, log: [], addr: null, address: function () { return qa.addr; }};
    window.__qaWallet = qa;
    function refuse() { if (qa.reject) { qa.reject = false; throw new Error('User rejected the request.'); } }
    var chains = ['solana:mainnet', 'solana:devnet', 'solana:testnet', 'solana:localnet'];
    var wallet = {
        version: '1.0.0',
        name: 'QA Wallet',
        icon: 'data:image/svg+xml;base64,' + btoa('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 28 28"><rect width="28" height="28" rx="6" fill="#9945FF"/><text x="14" y="19" font-size="12" text-anchor="middle" fill="#fff" font-family="Arial">QA</text></svg>'),
        chains: chains,
        accounts: [],
        features: {
            'standard:connect': {version: '1.0.0', connect: async function (opts) {
                qa.log.push({method: 'connect', silent: !!(opts && opts.silent)});
                if (opts && opts.silent && !wallet.accounts.length && !sessionStorage.getItem('qa-wallet.trusted')) { return {accounts: []}; }
                var k = await keys();
                qa.addr = k.address;
                sessionStorage.setItem('qa-wallet.trusted', '1');
                wallet.accounts = [{address: k.address, publicKey: k.raw, chains: chains, features: ['solana:signMessage', 'solana:signTransaction']}];
                return {accounts: wallet.accounts};
            }},
            'standard:disconnect': {version: '1.0.0', disconnect: async function () { qa.log.push({method: 'disconnect'}); wallet.accounts = []; sessionStorage.removeItem('qa-wallet.trusted'); }},
            'standard:events': {version: '1.0.0', on: function (ev, cb) { listeners.push(cb); return function () {}; }},
            'solana:signMessage': {version: '1.0.0', signMessage: async function (input) {
                var text = new TextDecoder().decode(input.message);
                qa.log.push({method: 'signMessage', text: text});
                refuse();
                return [{signedMessage: input.message, signature: await sign(input.message)}];
            }},
            'solana:signTransaction': {version: '1.0.0', supportedTransactionVersions: ['legacy', 0], signTransaction: async function (input) {
                qa.log.push({method: 'signTransaction', chain: input.chain, bytes: input.transaction.length});
                refuse();
                var tx = Uint8Array.from(input.transaction);
                var n = tx[0];
                var msg = tx.subarray(1 + 64 * n);
                tx.set(await sign(msg), 1);
                return [{signedTransaction: tx}];
            }},
        },
    };
    function register(api) { api.register(wallet); }
    try { window.dispatchEvent(new CustomEvent('wallet-standard:register-wallet', {detail: register})); } catch (e) { /* no events */ }
    window.addEventListener('wallet-standard:app-ready', function (e) { register(e.detail); });
})();
