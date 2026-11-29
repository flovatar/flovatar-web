// Unit tests for the account-menu admin entry helpers: `node --test tests/js/*.test.mjs`
import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import {ADMIN_PATH, INTENT_TTL_MS, clickAction, makeIntent, normAddr, readIntent, resumeAction, serverMatches} from '../../resources/js/standalone/admin-entry-core.mjs';

const root = path.resolve(path.dirname(new URL(import.meta.url).pathname), '../..');
const A = '0x2a0eccae942667be';
const B = '0x989eaeed9ce94cd2';

test('addresses are compared lower case with 0x', () => {
    assert.equal(normAddr('0x2A0ECCAE942667BE'), A);
    assert.equal(normAddr('2a0eccae942667be'), A);
    assert.equal(normAddr(null), '');
    assert.equal(normAddr('  '), '');
    assert.ok(serverMatches({authenticated: true, address: '0x2A0ECCAE942667BE'}, A));
    assert.ok(!serverMatches({authenticated: false, address: A}, A));
    assert.ok(!serverMatches({authenticated: true, address: B}, A));
    assert.ok(!serverMatches({authenticated: true, address: null}, ''));
    assert.ok(!serverMatches(null, A));
});

test('click: open with a matching server session, else signature login', () => {
    assert.equal(clickAction({authenticated: true, address: A}, A), 'open');
    assert.equal(clickAction({authenticated: false, address: null}, A), 'login', 'connected wallet, no server session');
    assert.equal(clickAction({authenticated: true, address: B}, A), 'login', 'server session of another wallet');
    assert.equal(clickAction(null, A), 'login', '/login/nonce failed');
    assert.equal(clickAction({authenticated: true, address: B}, null), 'open', 'no wallet connected, server session');
    assert.equal(clickAction({authenticated: false}, null), 'connect');
});

test('intent survives the reload only for a short while', () => {
    const now = 1_800_000_000_000;
    const raw = makeIntent('0x2A0ECCAE942667BE', now);
    assert.deepEqual(readIntent(raw, now + 1000), {a: A, t: now});
    assert.equal(readIntent(raw, now + INTENT_TTL_MS + 1), null, 'expired');
    assert.equal(readIntent(raw, now - 2 * 60 * 1000), null, 'from the future');
    for (const bad of [null, '', '{', '[]', '{"a":"x","t":1}', JSON.stringify({a: A}), JSON.stringify({a: '0x' + 'f'.repeat(17), t: now})]) {
        assert.equal(readIntent(bad, now), null, String(bad));
    }
});

test('resume: open only when the new session belongs to the wallet that asked', () => {
    const intent = {a: A, t: 1};
    assert.equal(resumeAction(intent, {authenticated: true, address: A}), 'open');
    assert.equal(resumeAction(intent, {authenticated: false, address: null}), 'drop');
    assert.equal(resumeAction(intent, {authenticated: true, address: B}), 'drop');
    assert.equal(resumeAction(null, {authenticated: true, address: A}), 'none');
    assert.equal(ADMIN_PATH, '/admin');
});

