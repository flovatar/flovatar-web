// The Solana account helpers shared by the Portal, Islands and FUB pages (resources/js/sol-account/account.mjs).
import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import {fileURLToPath} from 'node:url';
import {
    parseLoginMethods, socialMethods, isEmail, platformPasskeyAvailable, devicePasskeyCapable, shouldOfferPasskey, passkeyOfferSkipped,
    skipPasskeyOffer, PASSKEY_SKIP_KEY, errorDetail, friendlyMessage, accountErrorMessage, createDemoAccount,
} from '../../resources/js/sol-account/account.mjs';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const memory = () => { const d = {}; return {getItem: (k) => (k in d ? d[k] : null), setItem: (k, v) => { d[k] = String(v); }, d}; };

test('login methods: PORTAL_PRIVY_LOGIN_METHODS filtered, fixed order, never empty; email renders no social button', () => {
    assert.deepEqual(parseLoginMethods('email'), ['email']);
    assert.deepEqual(parseLoginMethods(''), ['email']);
    assert.deepEqual(parseLoginMethods(undefined), ['email']);
    assert.deepEqual(parseLoginMethods(' Apple, email ,google,sms,passkey'), ['email', 'google', 'apple']);
    assert.deepEqual(parseLoginMethods(['twitter', 'discord']), ['discord', 'twitter']);
    assert.deepEqual(socialMethods('email'), []);
    assert.deepEqual(socialMethods('email,google'), ['google']);
    assert.equal(isEmail('a@b.co'), true);
    assert.equal(isEmail('a@b'), false);
});

test('platform passkey check: true only when isUserVerifyingPlatformAuthenticatorAvailable() resolves true', async () => {
    assert.equal(await platformPasskeyAvailable({}), false);
    assert.equal(await platformPasskeyAvailable({PublicKeyCredential: function () {}}), false);
    const pkc = (v) => Object.assign(function () {}, {isUserVerifyingPlatformAuthenticatorAvailable: v});
    assert.equal(await platformPasskeyAvailable({PublicKeyCredential: pkc(async () => true)}), true);
    assert.equal(await platformPasskeyAvailable({PublicKeyCredential: pkc(async () => false)}), false);
    assert.equal(await platformPasskeyAvailable({PublicKeyCredential: pkc(async () => { throw new Error('x'); })}), false);
    // demo pages can force it for QA; real pages ignore the query
    assert.equal(await devicePasskeyCapable({mock: true, query: new URLSearchParams('passkey=1')}), true);
    assert.equal(await devicePasskeyCapable({mock: true, query: new URLSearchParams('passkey=0')}), false);
});

test('"Add Face ID" card: email sign-ins only, capable device, no passkey yet, not skipped; Skip is remembered', () => {
    const base = {method: 'email', passkeys: 0, capable: true, skipped: false};
    assert.equal(shouldOfferPasskey(base), true);
    assert.equal(shouldOfferPasskey({...base, method: 'passkey'}), false);
    assert.equal(shouldOfferPasskey({...base, method: 'restore'}), false);
    assert.equal(shouldOfferPasskey({...base, method: 'phantom'}), false);
    assert.equal(shouldOfferPasskey({...base, capable: false}), false);
    assert.equal(shouldOfferPasskey({...base, passkeys: 1}), false);
    assert.equal(shouldOfferPasskey({...base, skipped: true}), false);
    const s = memory();
    assert.equal(passkeyOfferSkipped(s), false);
    skipPasskeyOffer(s);
    assert.equal(passkeyOfferSkipped(s), true);
    assert.ok(s.d[PASSKEY_SKIP_KEY]);
    const broken = {getItem() { throw new Error('denied'); }, setItem() { throw new Error('denied'); }};
    assert.equal(passkeyOfferSkipped(broken), false);
    skipPasskeyOffer(broken); // no throw
});

