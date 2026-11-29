// Pure helpers of the account-menu "Admin panel" entry (resources/js/standalone/admin-entry.js, /fx/a.js).
// Unit tests: tests/js/admin-entry.test.mjs (`node --test tests/js/*.test.mjs`).

export const ADMIN_PATH = '/admin';
export const INTENT_KEY = 'fl_admin_go';
// The intent only has to survive the reload that follows a successful signature login.
export const INTENT_TTL_MS = 5 * 60 * 1000;

/** Flow address, lower case with 0x ('' when empty). */
export function normAddr(address) {
    const s = String(address == null ? '' : address).trim().toLowerCase();
    if (s === '') return '';
    return s.startsWith('0x') ? s : '0x' + s;
}

/** Does the server session (/login/nonce: {authenticated, address}) belong to this address? */
export function serverMatches(serverAuth, address) {
    const a = normAddr(address);
    return !!(serverAuth && serverAuth.authenticated && a !== '' && normAddr(serverAuth.address) === a);
}

/**
 * What a click on the entry does:
 *  'open'    server session of the connected wallet (or of anyone when no wallet is connected) → go to the panel
 *  'login'   a wallet is connected but the server session is missing / of another address → free signature login
 *  'connect' nothing connected and no server session → connect a wallet first
 */
export function clickAction(serverAuth, connectedAddress) {
    if (normAddr(connectedAddress) === '') {
        return serverAuth && serverAuth.authenticated ? 'open' : 'connect';
    }
    return serverMatches(serverAuth, connectedAddress) ? 'open' : 'login';
}

export function makeIntent(address, now) {
    return JSON.stringify({a: normAddr(address), t: Math.floor(now)});
}

/** Stored intent → {a, t} or null (missing, malformed, expired or from the future). */
export function readIntent(raw, now) {
    if (!raw) return null;
    let v;
    try { v = JSON.parse(raw); } catch (e) { return null; }
    if (!v || typeof v !== 'object' || typeof v.a !== 'string' || !/^0x[0-9a-f]{1,16}$/.test(v.a)) return null;
    const t = Number(v.t);
    if (!Number.isFinite(t) || now - t > INTENT_TTL_MS || t - now > 60 * 1000) return null;
    return {a: v.a, t};
}

/** After the reload: 'open' when the server session now belongs to the address that asked, else 'drop'. */
export function resumeAction(intent, serverAuth) {
    if (!intent) return 'none';
    return serverMatches(serverAuth, intent.a) ? 'open' : 'drop';
}
