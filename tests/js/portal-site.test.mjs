// node --test tests/js/portal-site.test.mjs — the site's navigation round the Portal (Solana host, docs/PORTAL.md
// § Site navigation): the stylesheet that carries it must never restyle the page's own markup, the two wallets of the
// page follow each other by the rules of resources/js/portal/site-wallet.mjs, and they share one account provider.
import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import {fileURLToPath} from 'node:url';
import {createRequire} from 'node:module';
import {
    portalWalletFor, siteWalletFor, siteWalletAction, siteWalletToConnect, siteWalletToRelease, siteWalletMismatch,
} from '../../resources/js/portal/site-wallet.mjs';
import {sharedAccountProvider, accountProviderKey} from '../../resources/js/sol-account/account.mjs';
import {accountAdapter} from '../../resources/js/sol-wallet/core.mjs';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const read = (p) => fs.readFileSync(path.join(root, p), 'utf8');

const A = '7xKXtg2CW87d97TXJSDpbD5jBkheTqA83TZRuJosgAsU';
const B = '9WzDXwBbmkg8ZTbNMqUxvQRAyrZzDsGYdLVL9zYtAWWM';
const nav = (address, wallet, signedIn = false) => ({address: address || null, signedIn, wallet: wallet ? {id: wallet, name: wallet, kind: 'x'} : null});

// ------------------------------------------------------------------------------------------------ two wallets, one account

test('wallet names: the navigation\'s ids map to the page\'s own wallets and back', () => {
    assert.deepEqual(['email', 'phantom', 'solflare', 'backpack', 'glow', ''].map(portalWalletFor), ['privy', 'phantom', 'solflare', 'backpack', null, null]);
    assert.deepEqual(['privy', 'phantom', 'demo', ''].map(siteWalletFor), ['email', 'phantom', null, null]);
});

test('rule 1: the navigation is connected and the page has no destination: the page takes the same account', () => {
    assert.deepEqual(siteWalletAction({snap: nav(A, 'phantom', true), payer: '', wallet: ''}), {do: 'adopt', wallet: 'phantom', address: A});
    assert.deepEqual(siteWalletAction({snap: nav(A, 'email')}), {do: 'adopt', wallet: 'privy', address: A});
    // a wallet the page has no button for, a session without its wallet, nobody: the holder chooses in step 1
    assert.equal(siteWalletAction({snap: nav(A, 'glow', true)}).do, 'nothing');
    assert.equal(siteWalletAction({snap: nav(A, null, true)}).do, 'nothing');
    assert.equal(siteWalletAction({snap: nav(null, null)}).do, 'nothing');
    assert.equal(siteWalletAction({snap: null}).do, 'nothing');
    // not while the holder is in the middle of the page's own sign-in
    assert.equal(siteWalletAction({snap: nav(A, 'phantom'), busy: true}).do, 'nothing');
});

test('rule 3: a chosen destination is never changed from outside, and nothing moves during a crossing or in the demo', () => {
    assert.equal(siteWalletAction({snap: nav(A, 'phantom', true), payer: B, wallet: 'solflare'}).do, 'nothing');
    assert.equal(siteWalletAction({snap: nav(A, 'phantom', true), payer: A, wallet: 'phantom'}).do, 'nothing');
    assert.equal(siteWalletAction({snap: nav(A, 'phantom'), locked: true}).do, 'nothing');
    assert.equal(siteWalletAction({snap: nav(null, null), last: nav(A, 'phantom'), payer: A, wallet: 'phantom', locked: true}).do, 'nothing');
    assert.equal(siteWalletAction({snap: nav(A, 'phantom'), mock: true}).do, 'nothing');
    assert.equal(siteWalletToConnect({snap: nav(null, null), payer: A, wallet: 'privy', mock: true}), null);
    assert.equal(siteWalletToRelease({snap: nav(A, 'email'), payer: A, mock: true}), false);
});

