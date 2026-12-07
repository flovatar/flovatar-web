/**
 * The Solana account (Privy embedded wallet, resources/portal-privy) as the Portal, Islands and FUB pages show it:
 * pure helpers shared by the three pages, no Privy import. Unit tests: tests/js/sol-account.test.mjs.
 *
 * Flow (same on every page): email -> 6-digit code -> ensureWallet() -> signed in. Passkeys are optional:
 *  - "Already registered? Sign in with Face ID / passkey" on the first screen, only on devices with a platform
 *    authenticator (Face ID, Touch ID, Windows Hello...);
 *  - after an EMAIL sign-in, on such a device, for a user without a passkey: a skippable "Add Face ID" card. Skip is
 *    remembered on this device. A failed or cancelled passkey never signs the holder out.
 */

export const LOGIN_METHODS = ['email', 'google', 'apple', 'discord', 'twitter'];
export const SOCIAL_LABELS = {google: 'Google', apple: 'Apple', discord: 'Discord', twitter: 'X'};
export const PASSKEY_SKIP_KEY = 'flovatar.sol-account.passkey-offer.skipped';

/** Site list (array or comma string) -> allowed login methods in a stable order; never empty (email). */
export function parseLoginMethods(list) {
    const raw = Array.isArray(list) ? list : String(list || '').split(',');
    const wanted = raw.map((m) => String(m).trim().toLowerCase());
    const out = LOGIN_METHODS.filter((m) => wanted.includes(m));
    return out.length ? out : ['email'];
}
/** The social buttons a page renders (none while only email is enabled). */
export const socialMethods = (list) => parseLoginMethods(list).filter((m) => m !== 'email');

/**
 * One Solana account provider per page. The provider is the Privy SDK (a hidden React root and its wallet iframe): two
 * of them on one page would run two copies of one login side by side. The Portal page has two users of it, the page's
 * own step 1 and the navigation's wallet (resources/js/sol-wallet): both ask here and the first one creates it.
 * `create()` resolves with the provider, already initialised. A creation that failed is forgotten, so the next call
 * tries again.
 */
export function sharedAccountProvider(cfg, create, scope = (typeof window !== 'undefined' ? window : globalThis)) {
    const key = accountProviderKey(cfg);
    const slot = (scope.__flovatarSolAccounts = scope.__flovatarSolAccounts || {});
    if (!slot[key]) {
        const made = Promise.resolve().then(create);
        slot[key] = made;
        made.catch(() => { if (slot[key] === made) { delete slot[key]; } });
    }
    return slot[key];
}
/** Two callers share a provider when they mean the same Privy app, cluster and sign-in methods. */
export function accountProviderKey({appId = '', clientId = '', cluster = 'devnet', loginMethods = ['email']} = {}) {
    const c = String(cluster || 'devnet');
    const net = /^mainnet/.test(c) ? 'mainnet-beta' : (c === 'localnet' ? 'devnet' : c);
    return [appId, clientId || '', net, parseLoginMethods(loginMethods).join('+')].join('|');
}

export const isEmail = (s) => /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(String(s || '').trim());

let platformCheck = null;
/**
 * True when this device can make and use a passkey with its own unlock (Face ID, Touch ID, Windows Hello, Android
 * screen lock): PublicKeyCredential.isUserVerifyingPlatformAuthenticatorAvailable(). Cached; never throws.
 */
export function platformPasskeyAvailable(win = (typeof window !== 'undefined' ? window : null)) {
    if (platformCheck && win === (typeof window !== 'undefined' ? window : null)) { return platformCheck; }
    const run = (async () => {
        try {
            const PKC = win && win.PublicKeyCredential;
            if (typeof PKC !== 'function' || typeof PKC.isUserVerifyingPlatformAuthenticatorAvailable !== 'function') { return false; }
            return (await PKC.isUserVerifyingPlatformAuthenticatorAvailable()) === true;
        } catch (e) {
            return false;
        }
    })();
    if (win === (typeof window !== 'undefined' ? window : null)) { platformCheck = run; }
    return run;
}