test('errors: friendly sentence + short technical detail (code, name, message, cause; truncated)', () => {
    const wrong = Object.assign(new Error('Invalid email and code combination'), {privyErrorCode: 'invalid_credentials', step: 'code'});
    assert.match(friendlyMessage(wrong, 'code'), /not right/);
    assert.equal(accountErrorMessage(wrong, 'code'), 'That code is not right, or it expired. Check the email and try again. (Details: code · invalid_credentials: Invalid email and code combination)');
    const slow = Object.assign(new Error('Privy login: timed out after 45 s'), {name: 'PrivyTimeout', step: 'code'});
    assert.match(accountErrorMessage(slow, 'code'), /^That took too long\. .*\(Details: code · PrivyTimeout: Privy login: timed out after 45 s\)$/);
    assert.match(friendlyMessage(new Error('too_many_requests'), 'email'), /Too many/);
    assert.match(friendlyMessage(Object.assign(new Error('x'), {privyErrorCode: 'invalid_origin'}), 'email'), /not set up for this site/);
    const closed = Object.assign(new Error('The operation either timed out or was not allowed.'), {name: 'NotAllowedError'});
    assert.match(friendlyMessage(closed, 'passkey'), /still signed in/);
    assert.match(friendlyMessage(closed, 'signin'), /sign in with your email/);
    assert.match(friendlyMessage(new Error('boom'), 'passkey'), /still signed in/);
    assert.match(friendlyMessage(new Error('Failed to fetch dynamically imported module: https://x/js/portal-privy/index.js'), 'email'), /could not load/);
    const load = Object.assign(new Error('The sign-in script did not load'), {load: true, cause: new TypeError('NetworkError when attempting to fetch resource.')});
    assert.match(accountErrorMessage(load, 'load'), /could not load.*\(Details: TypeError: NetworkError when attempting to fetch resource\.\)/);
    assert.match(friendlyMessage(new Error('boom'), 'wallet'), /could not open your Solana account/);
    assert.match(friendlyMessage(new Error('boom'), 'code'), /could not sign you in with that code/);
    assert.match(friendlyMessage(new Error('boom'), 'email'), /could not send the code/);
    assert.equal(errorDetail(new Error('x'.repeat(400))).length, 160);
    assert.equal(errorDetail(null), '');
    assert.equal(errorDetail('plain'), 'plain');
    assert.match(errorDetail(Object.assign(new Error('outer'), {cause: new Error('inner')})), /outer ← inner/);
    // the old copy is gone: no "Face ID account" in any sentence, no jargon in the friendly part
    for (const stage of ['email', 'code', 'wallet', 'passkey', 'signin', 'load', 'sign', 'oauth']) {
        const m = friendlyMessage(new Error('x'), stage);
        assert.equal(/Face ID account|privy|webauthn|sdk|credential/i.test(m), false, stage + ': ' + m);
    }
});

test('demo account: email -> code -> account, optional passkey, wrong code, cancel', async () => {
    const a = createDemoAccount({address: 'DemoAddr1111111111111111111111111111111111', speed: 1000});
    assert.equal(await a.restore(), null);
    await assert.rejects(a.sendCode('fail@x.io'), /too_many/);
    await a.sendCode('me@x.io');
    await assert.rejects(a.verifyCode('000000'), (e) => e.privyErrorCode === 'invalid_credentials');
    assert.deepEqual(await a.verifyCode('123456'), {userId: 'demo', email: 'me@x.io', address: null, passkeys: 0});
    assert.equal(await a.ensureWallet(), 'DemoAddr1111111111111111111111111111111111');
    assert.equal((await a.savePasskey()).passkeys, 1);
    await assert.rejects(a.signTransaction(), /never signs/);
    await a.logout();
    assert.equal(a.session(), null);
});

test('no page keeps a mandatory passkey step or the old "Face ID account" copy', () => {
    const files = [
        'resources/js/portal/index.js', 'resources/views/portal.blade.php',
        'resources/js/sol-islands/index.js', 'resources/js/sol-islands/wallet.mjs', 'resources/views/sol-islands/layout.blade.php',
        'resources/js/solfub/index.js', 'resources/js/solfub/wallet.mjs', 'resources/views/solfub/partials/wallet.blade.php',
        'resources/portal-privy/src/index.jsx',
    ];
    for (const f of files) {
        const src = fs.readFileSync(path.join(root, f), 'utf8');
        assert.equal(/Face ID account|Save with Face ID|hasPasskey|stage === 'passkey'/.test(src), false, f);
    }
    // all three pages use the same shared helpers
    for (const f of ['resources/js/portal/index.js', 'resources/js/sol-islands/index.js', 'resources/js/solfub/index.js']) {
        const src = fs.readFileSync(path.join(root, f), 'utf8');
        assert.match(src, /from '\.\.\/sol-account\/account\.mjs'/, f);
        assert.match(src, /shouldOfferPasskey\(/, f);
        assert.match(src, /skipPasskeyOffer\(\)/, f);
    }
});
