// HERMETIC browser end-to-end for the Desiglicious assistant panel (docs/SOLFUB-ASSISTANT.md §Tests).
//   PLAYWRIGHT_DIR=<dir with node_modules/playwright-core> node tools/solfub/assistant-e2e/e2e.mjs
// Starts, all on 127.0.0.1 and all stopped on exit: a throwaway redis-server (the app's throttle), this Laravel app
// (php -S, throwaway SQLite + compiled views under $TMPDIR, SOLANA_FUB on devnet for host sol.localhost), the fake
// devnet RPC and the fake Desiglicious API (./servers.mjs). Chromium maps sol.localhost -> 127.0.0.1 and gets a
// Phantom-shaped test wallet (WebCrypto Ed25519, non-extractable, generated in the page; never a real key).
// Needs `npm run dev` first (public/js/solfub.js). Nothing reaches a live chain, a real Desiglicious or a model.
import {spawn, spawnSync} from 'node:child_process';
import {createRequire} from 'node:module';
import assert from 'node:assert/strict';
import crypto from 'node:crypto';
import fs from 'node:fs';
import net from 'node:net';
import os from 'node:os';
import path from 'node:path';
import {fileURLToPath} from 'node:url';
import {startServers, fubTool} from './servers.mjs';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../../..');
const PW = process.env.PLAYWRIGHT_DIR || path.join(os.homedir(), 'work/flovatar-solana/claim-service');
const {chromium} = createRequire(path.join(PW, 'x.js'))('playwright-core');
const SHOTS = process.env.SOLFUB_SHOTS || path.join(os.homedir(), '.hermes/cache/scratch/sol-fub-shots');
fs.mkdirSync(SHOTS, {recursive: true});
const HOST = 'sol.localhost';
const TOOL = 'e2e-tool-' + crypto.randomBytes(20).toString('hex');
const OPERATOR = 'e2e-op-' + crypto.randomBytes(20).toString('hex');
const tmp = fs.mkdtempSync(path.join(os.tmpdir(), 'solfub-assistant-e2e-'));
const procs = [];
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
const freePort = () => new Promise((ok) => { const s = net.createServer(); s.listen(0, '127.0.0.1', () => { const p = s.address().port; s.close(() => ok(p)); }); });

async function waitHttp(url, headers = {}) {
    for (let i = 0; i < 100; i++) { try { const r = await fetch(url, {headers}); if (r.status < 500) { return; } } catch (e) { /* not yet */ } await sleep(200); }
    throw new Error('not up: ' + url);
}

// ------------------------------------------------------------------ the test wallet (runs in the page)
const WALLET_SCRIPT = `(() => {
  if (!/^(127\\.0\\.0\\.1|[a-z.]*localhost)$/.test(location.hostname)) return; // loopback pages only
  const A = '123456789ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz';
  const b58 = (bytes) => { const d = []; for (const by of bytes) { let c = by; for (let i = 0; i < d.length; i++) { c += d[i] << 8; d[i] = c % 58; c = (c / 58) | 0; } while (c) { d.push(c % 58); c = (c / 58) | 0; } } let o = ''; for (const b of bytes) { if (b) break; o += '1'; } for (let i = d.length - 1; i >= 0; i--) o += A[d[i]]; return o; };
  let key = null, address = null; const listeners = [];
  // the CryptoKey (non-extractable) survives reloads in IndexedDB, like a wallet that stays connected to a trusted site
  const idb = () => new Promise((ok, no) => { const r = indexedDB.open('test-wallet', 1); r.onupgradeneeded = () => r.result.createObjectStore('k'); r.onsuccess = () => ok(r.result); r.onerror = () => no(r.error); });
  const idbDo = async (mode, fn) => { const db = await idb(); return new Promise((ok, no) => { const t = db.transaction('k', mode); const q = fn(t.objectStore('k')); t.oncomplete = () => ok(q && q.result); t.onerror = () => no(t.error); }); };
  const fresh = async () => { key = await crypto.subtle.generateKey({name: 'Ed25519'}, false, ['sign', 'verify']); address = b58(new Uint8Array(await crypto.subtle.exportKey('raw', key.publicKey))); await idbDo('readwrite', (st) => st.put(key, 'key')); return address; };
  const load = async () => { if (key) return; const k = await idbDo('readonly', (st) => st.get('key')); if (k) { key = k; address = b58(new Uint8Array(await crypto.subtle.exportKey('raw', key.publicKey))); } else { await fresh(); } };
  const sign = async (bytes) => new Uint8Array(await crypto.subtle.sign({name: 'Ed25519'}, key.privateKey, bytes));
  const stats = {signMessage: 0, signTransaction: 0};
  const pk = () => ({toBase58: () => address, toString: () => address});
  const provider = {
    isPhantom: true, isConnected: sessionStorage.getItem('test-wallet-connected') === '1',
    get publicKey() { return address ? pk() : null; },
    async connect() { await load(); provider.isConnected = true; sessionStorage.setItem('test-wallet-connected', '1'); return {publicKey: pk()}; },
    async disconnect() { provider.isConnected = false; sessionStorage.removeItem('test-wallet-connected'); },
    async signMessage(bytes) { stats.signMessage++; return {signature: await sign(bytes), publicKey: pk()}; },
    async signTransaction(tx) { stats.signTransaction++; const sig = await sign(tx.message.serialize()); tx.addSignature(tx.message.staticAccountKeys[0], sig); return tx; },
    on(ev, cb) { if (ev === 'accountChanged') listeners.push(cb); },
  };
  window.phantom = {solana: provider};
  window.__testWallet = {stats, address: () => address, async switchAccount() { await fresh(); listeners.forEach((cb) => cb(pk())); return address; }};
})();`;