test('rule 2: the page gets a destination and the navigation shows nobody (or the same address): it connects the same account', () => {
    assert.equal(siteWalletToConnect({snap: nav(null, null), payer: A, wallet: 'phantom'}), 'phantom');
    assert.equal(siteWalletToConnect({snap: nav(null, null), payer: A, wallet: 'privy'}), 'email');
    assert.equal(siteWalletToConnect({snap: nav(A, null, true), payer: A, wallet: 'solflare'}), 'solflare', 'signed in before with this address: the wallet joins its session');
    assert.equal(siteWalletToConnect({snap: null, payer: A, wallet: 'backpack'}), 'backpack');
    // already connected there, another account shown there, a demo wallet, no destination: hands off
    assert.equal(siteWalletToConnect({snap: nav(A, 'phantom'), payer: A, wallet: 'phantom'}), null);
    assert.equal(siteWalletToConnect({snap: nav(B, null, true), payer: A, wallet: 'phantom'}), null);
    assert.equal(siteWalletToConnect({snap: nav(null, null), payer: A, wallet: 'demo'}), null);
    assert.equal(siteWalletToConnect({snap: nav(null, null), payer: '', wallet: 'phantom'}), null);
});

test('rule 4: leaving the account in one place lets go of it in the other, only when it is the same account', () => {
    // the navigation disconnects the account the page uses
    assert.deepEqual(siteWalletAction({snap: nav(null, null), last: nav(A, 'phantom', true), payer: A, wallet: 'phantom'}), {do: 'release'});
    assert.deepEqual(siteWalletAction({snap: nav(null, null), last: nav(A, 'email', true), payer: A, wallet: 'privy'}), {do: 'release'});
    assert.equal(siteWalletAction({snap: nav(null, null), last: nav(B, 'phantom', true), payer: A, wallet: 'solflare'}).do, 'nothing', 'another account');
    assert.equal(siteWalletAction({snap: nav(null, null), last: nav(A, 'phantom'), payer: A, wallet: 'solflare'}).do, 'nothing', 'same address, another wallet: not ours');
    assert.equal(siteWalletAction({snap: nav(null, null), last: null, payer: A, wallet: 'phantom'}).do, 'nothing', 'the navigation never had it');
    // the page disconnects: the navigation follows when it shows that account (connected or session only)
    assert.equal(siteWalletToRelease({snap: nav(A, 'phantom', true), payer: A}), true);
    assert.equal(siteWalletToRelease({snap: nav(A, null, true), payer: A}), true);
    assert.equal(siteWalletToRelease({snap: nav(B, 'phantom', true), payer: A}), false);
    assert.equal(siteWalletToRelease({snap: nav(null, null), payer: A}), false);
    assert.equal(siteWalletToRelease({snap: nav(A, 'phantom'), payer: ''}), false);
});

test('rule 5: two different accounts stay as they are and step 1 names the one in the menu', () => {
    assert.equal(siteWalletMismatch({snap: {address: B, wallet: 'phantom'}, payer: A}), B);
    assert.equal(siteWalletMismatch({snap: {address: A, wallet: 'phantom'}, payer: A}), '');
    assert.equal(siteWalletMismatch({snap: {address: '', wallet: ''}, payer: A}), '');
    assert.equal(siteWalletMismatch({snap: {address: B, wallet: 'phantom'}, payer: ''}), '');
    assert.equal(siteWalletMismatch({snap: {address: B, wallet: 'phantom'}, payer: A, mock: true}), '');
});

test('no loop: each side\'s reaction leaves the other with nothing to do', () => {
    // navigation connects -> page adopts -> (page asks: connect the navigation?) no
    assert.equal(siteWalletToConnect({snap: nav(A, 'phantom', true), payer: A, wallet: 'phantom'}), null);
    // page connects -> navigation follows -> (navigation changed: adopt / release?) nothing
    assert.equal(siteWalletAction({snap: nav(A, 'phantom'), last: nav(null, null), payer: A, wallet: 'phantom'}).do, 'nothing');
    // navigation disconnects -> page releases -> (page asks: release the navigation?) no
    assert.equal(siteWalletToRelease({snap: nav(null, null), payer: A}), false);
    // page disconnects -> navigation releases -> (navigation changed) nothing: the page has no account any more
    assert.equal(siteWalletAction({snap: nav(null, null), last: nav(A, 'phantom'), payer: '', wallet: ''}).do, 'nothing');
});

// ------------------------------------------------------------------------------------------------ one account provider