/** platformPasskeyAvailable(), except that a demo page (?mock=1) can force it with ?passkey=1 / ?passkey=0 for QA. */
export function devicePasskeyCapable({mock = false, query = null} = {}) {
    if (mock && query && query.has('passkey')) { return Promise.resolve(query.get('passkey') !== '0'); }
    return platformPasskeyAvailable();
}

const safeStorage = (s) => s || (typeof window !== 'undefined' ? (() => { try { return window.localStorage; } catch (e) { return null; } })() : null);
export function passkeyOfferSkipped(storage) {
    try { return !!(safeStorage(storage) && safeStorage(storage).getItem(PASSKEY_SKIP_KEY)); } catch (e) { return false; }
}
export function skipPasskeyOffer(storage) {
    try { const s = safeStorage(storage); if (s) { s.setItem(PASSKEY_SKIP_KEY, String(Date.now())); } } catch (e) { /* private mode: asked again next visit */ }
}

/** The "Add Face ID" card: email sign-ins only, capable device, no passkey yet, not skipped on this device. */
export function shouldOfferPasskey({method, passkeys, capable, skipped}) {
    return method === 'email' && !!capable && !(Number(passkeys) > 0) && !skipped;
}

/** Short technical detail of an error for the holder to read out / screenshot (error code, name, message; truncated). */
export function errorDetail(error, max = 160) {
    if (!error) { return ''; }
    if (typeof error !== 'object') { return String(error).slice(0, max); }
    const code = error.privyErrorCode || (typeof error.code === 'string' ? error.code : '');
    const name = error.name && error.name !== 'Error' ? error.name : '';
    let msg = String(error.message || '');
    const cause = error.cause && error.cause.message ? String(error.cause.message) : '';
    if (cause && !msg.includes(cause)) { msg = msg ? msg + ' ← ' + cause : cause; }
    const head = [error.step, code, name].filter(Boolean).join(' · ');
    const text = (head ? head + ': ' : '') + (msg || 'no message');
    return text.length > max ? text.slice(0, max - 1) + '…' : text;
}

/** The friendly sentence for a failed step. stage: load | email | code | oauth | wallet | passkey | signin | sign */
export function friendlyMessage(error, stage) {
    const raw = String((error && (error.message || error.name)) || error || '');
    const name = String((error && error.name) || '');
    const code = String((error && error.privyErrorCode) || '');
    if (stage === 'load' || (error && error.load) || /Failed to fetch dynamically imported module|Importing a module script failed|error loading dynamically imported module|SDK init/i.test(raw)) {
        return 'The Solana account sign-in could not load. Check your connection and try again, or use a Solana wallet.';
    }
    if ((/invalid_origin|origin|app ?id|invalid app|not allowed for this app/i.test(raw + ' ' + code)) && !/NotAllowedError/.test(name + raw)) {
        return 'Solana account sign-in is not set up for this site yet. Use a Solana wallet for now.';
    }
    if (/too many|too_many|rate.?limit|429/i.test(raw + ' ' + code)) { return 'Too many tries. Wait a minute, then try again.'; }
    if (stage === 'passkey' || stage === 'signin') {
        if (/NotAllowedError|timed out or was not allowed|not allowed|cancel|abort|closed/i.test(name + ' ' + raw)) {
            return stage === 'signin'
                ? 'No passkey was used. If you have not added Face ID on this device, sign in with your email.'
                : 'Face ID was not added. You are still signed in; you can add it later.';
        }
        return stage === 'signin'
            ? 'We could not sign you in with a passkey here. Sign in with your email instead.'
            : 'Face ID could not be added on this device. You are still signed in.';
    }
    if (stage === 'code' && /invalid_credentials|invalid|incorrect|wrong|expired|credential/i.test(raw + ' ' + code)) {
        return 'That code is not right, or it expired. Check the email and try again.';
    }
    if (/timed out|network|fetch/i.test(raw)) { return 'That took too long. Check your connection and try again.'; }
    return {
        email: 'We could not send the code. Check your email address and try again.',
        code: 'We could not sign you in with that code. Try again, or ask for a new code.',
        oauth: 'That sign-in did not finish. Try again, or use your email.',
        wallet: 'We could not open your Solana account. Try again.',
        sign: 'Your Solana account could not sign. Try again.',
    }[stage] || 'Something went wrong with your Solana account. Try again.';
}