async function main() {
    // ---- redis (throttle + session), fakes, Laravel
    const redisPort = await freePort();
    procs.push(spawn('redis-server', ['--port', String(redisPort), '--bind', '127.0.0.1', '--save', '', '--appendonly', 'no'], {stdio: 'ignore'}));
    const appPort = await freePort();
    const origin = 'http://' + HOST + ':' + appPort;
    const srv = await startServers({studioOrigin: origin, siwsDomain: HOST + ':' + appPort, fub: {port: appPort, host: HOST, token: TOOL}});
    const db = path.join(tmp, 'e2e.sqlite');
    fs.writeFileSync(db, '');
    fs.mkdirSync(path.join(tmp, 'views'));
    const env = {...process.env, APP_ENV: 'local', APP_DEBUG: 'false', LOG_CHANNEL: 'stderr', DB_CONNECTION: 'sqlite', DB_DATABASE: db, REDIS_HOST: '127.0.0.1', REDIS_PORT: String(redisPort),
        CACHE_DRIVER: 'array', SESSION_DRIVER: 'redis', SESSION_SECURE_COOKIE: 'false', QUEUE_CONNECTION: 'sync', VIEW_COMPILED_PATH: path.join(tmp, 'views'), APP_URL: origin,
        SOLANA_FUB: 'true', SOLANA_FUB_HOST: HOST, SOLANA_FUB_CLUSTER: 'devnet', SOLANA_FUB_RPC: 'http://127.0.0.1:' + srv.rpcPort, SOLANA_FUB_SERVER_RPC: '',
        SOLANA_FUB_OPERATOR_TOKEN: OPERATOR, FUB_TOOL_TOKEN: TOOL, SOLFUB_DESIGLICIOUS_API_URL: 'http://127.0.0.1:' + srv.apiPort + '/api/v1', PORTAL_PRIVY_APP_ID: '', PHP_CLI_SERVER_WORKERS: '4'};
    for (const m of ['2026_12_06_023402_create_sol_fub_tables.php', '2026_12_06_120000_create_sol_fub_tool_grants_table.php']) {
        const r = spawnSync('php', ['artisan', 'migrate', '--force', '--path=database/migrations/' + m], {cwd: ROOT, env, encoding: 'utf8'});
        assert.equal(r.status, 0, r.stderr + r.stdout);
    }
    const php = spawn('php', ['-S', '127.0.0.1:' + appPort, path.join(ROOT, 'vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php')], {cwd: path.join(ROOT, 'public'), env, stdio: ['ignore', 'ignore', 'pipe']});
    let phpErr = '';
    php.stderr.on('data', (c) => { phpErr = (phpErr + c).slice(-4000); });
    procs.push(php);
    await waitHttp('http://127.0.0.1:' + appPort + '/fub', {Host: HOST + ':' + appPort});

    const control = async (body = {}) => (await fetch('http://127.0.0.1:' + srv.apiPort + '/__control', {method: 'POST', body: JSON.stringify(body)})).json();
    const browser = await chromium.launch({headless: true, args: ['--host-resolver-rules=MAP ' + HOST + ' 127.0.0.1']});
    const results = [];
    try {
        for (const view of ['desktop', 'mobile']) {
            const ctx = await browser.newContext(view === 'desktop' ? {viewport: {width: 1440, height: 1000}} : {viewport: {width: 390, height: 844}, deviceScaleFactor: 2, isMobile: true, hasTouch: true});
            await ctx.addInitScript(WALLET_SCRIPT);
            const page = await ctx.newPage();
            const errors = [];
            page.on('pageerror', (e) => errors.push('pageerror: ' + e.message));
            const secrets = [];
            page.on('request', (r) => { if (/sfg1_|Bearer/.test(r.url())) { secrets.push(r.url()); } });
            const shot = async (n) => { const f = path.join(SHOTS, 'assistant-' + view + '-' + n + '.png'); await page.screenshot({path: f, fullPage: view === 'mobile'}); return f; };
            const stats = () => page.evaluate(() => ({...window.__testWallet.stats}));
            page.on('console', (m) => { if (m.type() === 'error' && !/Failed to load resource/.test(m.text())) { errors.push('console: ' + m.text().slice(0, 300)); } });
            const failedLoads = [];
            page.on('requestfailed', (r) => failedLoads.push(r.method() + ' ' + r.url().slice(0, 120) + ' ' + (r.failure() || {}).errorText));
            page.on('response', (r) => { if (r.status() >= 400) { failedLoads.push(r.status() + ' ' + r.request().method() + ' ' + r.url().slice(0, 120)); } });
            try {

            // studio: connect the test wallet, sign in to the FUB site, create a draft
            await page.goto(origin + '/fub/studio', {waitUntil: 'networkidle'});
            await page.click('[data-solfub="connect"]');
            await page.click('[data-wallet="phantom"]');
            await page.click('[data-solfub="sign-in"]');
            await page.waitForSelector('[data-solfub="create"]', {state: 'visible'});
            await page.fill('input.fub-name', 'Assistant ' + view);
            await Promise.all([page.waitForURL(/\/fub\/studio\/\d+$/), page.click('[data-solfub="create"]')]);
            const draftId = Number(new URL(page.url()).pathname.split('/').pop());
            await page.waitForSelector('[data-solfub="assistant-toggle"]', {state: 'visible', timeout: 15000});
            await page.click('[data-solfub="assistant-toggle"]');
            await page.waitForSelector('[data-solfub="assistant-sign-in"]', {state: 'visible', timeout: 15000});
            const s0 = await stats();

            // 1. wrong SIWS domain: refused, the wallet is never asked
            await control({tamper: 'domain'});
            await page.click('[data-solfub="assistant-sign-in"]');
            await page.waitForSelector('[data-solfub="assistant-error"]:has-text("Not asking your wallet")');
            assert.equal((await stats()).signMessage, s0.signMessage, 'wallet not asked on a bad domain');
            await control({});

            // 2. SIWS with the studio wallet
            await page.click('[data-solfub="assistant-sign-in"]');
            await page.waitForSelector('[data-solfub="assistant-authed"]', {state: 'visible'});
            assert.equal((await stats()).signMessage, s0.signMessage + 1);
            await shot('1-signed-in');

            // 3. grant from the real FUB grant endpoint, one stub run (fake Desiglicious -> real FUB tool API)
            await page.click('[data-solfub="assistant-allow"]');
            await page.waitForSelector('[data-solfub="assistant-prompt"]');
            await page.fill('[data-solfub="assistant-prompt"]', 'Add a hats layer');
            await page.click('[data-solfub="assistant-run"]');
            await page.waitForSelector('[data-solfub="assistant-run-result"]:has-text("Run: done")', {timeout: 20000});
            await page.waitForSelector('text=Hats by assistant', {timeout: 10000}); // studio reloaded the draft the tool edited
            assert.ok(await page.isDisabled('[data-solfub="assistant-run"]'), 'one run per grant');
            const c1 = await control({});
            assert.ok(c1.toolCalls.includes('GET /grant 200') && c1.toolCalls.includes('POST /layers 200'), JSON.stringify(c1.toolCalls));
            await shot('2-run');

            // 4. refill: intent -> checks -> simulation -> confirm -> wallet -> finalized -> credit -> idempotent
            const owner = await page.evaluate(() => window.__testWallet.address());
            srv.chain.fund(owner, 500000000000n);
            await page.fill('[data-solfub="assistant-amount"]', '2000');
            await page.click('[data-solfub="assistant-prepare"]');
            await page.waitForSelector('[data-solfub="assistant-confirm"]');
            assert.ok(await page.isDisabled('[data-solfub="assistant-approve"]'), 'approve disabled until ticked');
            assert.equal((await stats()).signTransaction, 0);
            await shot('3-confirm');
            await page.check('[data-solfub="assistant-ack"]');
            await page.click('[data-solfub="assistant-approve"]');
            await page.waitForSelector('[data-solfub="assistant-refill-status"]:has-text("Credited 2000")', {timeout: 30000});
            assert.equal((await page.textContent('[data-solfub="assistant-balance"]')).trim(), '2000 Đ');
            assert.equal(srv.chain.balanceOf(owner), 300000000000n);
            assert.equal([...srv.chain.txs.values()].pop().status, 'finalized');
            await page.click('[data-solfub="assistant-credit-again"]');
            await page.waitForSelector('[data-solfub="assistant-refill-status"]:has-text("Already credited")');
            await shot('4-credited');

            // 5. wallet switches account: panel goes away with the draft view, Desiglicious token logged out
            const before = (await control({})).tokens;
            await page.evaluate(() => window.__testWallet.switchAccount());
            await page.waitForSelector('[data-solfub="assistant"]', {state: 'detached', timeout: 10000});
            await sleep(500);
            assert.equal((await control({})).tokens, before - 1, 'old Desiglicious session logged out');
            const oldGrant = srv.desig.conversations[srv.desig.conversations.length - 1].grant;
            const dead = await fubTool({port: appPort, host: HOST, token: TOOL}, 'GET', '/grant', oldGrant);
            assert.notEqual(dead.status, 200, 'the grant was revoked on the FUB site when the wallet changed');
            if (view === 'mobile') {
                const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
                assert.ok(overflow <= 1, 'no horizontal overflow: ' + overflow);
            }
            await shot('5-wallet-changed');

            assert.deepEqual(secrets, [], 'no bearer/grant in any URL');
            assert.deepEqual(errors, [], 'no page errors');
            console.log(view + ' failed loads (not asserted): ' + JSON.stringify(failedLoads));
            const store = await page.evaluate(() => JSON.stringify({...localStorage}) + JSON.stringify({...sessionStorage}) + document.cookie);
            assert.ok(!/sfg1_|\|[0-9a-f]{40}/.test(store), 'no secret in storage/cookies');
            results.push(view + ': ok (draft ' + draftId + ')');
            } catch (e) {
                await shot('FAILED').catch(() => {});
                console.error(view + ' failed at ' + page.url() + '\n' + errors.join('\n') + '\n--- php ---\n' + phpErr.slice(-1500));
                throw e;
            }
            await ctx.close();
        }
    } finally {
        await browser.close();
        srv.close();
    }
    console.log(results.join('\n'));
    console.log('screenshots: ' + SHOTS + '/assistant-*.png');
    if (process.env.E2E_DEBUG) { console.log(phpErr); }
}

const cleanup = () => { for (const p of procs) { try { p.kill(); } catch (e) { /* */ } } fs.rmSync(tmp, {recursive: true, force: true}); };
main().then(() => { cleanup(); process.exit(0); }, (e) => { console.error(e); cleanup(); process.exit(1); });