test('one account provider per page: the page and the navigation get the same one, created once', async () => {
    const scope = {};
    const cfg = {appId: 'app', clientId: '', cluster: 'devnet', loginMethods: ['email']};
    let made = 0;
    const create = async () => { made++; return {n: made}; };
    const [a, b] = await Promise.all([sharedAccountProvider(cfg, create, scope), sharedAccountProvider({...cfg, loginMethods: 'email'}, create, scope)]);
    assert.equal(a, b);
    assert.equal(made, 1);
    // another app, cluster or set of sign-in methods is another provider
    assert.notEqual(await sharedAccountProvider({...cfg, appId: 'other'}, create, scope), a);
    assert.notEqual(await sharedAccountProvider({...cfg, loginMethods: ['email', 'google']}, create, scope), a);
    assert.equal(accountProviderKey({appId: 'app', cluster: 'mainnet'}), accountProviderKey({appId: 'app', cluster: 'mainnet-beta'}));
    assert.equal(accountProviderKey({appId: 'app', cluster: 'localnet'}), accountProviderKey({appId: 'app', cluster: 'devnet'}));
    assert.notEqual(accountProviderKey({appId: 'app', cluster: 'devnet'}), accountProviderKey({appId: 'app', cluster: 'mainnet-beta'}));
    // a creation that failed is forgotten: the next call tries again
    const fresh = {};
    let tries = 0;
    await assert.rejects(sharedAccountProvider(cfg, async () => { tries++; throw new Error('script did not load'); }, fresh));
    await new Promise((r) => setTimeout(r, 0));
    assert.deepEqual(await sharedAccountProvider(cfg, async () => { tries++; return {ok: true}; }, fresh), {ok: true});
    assert.equal(tries, 2);
});

test('the navigation\'s account adapter and the page\'s loader really share: one createPrivyProvider, one init', async () => {
    const scope = {};
    const log = [];
    const provider = {init: async () => { log.push('init'); }, ensureWallet: async () => A, restore: async () => ({address: A})};
    const chunk = {createPrivyProvider: (cfg) => { log.push('create:' + cfg.cluster); return provider; }};
    const share = (cfg, create) => sharedAccountProvider(cfg, create, scope);
    // the navigation (sol-wallet accountAdapter)...
    const adapter = accountAdapter({appId: 'app', chunk: '/x.js', loginMethods: ['email']}, 'devnet', async () => chunk, share);
    // ...and the page (resources/js/portal/index.js loadFace), asking at the same moment
    const cfg = {appId: 'app', clientId: '', cluster: 'devnet', loginMethods: ['email']};
    const page = sharedAccountProvider(cfg, async () => { const made = chunk.createPrivyProvider(cfg); await made.init(); return made; }, scope);
    assert.equal(await adapter.connect(), A);
    assert.equal(await page, provider);
    assert.deepEqual(log, ['create:devnet', 'init']);
    // without `share` (every other page) the adapter keeps a provider of its own, as before
    const alone = accountAdapter({appId: 'app', chunk: '/x.js'}, 'devnet', async () => chunk);
    await alone.connect();
    assert.deepEqual(log, ['create:devnet', 'init', 'create:devnet', 'init']);
});

test('wiring: the page skips the FCL guard, shares the provider, and leaves the demo alone', () => {
    const wallet = read('resources/js/sol-wallet/index.js');
    assert.match(wallet, /if \(BOOT\.fclGuard === false\) \{ return; \}/, 'the Portal connects a real Flow wallet: no FCL guard there');
    assert.match(wallet, /accountAdapter\(accountBoot, [^)]*accountLoader\(\), MOCK \? undefined : sharedAccountProvider\)/);
    assert.match(wallet, /markReady\(s\)/, 'FlovatarWallet.ready resolves after the first restore');
    const blade = read('resources/views/portal.blade.php');
    assert.match(blade, /array_merge\(\\App\\Support\\SolanaLogin::bootstrap\(\), \['fclGuard' => false\]\)/);
    assert.ok(!/chain-welcome/.test(blade.replace(/\{\{--[\s\S]*?--\}\}/g, '')), 'the first-visit banner is not included on the Portal');
    const page = read('resources/js/portal/index.js');
    assert.match(page, /sharedAccountProvider\(cfg, async \(\) =>/);
    assert.match(page, /if \(!fw \|\| typeof fw\.on !== 'function' \|\| typeof fw\.snapshot !== 'function' \|\| MOCK\) \{ return; \}/, 'no following in the demo, none without the navigation');
    assert.match(page, /fw\.connect\(id, \{signIn: false, silent: true\}\)/, 'the navigation follows without a signature or a prompt');
    assert.match(page, /await this\.faceRestore\(false\)/, 'an account taken from the navigation does not skip step 1');
});

// ------------------------------------------------------------------------------------------------ the stylesheet