test('entry script: no admin address list, signature login via the site login, wired into the build', () => {
    const src = fs.readFileSync(path.join(root, 'resources/js/standalone/admin-entry.js'), 'utf8')
        + fs.readFileSync(path.join(root, 'resources/js/standalone/admin-entry-core.mjs'), 'utf8');
    assert.ok(!/0x[0-9a-f]{16}/i.test(src), 'no hardcoded addresses');
    assert.match(src, /window\.walletLogin\(\)/);
    assert.match(src, /sessionStorage/);
    assert.match(src, /login-failed/);
    const mix = fs.readFileSync(path.join(root, 'webpack.mix.js'), 'utf8');
    assert.match(mix, /standalone\/admin-entry\.js', 'fx\/a\.js'/);
    const app = fs.readFileSync(path.join(root, 'resources/js/app.js'), 'utf8');
    assert.ok(!/admin-entry/.test(app), 'not part of the public app bundle');
});

// Runs the real entry script against a minimal fake browser (window, document, sessionStorage, site login helpers).
async function loadEntry({serverAuth, user, intent, readyState = 'complete'}) {
    const os = await import('node:os');
    const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'admin-entry-'));
    for (const f of ['admin-entry.js', 'admin-entry-core.mjs']) {
        fs.copyFileSync(path.join(root, 'resources/js/standalone', f), path.join(dir, f.replace(/\.js$/, '.mjs')));
    }
    const storage = new Map(intent ? [['fl_admin_go', intent]] : []);
    const listeners = {doc: {}, win: {}};
    const log = {assign: [], walletLogin: 0, nonceLoads: 0, authenticate: 0};
    const win = {
        user, serverAuth: {authenticated: false, address: null},
        sessionStorage: {getItem: (k) => storage.get(k) ?? null, setItem: (k, v) => storage.set(k, String(v)), removeItem: (k) => storage.delete(k)},
        location: {assign: (u) => log.assign.push(u)},
        loginNoncePromise: null,
        loadLoginNonce() { log.nonceLoads++; win.serverAuth = {...serverAuth}; win.loginNoncePromise = Promise.resolve(serverAuth); return win.loginNoncePromise; },
        ensureLoginNonce() { return win.loginNoncePromise || win.loadLoginNonce(); },
        walletLogin() { log.walletLogin++; },
        fcl: {authenticate() { log.authenticate++; }},
        addEventListener: (t, fn) => { (listeners.win[t] ||= []).push(fn); },
    };
    const doc = {readyState, addEventListener: (t, fn) => { (listeners.doc[t] ||= []).push(fn); }};
    globalThis.window = win;
    globalThis.document = doc;
    await import(path.join(dir, 'admin-entry.mjs') + '?' + Math.random());
    const flush = () => new Promise((r) => setTimeout(r, 5));
    await flush();
    const click = async () => {
        let prevented = false;
        const entry = {};
        const target = {closest: (sel) => (sel === '[data-admin-entry]' ? entry : null)};
        for (const fn of listeners.doc.click || []) fn({target, preventDefault() { prevented = true; }, stopPropagation() {}});
        await flush();
        return prevented;
    };
    const fire = (t) => (listeners.win[t] || []).forEach((fn) => fn({}));
    return {win, storage, log, click, fire, flush};
}

test('entry script: connected admin with a server session goes straight to /admin', async () => {
    const b = await loadEntry({serverAuth: {authenticated: true, address: A}, user: {addr: A}});
    assert.equal(await b.click(), true, 'link navigation replaced');
    assert.deepEqual(b.log.assign, ['/admin']);
    assert.equal(b.log.walletLogin, 0);
    assert.equal(b.storage.size, 0);
});

test('entry script: wallet connected without server session → signature login, then /admin after the reload', async () => {
    const b = await loadEntry({serverAuth: {authenticated: false, address: null}, user: {addr: A}});
    await b.click();
    assert.equal(b.log.walletLogin, 1);
    assert.deepEqual(b.log.assign, []);
    const intent = b.storage.get('fl_admin_go');
    assert.equal(JSON.parse(intent).a, A);
    // the login succeeded → page reload → the script runs again with the stored intent and a fresh server session
    const after = await loadEntry({serverAuth: {authenticated: true, address: A}, user: {addr: A}, intent});
    assert.deepEqual(after.log.assign, ['/admin']);
    assert.equal(after.storage.size, 0, 'intent consumed');
});

test('entry script: refused signature drops the intent; a stale intent never redirects', async () => {
    const b = await loadEntry({serverAuth: {authenticated: false, address: null}, user: {addr: A}});
    await b.click();
    assert.equal(b.storage.size, 1);
    b.fire('transaction-error');
    assert.equal(b.storage.size, 0);

    const other = await loadEntry({serverAuth: {authenticated: true, address: B}, user: {addr: B}, intent: makeIntent(A, Date.now())});
    assert.deepEqual(other.log.assign, [], 'session of another wallet');
    assert.equal(other.storage.size, 0);
    const old = await loadEntry({serverAuth: {authenticated: true, address: A}, user: {addr: A}, intent: makeIntent(A, Date.now() - INTENT_TTL_MS - 5000)});
    assert.deepEqual(old.log.assign, [], 'expired intent');
});

test('entry script: server session of another wallet → signature login with the connected one', async () => {
    const b = await loadEntry({serverAuth: {authenticated: true, address: B}, user: {addr: A}});
    await b.click();
    assert.equal(b.log.walletLogin, 1);
    assert.equal(b.log.nonceLoads, 2, 'a cached "logged in" answer is re-checked');
    assert.deepEqual(b.log.assign, []);
});
