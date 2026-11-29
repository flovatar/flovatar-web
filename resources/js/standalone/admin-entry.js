// Account menu "Admin panel" entry (/fx/a.js). Printed by the layout only for requests that may see stealth features
// (App\Support\Stealth::adminEntry: valid fl_s cookie or an admin wallet session), together with the
// <li data-admin-entry> in partials/navigation.blade.php. Anonymous visitors never load it.
//
// Connecting a wallet (FCL) does not create the server session the panel needs; the server login is the free signature
// (window.walletLogin: account-proof for Dapper / Flow Wallet, signed message otherwise), which reloads the page on
// success. So a click:
//  - server session of the connected address (GET /login/nonce → {authenticated, address}) → /admin;
//  - otherwise → remember the intent in sessionStorage, run the signature login, and after the success reload go to
//    /admin. A failed or cancelled signature drops the intent.
import { ADMIN_PATH, INTENT_KEY, clickAction, makeIntent, readIntent, resumeAction } from './admin-entry-core.mjs';

(function () {
    if (window.__adminEntry) return;
    window.__adminEntry = true;

    const store = {
        get() { try { return window.sessionStorage.getItem(INTENT_KEY); } catch (e) { return null; } },
        set(v) { try { window.sessionStorage.setItem(INTENT_KEY, v); } catch (e) { /* private mode */ } },
        clear() { try { window.sessionStorage.removeItem(INTENT_KEY); } catch (e) { /* private mode */ } },
    };
    const go = () => { window.location.assign(ADMIN_PATH); };

    // Fresh server login state; a cached "logged in" answer is re-checked (the session may have expired since).
    async function serverAuth(forceRefresh) {
        if (typeof window.ensureLoginNonce !== 'function') return window.serverAuth || null;
        if (forceRefresh && typeof window.loadLoginNonce === 'function') {
            await window.loadLoginNonce();
        } else {
            await window.ensureLoginNonce();
        }
        return window.serverAuth || null;
    }

    let busy = false;
    async function openAdminPanel() {
        if (busy) return;
        busy = true;
        try {
            const address = window.user && window.user.addr;
            let auth = await serverAuth(false);
            if (auth && auth.authenticated) auth = await serverAuth(true);
            const action = clickAction(auth, address);
            if (action === 'open') {
                store.clear();
                go();
            } else if (action === 'connect') {
                if (window.fcl && typeof window.fcl.authenticate === 'function') window.fcl.authenticate();
            } else if (typeof window.walletLogin === 'function') {
                store.set(makeIntent(address, Date.now()));
                window.walletLogin();
            }
        } catch (e) {
            // (no console use here: the build's node polyfills would bundle console-browserify + assert, ~40 KB)
            store.clear();
        } finally {
            busy = false;
        }
    }
    window.openAdminPanel = openAdminPanel;

    document.addEventListener('click', function (event) {
        const entry = event.target && event.target.closest ? event.target.closest('[data-admin-entry]') : null;
        if (!entry) return;
        event.preventDefault();
        event.stopPropagation();
        openAdminPanel();
    }, true);

    // The signature was refused or the server login failed: no redirect later.
    ['login-failed', 'transaction-error'].forEach(function (type) {
        window.addEventListener(type, function () { store.clear(); });
    });

    // After the reload that follows a successful signature login: open the panel.
    async function resume() {
        const intent = readIntent(store.get(), Date.now());
        if (!intent) { store.clear(); return; }
        let auth = null;
        try { auth = await serverAuth(false); } catch (e) { auth = null; }
        store.clear();
        if (resumeAction(intent, auth) === 'open') go();
    }
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', resume);
    } else {
        resume();
    }
})();
