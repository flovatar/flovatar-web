#!/usr/bin/env node
// End-to-end smoke of the Solana site + the Flow host (docs/SOLANA-SITE.md §E2E smoke; W1). Read-only by default.
//
//   BASE_SOL=https://solana-staging.flovatar.com BASE_FLOW=https://testnet.flovatar.com node tests/e2e/solana-site-smoke.mjs
//
// What it checks (Playwright Chromium, desktop; one fresh browser context per group):
//   1. every Solana-host route of plan §1: HTTP status, no JS errors (console error / pageerror; failed resource loads
//      are warnings unless SMOKE_STRICT=1), key elements per page, noindex (meta + X-Robots-Tag), chain pill = Solana,
//      body class chain-solana, no Flow-wallet copy (Dapper / Blocto / Lilico / "Flow Wallet");
//   2. the first-visit banner: shown on the first page of a fresh browser, gone after "Got it" (also on the next page);
//   3. the Flow host unchanged markers: no Solana wallet bundle, no chain-solana, no banner, no noindex, no pill (unless
//      SMOKE_FLOW_PILL=1), no Flow→Solana links (unless SMOKE_FLOW_CROSSLINKS=1);
//   4. redirects without following them: other chain's address format (collection 0x… on Solana → Flow host, base58 on
//      Flow → Solana host, Flovatar /{id}/{base58} on Flow → Solana), a Flovatar /{id}/0x… on Solana stays (data pages
//      show every item), and a moved item on the Flow host → its Solana page (SMOKE_MOVED_ID);
//   5. sign-in with the injected test wallet (tests/e2e/sol-wallet-qa-wallet.js, "QA Wallet"): picker → connect → SIWS
//      signature checked by the server → /api/v2/auth/me authenticated;
//   6. ONLY with SMOKE_DEVNET_OK=1 and SMOKE_WALLET_KEY=<Solana keypair JSON of a devnet wallet that owns a Flovatar
//      wearing a Flobit>: an unequip + equip round trip of that Flobit through the real item page (owner tools → relay
//      /sol/api/send → devnet). The key stays in this process: the page gets the public key and a signing callback,
//      never the secret; the run refuses unless the page's cluster is devnet. Cost: two devnet fees.
//
// Env: BASE_SOL, BASE_FLOW (required) · SMOKE_FLOVATAR (12) SMOKE_FLOBOT (1) SMOKE_FLOBIT (72078) item ids that exist
//      on the Solana index · SMOKE_WALLET (F2XD8…: a wallet with items) · SMOKE_FLOW_ADDR (0x27407eda8e2bb47c) ·
//      SMOKE_MOVED_ID (empty = skip) · SMOKE_NOINDEX (1) · SMOKE_HOME_V2 (1: "/" = v2 home; 0: "/" = Portal) ·
//      SMOKE_PORTAL (0: also check /portal) · SMOKE_MARKET (1) SMOKE_BUILDERS (0) SMOKE_ISLANDS (1) SMOKE_FUB (1) ·
//      SMOKE_FLOW_PILL (0) SMOKE_FLOW_CROSSLINKS (0) · SMOKE_STRICT (0) · SMOKE_EQUIP_FLOVATAR (auto) ·
//      SMOKE_SHOTS (~/.hermes/cache/scratch/sol-site-smoke) screenshots + report.json ·
//      PLAYWRIGHT_DIR (dir with node_modules/playwright; default: the repo, else ~/.hermes/cache/scratch/solfub-devnet-pw).
// Exit 1 when any check FAILs.
import {createRequire} from 'node:module';
import crypto from 'node:crypto';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import {fileURLToPath} from 'node:url';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const env = (k, d = '') => (process.env[k] ?? d).trim();
const on = (k, d) => env(k, d) === '1';
const BASE_SOL = env('BASE_SOL').replace(/\/$/, '');
const BASE_FLOW = env('BASE_FLOW').replace(/\/$/, '');
if (!BASE_SOL || !BASE_FLOW) { console.error('BASE_SOL and BASE_FLOW are required'); process.exit(2); }
const SOL_ORIGIN = new URL(BASE_SOL).origin;
const FLOW_ORIGIN = new URL(BASE_FLOW).origin;
const ID = {flovatar: env('SMOKE_FLOVATAR', '12'), flobot: env('SMOKE_FLOBOT', '1'), flobit: env('SMOKE_FLOBIT', '72078')};
const WALLET = env('SMOKE_WALLET', 'F2XD8qRCD7eEwqU5du6184hPdCCycuE4BD9dSrbwt3Ht');
const FLOW_ADDR = env('SMOKE_FLOW_ADDR', '0x27407eda8e2bb47c');
const SHOTS = env('SMOKE_SHOTS', path.join(os.homedir(), '.hermes/cache/scratch/sol-site-smoke'));
fs.mkdirSync(SHOTS, {recursive: true});