/** Friendly sentence + the technical detail, e.g. "That took too long… (Details: code · PrivyTimeout: Privy login: timed out…)". */
export function accountErrorMessage(error, stage) {
    const friendly = friendlyMessage(error, stage);
    const detail = error && error.load && error.cause ? errorDetail(error.cause) : errorDetail(error);
    return detail ? friendly + ' (Details: ' + detail + ')' : friendly;
}

/** console.error with the [privy] prefix + the SDK state the provider attached (no tokens). */
export function reportAccountError(stage, error) {
    try {
        // eslint-disable-next-line no-console
        console.error('[privy] ' + stage + ' failed:', error, error && error.state ? error.state : '');
    } catch (e) { /* no console */ }
}

/** The demo account of ?mock=1 pages (never signs). code 000000 = wrong code; "fail" in the email = rate limited. */
export function createDemoAccount({address, speed = 1, storage = null, passkeys = 0} = {}) {
    const pause = (ms) => new Promise((resolve) => setTimeout(resolve, ms / Math.max(0.1, Number(speed) || 1)));
    const KEY = 'flovatar.sol-account.demo.v1';
    let memory = null;
    const read = () => { if (!storage) { return memory; } try { return JSON.parse(storage.getItem(KEY) || 'null'); } catch (e) { return null; } };
    const write = (s) => { memory = s; if (storage) { try { storage.setItem(KEY, JSON.stringify(s)); } catch (e) { /* memory only */ } } };
    let pending = '';
    const pub = (s) => (s && s.signedIn ? {userId: 'demo', email: s.email, address: s.address || null, passkeys: s.passkeys || 0} : null);
    return {
        id: 'privy',
        isMock: true,
        loginMethods: ['email'],
        async init() { await pause(150); return true; },
        async restore() { await pause(100); return pub(read()); },
        async sendCode(email) { await pause(400); if (/fail/i.test(email)) { throw new Error('too_many_requests'); } pending = String(email); },
        async verifyCode(code) {
            await pause(400);
            if (!pending) { throw new Error('no code was sent'); }
            if (String(code) === '000000') { const e = new Error('Invalid email and code combination'); e.privyErrorCode = 'invalid_credentials'; throw e; }
            const known = read();
            const s = known && known.email === pending ? known : {email: pending, passkeys, address: null};
            s.signedIn = true;
            write(s);
            return pub(s);
        },
        oauthPending: () => false,
        async savePasskey() {
            await pause(500);
            if (/nopasskey/.test(String((typeof window !== 'undefined' && window.location && window.location.search) || ''))) { const e = new Error('The operation either timed out or was not allowed.'); e.name = 'NotAllowedError'; throw e; }
            const s = read(); if (!s || !s.signedIn) { throw new Error('not signed in'); }
            s.passkeys = (s.passkeys || 0) + 1; write(s); return pub(s);
        },
        async signInWithPasskey() {
            await pause(500);
            const s = read() || {email: 'you@example.com', passkeys: 1, address: null};
            s.passkeys = Math.max(1, s.passkeys || 0); s.signedIn = true; write(s); return pub(s);
        },
        async ensureWallet() { await pause(300); const s = read(); if (!s || !s.signedIn) { throw new Error('not signed in'); } s.address = address; write(s); return address; },
        session: () => pub(read()),
        async signTransaction() { throw new Error('the demo never signs'); },
        async signMessage() { throw new Error('the demo never signs'); },
        async logout() { const s = read(); if (s) { s.signedIn = false; write(s); } },
    };
}