test('portal-site.css styles the navigation and footer only: nothing in it can match the page\'s own markup', () => {
    const sass = createRequire(import.meta.url)('sass');
    const css = sass.compile(path.join(root, 'resources/scss/portal-site.scss'), {
        loadPaths: [path.join(root, 'resources/scss'), path.join(root, 'node_modules')], style: 'expanded', logger: sass.Logger.silent,
    }).css;
    // every selector of the sheet (at-rule preludes and keyframe steps dropped)
    const selectors = [];
    for (const m of css.replace(/\/\*[\s\S]*?\*\//g, '').matchAll(/(^|[{}])\s*([^{}@]+?)\s*\{/g)) {
        const text = m[2].trim();
        if (!text || /^(from|to|\d+(\.\d+)?%)(\s*,\s*(from|to|\d+(\.\d+)?%))*$/.test(text)) { continue; }
        selectors.push(...text.split(/,(?![^()]*\))/).map((s) => s.trim()).filter(Boolean));
    }
    assert.ok(selectors.length > 400, 'the sheet was parsed (' + selectors.length + ' selectors)');
    // roots of the site chrome: a selector that names one of them cannot match inside the page's own `.pt`
    const ANCHORS = ['#main-nav', '#footer', '.pt-site', '.v2-solw', '.v2-chain', '.sol-welcome', '.v2-flow-only', '.hv-portal', '#env-banner'];
    const loose = selectors.filter((s) => !ANCHORS.some((a) => s.includes(a)));
    // what is left may only start from one of the site's own class names (never a bare element, never `*`)...
    const SITE_CLASSES = /^(\.site-v2(\.[\w-]+)*\s+)?(\.(btn|v2-btn|v2-lnk|user-menu|sub-menu|modal-wrapper|ellipsis|clearfix|icon-[\w-]+|nav-active)\b|\[class[\^*]=["' ]*icon-["']?\]|#nav\b|#nav-[\w-]+|#sub-nav-[\w-]+)/;
    const TOKENS = /^\.site-v2(\.chain-solana)?$/; // the design tokens (custom properties only, checked below)
    const bad = loose.filter((s) => !SITE_CLASSES.test(s) && !TOKENS.test(s));
    assert.deepEqual(bad, [], 'selectors that could reach the page\'s own markup');
    for (const m of css.matchAll(/(^|\})\s*\.site-v2(\.chain-solana)?\s*\{([^}]*)\}/g)) {
        const props = m[3].split(';').map((d) => d.trim()).filter(Boolean).map((d) => d.split(':')[0].trim());
        assert.deepEqual(props.filter((p) => !p.startsWith('--')), [], 'body.site-v2 gets custom properties only');
    }
    // ...and the page's own markup uses none of those names
    const blade = read('resources/views/portal.blade.php');
    const own = blade.slice(blade.indexOf('<div class="pt" x-data="portal"'), blade.indexOf("@include('partials.v2.footer')"));
    // (static class attributes; the Alpine class bindings of the page only ever add is-* / pt-* names)
    const used = new Set([...own.matchAll(/(?<![:\w-])class="([^"]*)"/g)].flatMap((m) => m[1].split(/\s+/)).filter(Boolean));
    const siteNames = new Set(loose.flatMap((s) => [...s.matchAll(/\.([A-Za-z_][\w-]*)/g)].map((m) => m[1])));
    assert.deepEqual([...used].filter((c) => siteNames.has(c)), [], 'class names shared by the page and the site sheet');
    assert.ok([...used].every((c) => c.startsWith('pt-') || c.startsWith('is-') || c === 'pt'), 'the page\'s classes are pt-* / is-*: ' + [...used].filter((c) => !c.startsWith('pt-') && !c.startsWith('is-') && c !== 'pt').join(' '));
    // same partials as the site compiles, in the same order (the navigation cannot drift)
    const scss = read('resources/scss/portal-site.scss');
    const order = ['layouts/buttons', 'layouts/header', 'v2/buttons', 'v2/nav', 'v2/chain', 'v2/wallet', 'v2/footer'].map((p) => scss.indexOf("@import '" + p + "';"));
    assert.ok(order.every((i, n) => i > 0 && (n === 0 || i > order[n - 1])), 'partials imported in site order');
    assert.match(read('resources/scss/layouts/_common.scss'), /@import 'buttons';/, 'app.css still gets the buttons from the same partial');
});