function loadPlaywright() {
    const dirs = [env('PLAYWRIGHT_DIR'), ROOT, path.join(os.homedir(), '.hermes/cache/scratch/solfub-devnet-pw')].filter(Boolean);
    for (const d of dirs) {
        try { return createRequire(path.join(d, 'package.json'))('playwright'); } catch (e) { /* next */ }
    }
    console.error('playwright not found (set PLAYWRIGHT_DIR to a dir with node_modules/playwright)');
    process.exit(2);
}
const {chromium} = loadPlaywright();

// ------------------------------------------------------------------ results
const results = [];
function record(group, name, status, detail = '') {
    results.push({group, name, status, detail: String(detail).slice(0, 400)});
    const tag = status === 'PASS' ? 'PASS' : status === 'FAIL' ? 'FAIL' : status === 'WARN' ? 'WARN' : 'SKIP';
    console.log(`${tag}  [${group}] ${name}${detail ? ' — ' + String(detail).slice(0, 200) : ''}`);
}
const check = (group, name, ok, detail = '') => record(group, name, ok ? 'PASS' : 'FAIL', ok ? '' : detail);

// ------------------------------------------------------------------ Solana-host routes (plan §1)
const FLOW_ONLY = '[data-flow-only-note], [data-flow-only-link]';
const SOL_ROUTES = [
    {path: '/', sel: on('SMOKE_HOME_V2', '1') ? '[data-sol-home]' : '[data-sol-portal], #portal, .portal', note: 'home'},
    {path: '/portal', when: on('SMOKE_PORTAL', '0'), sel: '#portal, .portal, [data-portal]'},
    {path: '/login', sel: '[data-sol-login]'},
    {path: '/get-started', sel: 'main, .v2-sec'},
    {path: '/explore', sel: 'main, .v2-sec'},
    {path: '/story', sel: 'main, .v2-sec'},
    {path: '/dust', sel: '[data-sol-dust]'},
    {path: '/rankings', sel: '[data-sol-page="rankings"]'},
    {path: '/transactions', sel: '[data-sol-page="transactions"]'},
    {path: `/transactions/${WALLET}`, sel: '[data-sol-page="transactions"]'},
    {path: '/showroom', sel: '[data-sol-page="showroom"]'},
    {path: '/showroom/flobot', sel: '[data-sol-page="showroom"]'},
    {path: '/showroom/dust-collectible', sel: '[data-sol-page="showroom"]'},
    {path: `/flovatars/${ID.flovatar}`, sel: '[data-sol-page="item"][data-kind="flovatar"]'},
    {path: `/flovatars/${ID.flovatar}/${WALLET}`, sel: '[data-sol-page="item"]'},
    {path: `/flobots/${ID.flobot}`, sel: '[data-sol-page="item"]'},
    {path: `/components/${ID.flobit}`, sel: '[data-sol-page="item"]'},
    {path: `/collection/${WALLET}`, sel: '[data-sol-page="collection"]'},
    {path: '/my-collection', sel: '[data-sol-page="my-collection"]'},
    {path: '/pack', sel: '[data-sol-page="packs"]'},
    {path: '/market', when: on('SMOKE_MARKET', '1'), sel: '.sm-tabs'},
    {path: '/market/activity', when: on('SMOKE_MARKET', '1'), sel: '.sm-tabs'},
    {path: '/get-dust', when: on('SMOKE_MARKET', '1'), sel: 'main, .v2-sec'},
    {path: '/builder', sel: on('SMOKE_BUILDERS', '0') ? '[data-sol-page="builder"]' : FLOW_ONLY},
    {path: '/builder/flobot', sel: on('SMOKE_BUILDERS', '0') ? '[data-sol-page="builder"]' : FLOW_ONLY},
    {path: '/builder/dust', sel: on('SMOKE_BUILDERS', '0') ? '[data-sol-page="builder"]' : FLOW_ONLY},
    {path: '/islands', when: on('SMOKE_ISLANDS', '1'), sel: '.si-body', layout: 'islands'},
    {path: '/fub', when: on('SMOKE_FUB', '1'), sel: '[data-solfub]', layout: 'fub'},
    {path: '/meme-maker', sel: 'main, #wrapper'},
    {path: '/treasure-hunting', sel: FLOW_ONLY},
];
const FLOW_WALLET_COPY = /\b(Dapper|Blocto|Lilico)\b|Flow Wallet|Connect Flow/;

function watch(page) {
    const errs = {js: [], resource: []};
    page.on('console', (m) => {
        if (m.type() !== 'error') { return; }
        const t = m.text();
        if (!/Failed to load resource|net::ERR_/.test(t)) { errs.js.push(t); } // resource failures: logged with their URL below
    });
    page.on('pageerror', (e) => errs.js.push('pageerror: ' + (e && e.message)));
    page.on('requestfailed', (r) => errs.resource.push(r.failure() ? r.failure().errorText + ' ' + r.url().slice(0, 120) : r.url()));
    page.on('response', (r) => { if (r.status() >= 400) { errs.resource.push(r.status() + ' ' + r.url().slice(0, 120)); } });
    return errs;
}
const unwatch = (page) => ['console', 'pageerror', 'requestfailed', 'response'].forEach((e) => page.removeAllListeners(e));

async function solRoutes(browser) {
    const ctx = await browser.newContext({viewport: {width: 1280, height: 900}});
    await ctx.addInitScript(() => { try { localStorage.setItem('flovatar.sol-welcome.v1', '1'); } catch (e) { /* banner tested separately */ } });
    const page = await ctx.newPage();
    for (const r of SOL_ROUTES) {
        const g = 'sol ' + r.path;
        if (r.when === false) { record(g, 'route', 'SKIP', 'flag off for this run'); continue; }
        const errs = watch(page);
        let res;
        try {
            res = await page.goto(BASE_SOL + r.path, {waitUntil: 'load', timeout: 45000});
            await page.waitForTimeout(1200);
        } catch (e) { record(g, 'load', 'FAIL', e.message); unwatch(page); continue; }
        const status = res ? res.status() : 0;
        check(g, 'status 200', status === 200, 'got ' + status);
        const html = await page.content();
        const headers = res ? res.headers() : {};
        if (on('SMOKE_NOINDEX', '1')) {
            check(g, 'noindex', /<meta name="robots" content="noindex/.test(html) && /noindex/.test(headers['x-robots-tag'] || ''), 'meta/X-Robots-Tag missing');
        }
        check(g, 'key element ' + r.sel, (await page.locator(r.sel).count()) > 0);
        if (!r.layout) {
            check(g, 'body.chain-solana', await page.evaluate(() => document.body.classList.contains('chain-solana')));
        }
        check(g, 'chain pill = Solana', (await page.locator('.v2-chain--solana').count()) > 0);
        const text = await page.evaluate(() => document.body.innerText);
        const bad = text.match(FLOW_WALLET_COPY);
        check(g, 'no Flow-wallet copy', !bad, bad ? 'found "' + bad[0] + '"' : '');
        check(g, 'no JS errors', errs.js.length === 0, errs.js.slice(0, 3).join(' | '));
        if (errs.resource.length) { record(g, 'resource loads', on('SMOKE_STRICT', '0') ? 'FAIL' : 'WARN', errs.resource.length + ' failed: ' + errs.resource.slice(0, 2).join(' | ')); }
        unwatch(page);
    }
    // robots + sitemap
    // reserved site (noindex, SolanaSeoController): robots.txt lets crawlers in on purpose (they must fetch the pages to
    // see the noindex) and names no sitemap; /sitemap.xml is 404. Public: robots.txt names /sitemap.xml (served by PHP
    // only with the nginx line of docs/SOLANA-SITE-STAGING.md, else the static public/robots.txt wins).
    const reserved = on('SMOKE_NOINDEX', '1');
    const rb = await fetch(BASE_SOL + '/robots.txt', {redirect: 'manual'});
    const rt = await rb.text();
    check('sol /robots.txt', reserved ? 'allows crawlers, no Sitemap line' : 'Sitemap: line (served by PHP)', rb.status === 200 && /^Disallow:\s*$/m.test(rt) && (reserved ? !/Sitemap:/.test(rt) : /Sitemap:/.test(rt)), rb.status + ' ' + JSON.stringify(rt.slice(0, 80)));
    const sm = await fetch(BASE_SOL + '/sitemap.xml', {redirect: 'manual'});
    const st = await sm.text();
    check('sol /sitemap.xml', reserved ? '404 while reserved' : 'urlset', reserved ? sm.status === 404 : sm.status === 200 && /<urlset/.test(st), sm.status + ' ' + st.slice(0, 60));
    await page.goto(BASE_SOL + '/', {waitUntil: 'load'});
    await page.screenshot({path: path.join(SHOTS, 'sol-home.png')});
    await ctx.close();
}

async function banner(browser) {
    const g = 'sol banner';
    const ctx = await browser.newContext({viewport: {width: 1280, height: 900}});
    const page = await ctx.newPage();
    await page.goto(BASE_SOL + '/dust', {waitUntil: 'load'});
    const b = page.locator('[data-sol-welcome]').first();
    await page.waitForTimeout(800);
    check(g, 'shown on the first visit', await b.isVisible());
    const txt = (await b.innerText().catch(() => '')) || '';
    check(g, 'says Flovatar Solana + Portal link', /Flovatar Solana/.test(txt) && (await page.locator('[data-sol-welcome] a[href*="portal"]').count()) > 0, txt.slice(0, 120));
    await page.screenshot({path: path.join(SHOTS, 'sol-banner.png')});
    await page.locator('[data-sol-welcome="close"]').click();
    await page.waitForTimeout(300);
    check(g, 'gone after "Got it"', !(await b.isVisible()));
    await page.goto(BASE_SOL + '/rankings', {waitUntil: 'load'});
    await page.waitForTimeout(500);
    check(g, 'stays dismissed on the next page', !(await page.locator('[data-sol-welcome]').first().isVisible()));
    await ctx.close();
}

// ------------------------------------------------------------------ Flow host
async function flowHost(browser) {
    const ctx = await browser.newContext({viewport: {width: 1280, height: 900}});
    const page = await ctx.newPage();
    for (const p of ['/', '/showroom', '/explore', '/dust', '/login', `/collection/${FLOW_ADDR}`]) {
        const g = 'flow ' + p;
        const errs = watch(page);
        let res;
        try { res = await page.goto(BASE_FLOW + p, {waitUntil: 'load', timeout: 45000}); await page.waitForTimeout(800); } catch (e) { record(g, 'load', 'FAIL', e.message); unwatch(page); continue; }
        check(g, 'status 200', res && res.status() === 200, 'got ' + (res && res.status()));
        const html = await page.content();
        check(g, 'no Solana wallet bundle', !/js\/sol-wallet\.js/.test(html));
        check(g, 'no chain-solana / banner', !(await page.evaluate(() => document.body.classList.contains('chain-solana'))) && (await page.locator('[data-sol-welcome]').count()) === 0);
        check(g, 'no noindex', !/<meta name="robots" content="noindex/.test(html) && !/noindex/.test((res.headers()['x-robots-tag']) || ''));
        const pill = (await page.locator('.v2-chain').count()) > 0;
        check(g, on('SMOKE_FLOW_PILL', '0') || on('SMOKE_FLOW_CROSSLINKS', '0') ? 'chain pill = Flow' : 'no chain pill', on('SMOKE_FLOW_PILL', '0') || on('SMOKE_FLOW_CROSSLINKS', '0') ? (await page.locator('.v2-chain--flow').count()) > 0 : !pill);
        const xl = /api\/crosslinks\//.test(html);
        check(g, on('SMOKE_FLOW_CROSSLINKS', '0') ? 'Flow→Solana links script' : 'no Flow→Solana links', on('SMOKE_FLOW_CROSSLINKS', '0') ? xl : !xl);
        check(g, 'no JS errors', errs.js.length === 0, errs.js.slice(0, 3).join(' | '));
        if (errs.resource.length) { record(g, 'resource loads', on('SMOKE_STRICT', '0') ? 'FAIL' : 'WARN', errs.resource.length + ' failed: ' + errs.resource.slice(0, 2).join(' | ')); }
        unwatch(page);
    }
    await page.goto(BASE_FLOW + '/showroom', {waitUntil: 'load'});
    await page.screenshot({path: path.join(SHOTS, 'flow-showroom.png')});
    await ctx.close();
}

// ------------------------------------------------------------------ redirects
async function redirects() {
    const go = async (url) => { const r = await fetch(url, {redirect: 'manual'}); return {status: r.status, location: r.headers.get('location') || ''}; };
    const expectTo = async (name, url, origin) => {
        const r = await go(url);
        const want = origin + new URL(url).pathname;
        check('redirects', name, [301, 302].includes(r.status) && r.location.startsWith(want), r.status + ' → ' + (r.location || '(none)') + ' (want ' + want + ')');
    };
    await expectTo('Solana /collection/0x… → Flow host', `${BASE_SOL}/collection/${FLOW_ADDR}`, FLOW_ORIGIN);
    await expectTo('Flow /collection/<base58> → Solana host', `${BASE_FLOW}/collection/${WALLET}`, SOL_ORIGIN);
    // a Flovatar link with a Solana address: Solana host (the moved-item rule, when it applies, drops the address)
    const fl = await go(`${BASE_FLOW}/flovatars/${ID.flovatar}/${WALLET}`);
    check('redirects', 'Flow /flovatars/{id}/<base58> → Solana host', [301, 302].includes(fl.status) && fl.location.startsWith(`${SOL_ORIGIN}/flovatars/${ID.flovatar}`), fl.status + ' → ' + fl.location);
    const stay = await go(`${BASE_SOL}/flovatars/${ID.flovatar}/0x3faaefee0a8ab9b0`);
    check('redirects', 'Solana /flovatars/{id}/0x… stays (data pages show every item)', stay.status === 200, stay.status + ' ' + stay.location);
    const moved = env('SMOKE_MOVED_ID');
    if (moved) {
        const r = await go(`${BASE_FLOW}/flovatars/${moved}`);
        check('redirects', `Flow /flovatars/${moved} (moved) → Solana item page`, [301, 302].includes(r.status) && r.location.startsWith(`${SOL_ORIGIN}/flovatars/${moved}`), r.status + ' → ' + r.location);
    } else {
        record('redirects', 'moved item Flow → Solana', 'SKIP', 'set SMOKE_MOVED_ID to a Flovatar id that crossed (Flow host needs the sol_assets index)');
    }
}

// ------------------------------------------------------------------ wallet: sign-in (+ devnet equip round trip)
const QA_WALLET = fs.readFileSync(path.join(ROOT, 'tests/e2e/sol-wallet-qa-wallet.js'), 'utf8');

function keyFromFile(file) {
    const nums = JSON.parse(fs.readFileSync(file, 'utf8'));
    if (!Array.isArray(nums) || nums.length !== 64) { throw new Error('SMOKE_WALLET_KEY is not a Solana keypair JSON'); }
    const raw = Buffer.from(nums);
    const pkcs8 = Buffer.concat([Buffer.from('302e020100300506032b657004220420', 'hex'), raw.subarray(0, 32)]);
    const priv = crypto.createPrivateKey({key: pkcs8, format: 'der', type: 'pkcs8'});
    const pub = Buffer.from(crypto.createPublicKey(priv).export({format: 'jwk'}).x, 'base64url');
    if (!pub.equals(raw.subarray(32))) { throw new Error('SMOKE_WALLET_KEY: public half does not match'); }
    const A = '123456789ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz';
    let n = BigInt('0x' + pub.toString('hex')); let s = '';
    while (n > 0n) { s = A[Number(n % 58n)] + s; n /= 58n; }
    for (const b of pub) { if (b === 0) { s = '1' + s; } else { break; } }
    return {address: s, sign: (b64) => crypto.sign(null, Buffer.from(b64, 'base64'), priv).toString('base64')};
}

async function signIn(page, g) {
    await page.goto(BASE_SOL + '/login', {waitUntil: 'load'});
    await page.waitForTimeout(800);
    await page.locator('[data-sol-wallet="connect"]:visible').first().click();
    const choice = page.locator('.v2-solw__wallet:visible', {hasText: 'QA Wallet'}).first();
    await choice.waitFor({timeout: 10000});
    await choice.click();
    let me = null;
    for (let i = 0; i < 30; i++) {
        me = await page.evaluate(() => fetch('/api/v2/auth/me', {credentials: 'same-origin', headers: {Accept: 'application/json'}}).then((r) => r.json()).catch(() => null));
        if (me && me.authenticated) { break; }
        await page.waitForTimeout(500);
    }
    const addr = await page.evaluate(() => window.FlovatarWallet && window.FlovatarWallet.address);
    check(g, 'connect + SIWS → /api/v2/auth/me authenticated', !!(me && me.authenticated && me.address === addr), JSON.stringify(me));
    return me && me.authenticated ? me.address : null;
}

async function wallet(browser) {
    const g = 'wallet';
    const keyFile = env('SMOKE_WALLET_KEY');
    const devnet = on('SMOKE_DEVNET_OK', '0') && keyFile !== '';
    const ctx = await browser.newContext({viewport: {width: 1280, height: 900}});
    await ctx.addInitScript(() => { try { localStorage.setItem('flovatar.sol-welcome.v1', '1'); } catch (e) { /* */ } });
    let key = null;
    if (devnet) {
        key = keyFromFile(keyFile.replace(/^~/, os.homedir()));
        await ctx.exposeFunction('__qaSign', (b64) => key.sign(b64));
        await ctx.addInitScript((pub) => { window.__qaExternal = {publicKey: pub, sign: (b) => window.__qaSign(b)}; }, key.address);
    }
    await ctx.addInitScript({content: QA_WALLET});
    const page = await ctx.newPage();
    const errs = watch(page);
    const address = await signIn(page, g);
    check(g, 'nav shows the connected wallet', (await page.locator('[data-sol-wallet="account"]:visible').count()) > 0);
    await page.screenshot({path: path.join(SHOTS, 'wallet-signed-in.png')});
    check(g, 'no JS errors', errs.js.length === 0, errs.js.slice(0, 3).join(' | '));
    if (!devnet) {
        record('devnet equip', 'unequip + equip round trip', 'SKIP', 'set SMOKE_DEVNET_OK=1 and SMOKE_WALLET_KEY=<devnet keypair JSON>');
        await ctx.close();
        return;
    }
    await equipRoundTrip(page, address);
    await ctx.close();
}

async function api(p) {
    const r = await fetch(BASE_SOL + '/sol/api' + p, {headers: {Accept: 'application/json'}});
    if (!r.ok) { throw new Error(p + ' ' + r.status); }
    return r.json();
}

async function equipRoundTrip(page, owner) {
    const g = 'devnet equip';
    const cluster = await page.evaluate(() => (window.SOL_WALLET && window.SOL_WALLET.cluster) || (window.SOL_SITE && window.SOL_SITE.cluster) || '');
    if (cluster !== 'devnet') { record(g, 'cluster is devnet', 'FAIL', 'page cluster = ' + (cluster || '?') + ': refusing to sign'); return; }
    // a Flovatar of this wallet wearing a Flobit, not listed
    let host = null;
    const ids = env('SMOKE_EQUIP_FLOVATAR') ? [env('SMOKE_EQUIP_FLOVATAR')] : ((await api('/wallet/' + owner + '?fresh=1')).items.flovatar || []).map((f) => f.flow_id);
    for (const id of ids) {
        const it = await api('/item/flovatar/' + id + '?fresh=1');
        const slot = Object.keys(it.slots || {})[0];
        if (it.owner === owner && slot && !it.listing) { host = {id, slot, flobit: String(it.slots[slot].flobit_id)}; break; }
    }
    if (!host) { record(g, 'find a Flovatar wearing a Flobit', 'FAIL', 'none for ' + owner); return; }
    record(g, 'host', 'PASS', `Flovatar #${host.id}, ${host.slot} = Flobit #${host.flobit}`);
    const ownerTools = async () => {
        await page.goto(`${BASE_SOL}/flovatars/${host.id}`, {waitUntil: 'load'});
        await page.locator('[data-sol-owner]:not([hidden])').waitFor({timeout: 20000});
    };
    const waitResult = async (label) => {
        const st = page.locator('.sol-status.is-ok, .sol-status.is-err').first();
        await st.waitFor({timeout: 120000});
        const ok = await st.evaluate((n) => n.classList.contains('is-ok'));
        const href = ok ? await page.locator('.sol-status.is-ok a').getAttribute('href').catch(() => '') : '';
        check(g, label, ok, await st.innerText());
        return ok ? href : null;
    };
    // 1. unequip
    await ownerTools();
    await page.locator(`[data-sol-unequip="${host.flobit}"]`).first().click();
    const tx1 = await waitResult(`unequip Flobit #${host.flobit}`);
    if (!tx1) { return; }
    record(g, 'unequip tx', 'PASS', tx1);
    await page.screenshot({path: path.join(SHOTS, 'equip-1-unequipped.png')});
    // 2. equip it back (the wallet read may lag the chain a few seconds)
    let picked = false;
    for (let i = 0; i < 6 && !picked; i++) {
        await page.waitForTimeout(2500);
        await ownerTools();
        const wear = page.locator(`[data-sol-wear="${host.slot}"]`).first();
        if (!(await wear.count())) { continue; }
        await wear.click();
        const pick = page.locator(`.sol-pick[data-flobit="${host.flobit}"]`);
        try { await pick.waitFor({timeout: 15000}); } catch (e) { continue; }
        await pick.click();
        await page.locator('[data-sol-equip-confirm]').click();
        picked = true;
    }
    if (!picked) { record(g, `equip Flobit #${host.flobit} back`, 'FAIL', 'the Flobit did not show up in the wardrobe'); return; }
    const tx2 = await waitResult(`equip Flobit #${host.flobit} back as ${host.slot}`);
    if (tx2) { record(g, 'equip tx', 'PASS', tx2); }
    await page.waitForTimeout(2000);
    const after = await api('/item/flovatar/' + host.id + '?fresh=1');
    check(g, 'slot restored on chain', String((after.slots[host.slot] || {}).flobit_id) === host.flobit, JSON.stringify(after.slots));
    await page.screenshot({path: path.join(SHOTS, 'equip-2-restored.png')});
}

// ------------------------------------------------------------------ run
const browser = await chromium.launch({headless: true});
const started = Date.now();
try {
    await solRoutes(browser);
    await banner(browser);
    await flowHost(browser);
    await redirects();
    await wallet(browser);
} catch (e) {
    record('run', 'crashed', 'FAIL', e.stack || e.message);
} finally {
    await browser.close();
}
const sum = results.reduce((a, r) => { a[r.status] = (a[r.status] || 0) + 1; return a; }, {});
const report = {base_sol: BASE_SOL, base_flow: BASE_FLOW, at: new Date().toISOString(), seconds: Math.round((Date.now() - started) / 1000), summary: sum, results};
fs.writeFileSync(path.join(SHOTS, 'report.json'), JSON.stringify(report, null, 1));
console.log(`\n${JSON.stringify(sum)} in ${report.seconds}s — report + screenshots: ${SHOTS}`);
process.exit(sum.FAIL ? 1 : 0);
