#!/usr/bin/env node
// Solana FUB web: NON-MOCK, READ-ONLY Playwright smoke against real Solana devnet (docs/SOLFUB-DEVNET-SMOKE.md).
//
//   node tests/e2e/solfub-devnet-readonly.mjs
//
// What it does (nothing here can sign, send or simulate a transaction):
//   1. builds an isolated Laravel base in scratch (own .env written from scratch - the repo .env is never read -, own
//      SQLite, own storage, bootstrap/app.php + public/index.php copies, everything else symlinked to this checkout) and
//      serves it with `php -S` on its own port (peer servers are never touched);
//   2. starts an allowlisted READ-ONLY JSON-RPC proxy on 127.0.0.1 in front of devnet (sendTransaction,
//      simulateTransaction, requestAirdrop and every other non-read method are refused); the proxy refuses to start
//      unless the upstream genesis hash is devnet's, and the browser only ever sees the localhost proxy URL, so an
//      upstream RPC key (SFDEV_UPSTREAM_RPC) never reaches a page, screenshot, file or this script's output;
//   3. drives Chromium (desktop + mobile) without ?mock: host gate (the Solana FUB exists only on SOLANA_FUB_HOST),
//      /fub reading the FUB program config from devnet, /fub/1, /fub/studio with a test-only Phantom stand-in that
//      exposes a real devnet address and REFUSES every signature (labelled "read-only smoke wallet");
//   4. proves the network read: genesis hash + the program config account at `finalized`, read once directly by Node
//      and once by fetch() originating in the page, must match byte for byte; the proxy log must show the page's own
//      RPC calls with the Solana FUB host as Origin.
// The signed lifecycle (sign-in, commit, sync, publish, mint) is reported as BLOCKED: no keys are used, by design.
//
// Env: SFDEV_PORT (8793), SFDEV_RPC_PORT (8794), SFDEV_HOST (solfub-devnet.localhost), SFDEV_UPSTREAM_RPC
//      (https://api.devnet.solana.com), SFDEV_SCRATCH (~/.hermes/cache/scratch/solfub-devnet-env), SFDEV_SHOTS
//      (~/.hermes/cache/scratch/sol-fub-shots), SFDEV_BUILD_WAIT seconds to wait for a fresh public/js/solfub.js (120),
//      SFDEV_BUILD (auto = use the peer's public/js/solfub.js when it is newer than the sources, otherwise build
//      js/solfub.js + css/solfub.css privately into scratch with Mix; repo; private), SFDEV_REDIS_PORT (8795: a private,
//      non-persistent redis-server for the app's Redis throttle),
//      PLAYWRIGHT_DIR (dir containing node_modules/playwright; default ~/.hermes/cache/scratch/solfub-devnet-pw).
import {spawn, spawnSync} from 'node:child_process';
import {createRequire} from 'node:module';
import crypto from 'node:crypto';
import fs from 'node:fs';
import http from 'node:http';
import os from 'node:os';
import path from 'node:path';
import {fileURLToPath} from 'node:url';
import * as C from '../../resources/js/solfub/client.mjs';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const HOME = os.homedir();
const PORT = Number(process.env.SFDEV_PORT || 8793);
const RPC_PORT = Number(process.env.SFDEV_RPC_PORT || 8794);
const HOST = (process.env.SFDEV_HOST || 'solfub-devnet.localhost').toLowerCase();
const UPSTREAM = process.env.SFDEV_UPSTREAM_RPC || 'https://api.devnet.solana.com';
const SCRATCH = process.env.SFDEV_SCRATCH || path.join(HOME, '.hermes/cache/scratch/solfub-devnet-env');
const SHOTS = process.env.SFDEV_SHOTS || path.join(HOME, '.hermes/cache/scratch/sol-fub-shots');
const BUILD_WAIT = Number(process.env.SFDEV_BUILD_WAIT ?? 120);
const BUILD_MODE = process.env.SFDEV_BUILD || 'auto'; // auto: peer build if fresh, else private build in scratch | repo | private
const REDIS_PORT = Number(process.env.SFDEV_REDIS_PORT || 8795);
const PW_DIR = process.env.PLAYWRIGHT_DIR || path.join(HOME, '.hermes/cache/scratch/solfub-devnet-pw');
const PROGRAM_ID = process.env.SFDEV_PROGRAM_ID || '83hJbmm6erKXeBHMLk6XNDLnzFTfUzJW3KUUPkKAEXHz';
const SITE = `http://${HOST}:${PORT}`;
const OTHER = `http://127.0.0.1:${PORT}`;
const PROXY = `http://127.0.0.1:${RPC_PORT}/rpc`;
const UPSTREAM_LABEL = (() => { try { return new URL(UPSTREAM).host; } catch (e) { return 'upstream'; } })(); // never the path/query (keys)

// read-only JSON-RPC methods the proxy forwards; everything else is refused with -32601
const READ_METHODS = new Set(['getGenesisHash', 'getVersion', 'getHealth', 'getSlot', 'getBlockHeight', 'getEpochInfo', 'getAccountInfo', 'getMultipleAccounts',
    'getProgramAccounts', 'getBalance', 'getTokenAccountBalance', 'getTokenAccountsByOwner', 'getSignaturesForAddress', 'getTransaction', 'getSignatureStatuses',
    'getMinimumBalanceForRentExemption', 'getLatestBlockhash', 'getFeeForMessage']);
const WRITE_METHODS = new Set(['sendTransaction', 'simulateTransaction', 'requestAirdrop']);

const results = [];
const blocked = [];
const rpcLog = [];
const children = [];
let failed = false;
const redact = (s) => String(s).split(UPSTREAM).join(`<${UPSTREAM_LABEL}>`);
const log = (...a) => console.log(redact(a.join(' ')));
function check(name, ok, detail = '') {
    results.push({name, ok: !!ok, detail: redact(detail)});
    if (!ok) { failed = true; }
    log(`${ok ? 'PASS' : 'FAIL'}  ${name}${detail ? '  — ' + detail : ''}`);
}

// ------------------------------------------------------------------------------------------------ upstream (Node side)
async function upstream(method, params = []) {
    const r = await fetch(UPSTREAM, {method: 'POST', headers: {'content-type': 'application/json'}, body: JSON.stringify({jsonrpc: '2.0', id: 1, method, params})});
    const j = await r.json();
    if (j.error) { throw new Error(method + ': ' + JSON.stringify(j.error)); }
    return j.result;
}

// ------------------------------------------------------------------------------------------------ read-only RPC proxy
function startProxy(siteOrigin) {
    const server = http.createServer(async (req, res) => {
        const origin = req.headers.origin || '';
        const cors = {'access-control-allow-origin': origin === siteOrigin ? origin : siteOrigin, 'access-control-allow-headers': 'content-type, solana-client',
            'access-control-allow-methods': 'POST, OPTIONS', vary: 'origin'};
        if (req.method === 'OPTIONS') { res.writeHead(204, cors); res.end(); return; }
        if (req.method !== 'POST' || !req.url.startsWith('/rpc')) { res.writeHead(404, cors); res.end(); return; }
        let body = '';
        for await (const chunk of req) { body += chunk; if (body.length > 1e6) { res.writeHead(413, cors); res.end(); return; } }
        let msg;
        try { msg = JSON.parse(body); } catch (e) { res.writeHead(400, cors); res.end(); return; }
        const calls = Array.isArray(msg) ? msg : [msg];
        const refused = calls.filter((c) => !READ_METHODS.has(c && c.method));
        for (const c of calls) {
            const commitment = Array.isArray(c.params) ? (c.params.find((p) => p && typeof p === 'object' && p.commitment) || {}).commitment : undefined;
            rpcLog.push({t: Date.now(), method: c && c.method, origin, ua: /HeadlessChrome|Chrome/.test(req.headers['user-agent'] || '') ? 'browser' : 'other',
                commitment: commitment || null, refused: !READ_METHODS.has(c && c.method)});
        }
        if (refused.length) {
            const out = calls.map((c) => ({jsonrpc: '2.0', id: c && c.id, error: {code: -32601, message: 'read-only devnet smoke proxy: method refused'}}));
            res.writeHead(200, {...cors, 'content-type': 'application/json'}); res.end(JSON.stringify(Array.isArray(msg) ? out : out[0])); return;
        }
        try {
            const r = await fetch(UPSTREAM, {method: 'POST', headers: {'content-type': 'application/json'}, body});
            const text = await r.text();
            res.writeHead(r.status, {...cors, 'content-type': 'application/json'}); res.end(text);
        } catch (e) {
            res.writeHead(502, cors); res.end(JSON.stringify({jsonrpc: '2.0', id: null, error: {code: -32000, message: 'upstream unreachable'}}));
        }
    });
    return new Promise((resolve, reject) => { server.once('error', reject); server.listen(RPC_PORT, '127.0.0.1', () => resolve(server)); });
}

// ------------------------------------------------------------------------------------------------ isolated Laravel base
function newestMtime(paths) {
    let m = 0;
    for (const p of paths) {
        if (!fs.existsSync(p)) { continue; }
        const st = fs.statSync(p);
        if (st.isDirectory()) { m = Math.max(m, newestMtime(fs.readdirSync(p).map((f) => path.join(p, f)))); } else { m = Math.max(m, st.mtimeMs); }
    }
    return m;
}

async function waitForFreshBuild() {
    const sources = [path.join(ROOT, 'resources/js/solfub'), path.join(ROOT, 'resources/js/portal/core.mjs'), path.join(ROOT, 'resources/scss/solfub.scss')];
    const bundles = [path.join(ROOT, 'public/js/solfub.js'), path.join(ROOT, 'public/css/solfub.css')];
    const deadline = Date.now() + BUILD_WAIT * 1000;
    for (;;) {
        const src = newestMtime(sources);
        const built = Math.min(...bundles.map((b) => (fs.existsSync(b) ? fs.statSync(b).mtimeMs : 0)));
        if (built >= src) { return {src, built}; }
        if (Date.now() > deadline) { return {src, built, stale: true}; }
        log(`… waiting for the peer build: public/js/solfub.js is older than resources/js/solfub (${Math.round((src - built) / 1000)} s)`);
        await new Promise((r) => setTimeout(r, 15000));
    }
}

/** js/solfub.js + css/solfub.css built with Mix into scratch only (the checkout's public/ is never written) */
function privateBuild() {
    const out = path.join(SCRATCH, 'build');
    const cfgDir = path.join(SCRATCH, 'build-cfg');
    fs.rmSync(out, {recursive: true, force: true});
    fs.mkdirSync(cfgDir, {recursive: true});
    const cfg = path.join(cfgDir, 'webpack.solfub.mix.js');
    fs.writeFileSync(cfg, [
        "const path = require('path');",
        'const ROOT = process.env.SFDEV_ROOT;',
        "const mix = require(ROOT + '/node_modules/laravel-mix');",
        "const NodePolyfillPlugin = require(ROOT + '/node_modules/node-polyfill-webpack-plugin');",
        'mix.setPublicPath(path.relative(ROOT, process.env.SFDEV_BUILD_OUT));',
        'mix.disableNotifications();',
        'mix.webpackConfig({plugins: [new NodePolyfillPlugin()]});',
        "mix.js('resources/js/solfub/index.js', 'js/solfub.js');",
        "mix.sass('resources/scss/solfub.scss', 'css/');",
    ].join('\n') + '\n');
    const r = spawnSync(path.join(ROOT, 'node_modules/.bin/mix'), ['--mix-config=' + cfg], {cwd: ROOT, encoding: 'utf8',
        env: {PATH: path.join(ROOT, 'node_modules/.bin') + ':' + process.env.PATH, HOME, SFDEV_ROOT: ROOT, SFDEV_BUILD_OUT: out}});
    const ok = r.status === 0 && fs.existsSync(path.join(out, 'js/solfub.js')) && fs.existsSync(path.join(out, 'css/solfub.css'));
    return {ok, out, log: ((r.stdout || '') + (r.stderr || '')).slice(-400)};
}

function startRedis() {
    const dir = path.join(SCRATCH, 'redis');
    fs.mkdirSync(dir, {recursive: true});
    const p = spawn('redis-server', ['--port', String(REDIS_PORT), '--bind', '127.0.0.1', '--save', '', '--appendonly', 'no', '--dir', dir], {stdio: 'ignore'});
    children.push(p);
    return new Promise((resolve) => setTimeout(() => resolve(p.exitCode === null), 400));
}

function prepareBase(privateOut = null) {
    const base = SCRATCH;
    fs.rmSync(path.join(base, 'storage'), {recursive: true, force: true});
    for (const d of ['bootstrap/cache', 'public', 'storage/framework/sessions', 'storage/framework/views', 'storage/framework/cache/data', 'storage/logs', 'storage/app']) {
        fs.mkdirSync(path.join(base, d), {recursive: true});
    }
    for (const f of fs.readdirSync(path.join(base, 'bootstrap/cache'))) { fs.rmSync(path.join(base, 'bootstrap/cache', f)); }
    const link = (rel, target = path.join(ROOT, rel), at = path.join(base, rel)) => {
        try { fs.rmSync(at, {force: true}); } catch (e) { /* not there */ }
        if (fs.existsSync(target)) { fs.symlinkSync(target, at); }
    };
    for (const d of ['app', 'config', 'routes', 'resources', 'database', 'lang', 'vendor', 'composer.json']) { link(d); }
    fs.copyFileSync(path.join(ROOT, 'bootstrap/app.php'), path.join(base, 'bootstrap/app.php'));
    fs.copyFileSync(path.join(ROOT, 'artisan'), path.join(base, 'artisan'));
    for (const f of fs.readdirSync(path.join(ROOT, 'public'))) {
        if (f === 'index.php' || f === 'hot' || f === 'storage') { continue; }
        if (f === 'js' || f === 'css') { // real dirs of per-file links, so a private solfub build can stand in
            fs.rmSync(path.join(base, 'public', f), {recursive: true, force: true});
            fs.mkdirSync(path.join(base, 'public', f));
            for (const g of fs.readdirSync(path.join(ROOT, 'public', f))) { link(g, path.join(ROOT, 'public', f, g), path.join(base, 'public', f, g)); }
            continue;
        }
        link(f, path.join(ROOT, 'public', f), path.join(base, 'public', f));
    }
    if (privateOut) {
        for (const rel of ['js/solfub.js', 'css/solfub.css']) { link(rel, path.join(privateOut, rel), path.join(base, 'public', rel)); }
    }
    fs.copyFileSync(path.join(ROOT, 'public/index.php'), path.join(base, 'public/index.php'));
    const db = path.join(base, 'database.sqlite');
    fs.writeFileSync(db, '');
    // the only environment this app sees: no secrets, no repo .env
    const env = {
        APP_NAME: 'Flovatar', APP_ENV: 'local', APP_DEBUG: 'true', APP_URL: SITE, APP_KEY: 'base64:' + crypto.randomBytes(32).toString('base64'),
        LOG_CHANNEL: 'single', LOG_LEVEL: 'debug', DB_CONNECTION: 'sqlite', DB_DATABASE: db, SESSION_DRIVER: 'file', SESSION_DOMAIN: '', CACHE_DRIVER: 'file',
        CACHE_STORE: 'file', QUEUE_CONNECTION: 'sync', REDIS_CLIENT: 'phpredis', REDIS_HOST: '127.0.0.1', REDIS_PORT: String(REDIS_PORT), REDIS_PASSWORD: 'null',
        REDIS_PREFIX: 'sfdev_', BROADCAST_DRIVER: 'log', MAIL_MAILER: 'log',
        SOLANA_FUB: 'true', SOLANA_FUB_HOST: HOST, SOLANA_FUB_CLUSTER: 'devnet', SOLANA_FUB_PROGRAM_ID: PROGRAM_ID, SOLANA_FUB_RPC: PROXY, SOLANA_FUB_SERVER_RPC: PROXY,
        SOLANA_FUB_OPERATOR_TOKEN: '', PORTAL_ENABLED: 'false', PORTAL_PRIVY_APP_ID: '', MIX_FLOW_NETWORK: 'testnet',
    };
    fs.writeFileSync(path.join(base, '.env'), Object.entries(env).map(([k, v]) => `${k}=${/\s/.test(v) ? JSON.stringify(v) : v}`).join('\n') + '\n');
    return {base, db};
}

function artisan(base, args) {
    // a clean process env: only PATH/HOME, so nothing from the caller's shell leaks into the app config
    const r = spawnSync('php', ['artisan', ...args, '--no-interaction'], {cwd: base, env: {PATH: process.env.PATH, HOME}, encoding: 'utf8'});
    return {ok: r.status === 0, out: (r.stdout || '') + (r.stderr || '')};
}

async function startPhp(base) {
    const p = spawn('php', ['-S', `127.0.0.1:${PORT}`, path.join(ROOT, 'vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php')],
        {cwd: path.join(base, 'public'), env: {PATH: process.env.PATH, HOME}, stdio: ['ignore', 'pipe', 'pipe']});
    children.push(p);
    let err = '';
    p.stderr.on('data', (d) => { err += d; });
    for (let i = 0; i < 60; i++) {
        await new Promise((r) => setTimeout(r, 250));
        if (p.exitCode !== null) { throw new Error('php -S exited: ' + err.slice(-400)); }
        try { await get(OTHER + '/robots.txt'); return p; } catch (e) { /* not up yet */ }
    }
    throw new Error('php -S did not start on port ' + PORT);
}

/** GET with an explicit Host header (127.0.0.1 + Host = SOLANA_FUB_HOST or not) */
function get(url, host) {
    return new Promise((resolve, reject) => {
        const u = new URL(url);
        const req = http.request({host: '127.0.0.1', port: u.port, path: u.pathname + u.search, method: 'GET', headers: {host: (host || u.hostname) + ':' + u.port, accept: 'text/html,application/json'}}, (res) => {
            let b = '';
            res.on('data', (d) => { b += d; });
            res.on('end', () => resolve({status: res.statusCode, body: b, headers: res.headers}));
        });
        req.on('error', reject);
        req.setTimeout(30000, () => req.destroy(new Error('timeout ' + url)));
        req.end();
    });
}

// ------------------------------------------------------------------------------------------------ the read-only smoke wallet
// A Phantom-shaped provider exposing a REAL devnet address. It never holds a key: every signing entry point throws
// (the page shows its "you cancelled" message) and each attempt is recorded in window.__sfSmokeWallet.refusals.
const smokeWalletScript = (address) => `(() => {
  const address = ${JSON.stringify(address)};
  const refusals = [];
  const refuse = (what) => { refusals.push(what); const e = new Error('User rejected the request (read-only devnet smoke wallet: ' + what + ' refused, no key)'); e.code = 4001; return Promise.reject(e); };
  const publicKey = { toBase58: () => address, toString: () => address, toJSON: () => address };
  const provider = {
    isPhantom: true, isSmokeReadOnly: true, publicKey: null, isConnected: false,
    connect: async () => { provider.publicKey = publicKey; provider.isConnected = true; return { publicKey }; },
    disconnect: async () => { provider.publicKey = null; provider.isConnected = false; },
    signMessage: () => refuse('signMessage'), signTransaction: () => refuse('signTransaction'),
    signAllTransactions: () => refuse('signAllTransactions'), signAndSendTransaction: () => refuse('signAndSendTransaction'),
    on: () => {}, off: () => {}, removeListener: () => {},
  };
  window.__sfSmokeWallet = { address, refusals, label: 'read-only smoke wallet (no key, refuses every signature)' };
  window.phantom = { solana: provider };
})();`;

// ------------------------------------------------------------------------------------------------ main
async function loadPlaywright() {
    try { return await import('playwright'); } catch (e) { /* not a repo dependency */ }
    const req = createRequire(path.join(PW_DIR, 'package.json'));
    return req('playwright');
}

async function main() {
    fs.mkdirSync(SHOTS, {recursive: true});
    fs.mkdirSync(SCRATCH, {recursive: true});
    log(`Solana FUB devnet read-only smoke · site ${SITE} · other host ${OTHER} · RPC proxy ${PROXY} -> <${UPSTREAM_LABEL}>`);

    // 0) the upstream must be devnet (mainnet / anything else: stop before any page exists)
    const genesis = await upstream('getGenesisHash');
    if (genesis === C.MAINNET_GENESIS) { throw new Error('Upstream RPC is MAINNET: refused'); }
    check('upstream RPC is Solana devnet (genesis hash)', genesis === C.DEVNET_GENESIS, genesis);
    if (genesis !== C.DEVNET_GENESIS) { return; }
    const program = new (await import('@solana/web3.js')).PublicKey(PROGRAM_ID);
    const cfgKey = C.configPda(program).toBase58();
    const cfgFinal = await upstream('getAccountInfo', [cfgKey, {encoding: 'base64', commitment: 'finalized'}]);
    const cfgFinalCtx = cfgFinal && cfgFinal.context && cfgFinal.context.slot;
    check('FUB program config exists at finalized (Node -> devnet)', cfgFinal && cfgFinal.value && cfgFinal.value.owner === PROGRAM_ID,
        `config ${cfgKey} owner ${cfgFinal && cfgFinal.value && cfgFinal.value.owner} slot ${cfgFinalCtx}`);
    const cfg = C.decodeConfig(Buffer.from(cfgFinal.value.data[0], 'base64'));
    const fubCount = Number(cfg.fubCount);
    const walletAddr = cfg.treasury.toBase58(); // a real, public devnet account for the smoke wallet (read-only)
    log(`devnet config: fubCount ${fubCount}, operators ${cfg.operators.length}, paused ${cfg.paused}, smoke wallet address ${walletAddr} (treasury, public)`);

    // 1) bundle: the peer's public/js/solfub.js when it is newer than every solfub source, else a private scratch build
    let privateOut = null;
    let bundle = 'repo';
    const build = BUILD_MODE === 'private' ? {stale: true} : await waitForFreshBuild();
    if (build.stale && BUILD_MODE !== 'repo') {
        const pb = privateBuild();
        check('private Mix build of js/solfub.js + css/solfub.css into scratch (repo public/ untouched)', pb.ok, pb.ok ? pb.out : pb.log);
        privateOut = pb.ok ? pb.out : null;
        bundle = 'private-scratch-build';
    } else {
        check('public/js/solfub.js + css/solfub.css built after the newest solfub source', !build.stale,
            `built ${new Date(build.built).toISOString()} · sources ${new Date(build.src).toISOString()}`);
    }
    log(`bundle under test: ${bundle}`);

    // 2) isolated server (own redis for the app's Redis throttle, own SQLite, own storage)
    check(`private redis-server on 127.0.0.1:${REDIS_PORT} (no persistence)`, await startRedis());
    const proxy = await startProxy(SITE);
    const {base} = prepareBase(privateOut);
    const mig = artisan(base, ['migrate', '--force', '--path=database/migrations/2026_12_06_023402_create_sol_fub_tables.php']);
    check('scratch SQLite: Solana FUB migration', mig.ok, mig.ok ? '' : mig.out.slice(-300));
    const cfgShow = artisan(base, ['config:show', 'solfub.rpc']);
    check('isolated app config uses the localhost RPC proxy (no upstream URL in app config)', cfgShow.out.includes(PROXY) && !cfgShow.out.includes(UPSTREAM), '');
    await startPhp(base);

    // 3) host gate (server side)
    const onHost = await get(OTHER + '/fub', HOST);
    const offHost = await get(OTHER + '/fub', '127.0.0.1');
    const offApi = await get(OTHER + '/api/solfub/auth/me', '127.0.0.1');
    const onApi = await get(OTHER + '/api/solfub/auth/me', HOST);
    const boot = (() => { const m = onHost.body.match(/window\.SOLFUB = (\{.*?\});<\/script>/); return m ? JSON.parse(m[1]) : null; })();
    check('host gate: SOLANA_FUB_HOST serves the Solana /fub page', onHost.status === 200 && !!boot && onHost.body.includes('data-solfub="home"'), `status ${onHost.status}`);
    check('host gate: any other host has no Solana FUB markup/script', !offHost.body.includes('window.SOLFUB') && !offHost.body.includes('data-solfub') && !offHost.body.includes('solfub.js'),
        `127.0.0.1/fub -> ${offHost.status}`);
    check('host gate: /api/solfub/* exists only on the Solana host', offApi.status === 404 && onApi.status === 200, `other ${offApi.status} · host ${onApi.status}`);
    check('window.SOLFUB: devnet, program id, localhost proxy RPC, no secrets', boot && boot.cluster === 'devnet' && boot.programId === PROGRAM_ID && boot.rpc === PROXY
        && !/key|token|secret/i.test(JSON.stringify({...boot, terms: undefined})), boot ? `cluster ${boot.cluster} rpc ${boot.rpc}` : 'missing');

    // Manual review uses the same isolated database, host gate and read-only RPC. No test wallet is injected.
    if (process.argv.slice(2).includes('--review')) {
        if (failed || !HOST.endsWith('.localhost')) throw new Error('Review requires passing checks and a .localhost host');
        log(`REVIEW READY  ${SITE}/fub/studio?mock=1 (demo); ${SITE}/fub (real reads only). Ctrl-C stops the review.`);
        await new Promise(resolve => {process.once('SIGTERM',resolve); process.once('SIGHUP',resolve);});
        proxy.close(); return;
    }
    // 4) browser
    const {chromium, devices} = await loadPlaywright();
    const browser = await chromium.launch({headless: true, args: [`--host-resolver-rules=MAP ${HOST} 127.0.0.1`]});
    const shots = [];
    const consoleErrors = [];
    const forms = [
        {tag: 'desktop', ctx: {viewport: {width: 1440, height: 900}}},
        {tag: 'mobile', ctx: {...devices['iPhone 13'], defaultBrowserType: undefined}},
    ];
    for (const form of forms) {
        const ctx = await browser.newContext(form.ctx);
        await ctx.addInitScript(smokeWalletScript(walletAddr));
        const page = await ctx.newPage();
        const pageRpc = [];
        page.on('request', (r) => { if (r.url().startsWith(PROXY) && r.method() === 'POST') { pageRpc.push({frame: r.frame() === page.mainFrame() ? 'main' : 'sub', body: r.postData()}); } });
        page.on('console', (m) => { if (m.type() === 'error') { consoleErrors.push(`[${form.tag}] ${m.text().slice(0, 200)}`); } });
        page.on('requestfailed', (r) => { consoleErrors.push(`[${form.tag}] request failed ${r.failure() && r.failure().errorText} ${r.url().split('?')[0].slice(0, 120)}`); });
        page.on('response', (r) => { if (r.status() >= 400) { consoleErrors.push(`[${form.tag}] HTTP ${r.status()} ${r.url().split('?')[0].slice(0, 120)}`); } });
        const shot = async (n, label) => {
            const file = `devnet-${form.tag}-${n}.png`;
            await page.screenshot({path: path.join(SHOTS, file), fullPage: true});
            const text = await page.evaluate(() => document.body.innerText);
            check(`[${form.tag}] screenshot ${file} has no upstream URL / key`, !text.includes(UPSTREAM) && !/api[-_]?key/i.test(text), label);
            shots.push(file);
        };

        // a) another host: no Solana FUB here
        await page.goto(OTHER + '/fub', {waitUntil: 'domcontentloaded'});
        const offSolfub = await page.evaluate(() => !!window.SOLFUB || !!document.querySelector('[data-solfub]'));
        check(`[${form.tag}] browser on 127.0.0.1/fub: no Solana FUB`, !offSolfub);
        await shot('0-other-host-gated', 'other host');

        // b) /fub on the Solana host, live devnet reads by the page itself
        const t0 = Date.now();
        await page.goto(SITE + '/fub', {waitUntil: 'domcontentloaded'});
        const isMock = await page.evaluate(() => /[?&]mock=/.test(location.search) || !!document.querySelector('[data-solfub-demo]'));
        check(`[${form.tag}] live page: no ?mock, no demo banner`, !isMock);
        await page.waitForFunction(() => { const el = document.querySelector('[data-solfub="home"]'); return el && window.Alpine && !window.Alpine.$data(el).loading; }, null, {timeout: 60000});
        const home = await page.evaluate(() => { const d = window.Alpine.$data(document.querySelector('[data-solfub="home"]')); return {error: d.error, fubs: d.fubs.length, fubCount: d.config ? String(d.config.fubCount) : null, ops: d.config ? d.config.operators.length : null}; });
        const programLine = await page.locator('.sf-small').last().innerText().catch(() => '');
        check(`[${form.tag}] /fub read the FUB program on devnet`, !home.error && home.fubCount !== null && Number(home.fubCount) >= fubCount && home.fubs === Number(home.fubCount),
            `UI: "${programLine}" · page fubCount ${home.fubCount} vs finalized ${fubCount} · cards ${home.fubs}${home.error ? ' · error ' + home.error : ''}`);
        if (fubCount === 0) { check(`[${form.tag}] /fub shows the empty-cluster state`, await page.locator('[data-solfub="no-fubs"]').isVisible()); }
        const pageMethods = rpcLog.filter((l) => l.t >= t0 && l.origin === SITE).map((l) => l.method);
        check(`[${form.tag}] the page's own RPC calls reached devnet through the proxy (Origin ${SITE})`, pageMethods.includes('getAccountInfo') && pageMethods.includes('getProgramAccounts')
            && pageRpc.length > 0, `methods ${[...new Set(pageMethods)].join(',')} · browser requests seen ${pageRpc.length}`);
        await shot('1-fub-home-live', 'home');

        // c) browser-originated proof at finalized: genesis + config bytes == Node's direct devnet read
        const inPage = await page.evaluate(async ({rpc, cfgKey, wallet}) => {
            const call = async (method, params) => (await (await fetch(rpc, {method: 'POST', headers: {'content-type': 'application/json'}, body: JSON.stringify({jsonrpc: '2.0', id: 1, method, params})})).json());
            const g = await call('getGenesisHash', []);
            const a = await call('getAccountInfo', [cfgKey, {encoding: 'base64', commitment: 'finalized'}]);
            const b = await call('getBalance', [wallet, {commitment: 'finalized'}]);
            const s = await call('sendTransaction', ['AQ==']); // must be refused by the proxy (never forwarded)
            return {genesis: g.result, cfgData: a.result && a.result.value && a.result.value.data[0], cfgOwner: a.result && a.result.value && a.result.value.owner, slot: a.result && a.result.context.slot,
                lamports: b.result && b.result.value, send: s.error ? s.error.message : 'NOT REFUSED'};
        }, {rpc: PROXY, cfgKey, wallet: walletAddr});
        check(`[${form.tag}] browser fetch: genesis = devnet`, inPage.genesis === C.DEVNET_GENESIS, inPage.genesis);
        const nodeAgain = await upstream('getAccountInfo', [cfgKey, {encoding: 'base64', commitment: 'finalized'}]);
        check(`[${form.tag}] browser fetch: finalized program config == Node direct read`, inPage.cfgOwner === PROGRAM_ID && (inPage.cfgData === nodeAgain.value.data[0] || inPage.cfgData === cfgFinal.value.data[0]),
            `${inPage.cfgData ? inPage.cfgData.length : 0} b64 chars · browser slot ${inPage.slot} · node slot ${nodeAgain.context.slot}`);
        check(`[${form.tag}] browser fetch: smoke wallet SOL balance read at finalized`, typeof inPage.lamports === 'number', `${walletAddr} = ${inPage.lamports} lamports`);
        check(`[${form.tag}] browser fetch: sendTransaction refused by the read-only proxy`, /refused/.test(inPage.send), inPage.send);

        // d) /fub/1 (no FUB yet -> the page says so; otherwise the builder renders from chain)
        await page.goto(SITE + '/fub/1', {waitUntil: 'domcontentloaded'});
        await page.waitForFunction(() => { const el = document.querySelector('[data-solfub="builder"]') || document.querySelector('[x-data^="solfubShow"]'); return el && window.Alpine && !window.Alpine.$data(el).loading; }, null, {timeout: 60000});
        const show = await page.evaluate(() => { const el = document.querySelector('[data-solfub="builder"]') || document.querySelector('[x-data^="solfubShow"]'); const d = window.Alpine.$data(el); return {error: d.error, address: d.address, name: d.name}; });
        if (fubCount === 0) {
            check(`[${form.tag}] /fub/1 reads devnet and reports no FUB #1`, /no FUB #1 on Solana devnet/.test(show.error), show.error);
        } else {
            check(`[${form.tag}] /fub/1 renders FUB #1 from devnet`, !show.error && !!show.address, `${show.address} ${show.name}`);
        }
        await shot('2-fub-1-live', 'show');

        // e) studio with the read-only smoke wallet: connect (real devnet address), sign-in signature REFUSED
        await page.goto(SITE + '/fub/studio', {waitUntil: 'domcontentloaded'});
        await page.locator('[data-solfub="connect"]').first().click();
        await page.locator('[data-wallet="phantom"]').click();
        await page.locator('[data-solfub="sign-in"]').waitFor({state: 'visible', timeout: 20000});
        await page.evaluate(() => {
            const n = document.createElement('div');
            n.setAttribute('data-smoke-label', '');
            n.textContent = 'TEST EVIDENCE · read-only smoke wallet (no key, refuses every signature) · real devnet reads';
            n.style.cssText = 'position:fixed;left:8px;bottom:8px;z-index:99999;background:#111;color:#ffd84d;font:12px/1.3 monospace;padding:6px 8px;border-radius:6px;max-width:90vw';
            document.body.appendChild(n);
        });
        await shot('3-studio-wallet-connected', 'studio connected');
        const before = rpcLog.length;
        await page.locator('[data-solfub="sign-in"]').click();
        await page.locator('[data-solfub="error"]').waitFor({state: 'visible', timeout: 20000});
        const refusal = await page.evaluate(() => ({err: document.querySelector('[data-solfub="error"]').innerText, refusals: [...window.__sfSmokeWallet.refusals]}));
        check(`[${form.tag}] studio sign-in: the smoke wallet refused the signature and the page says nothing was sent`,
            refusal.refusals.join(',') === 'signMessage' && /Nothing was sent/i.test(refusal.err), `${refusal.refusals.join(',')} · "${refusal.err}"`);
        check(`[${form.tag}] studio sign-in: no RPC write attempted`, !rpcLog.slice(before).some((l) => WRITE_METHODS.has(l.method)));
        await shot('4-studio-signin-refused', 'refused');
        await ctx.close();
    }
    await browser.close();
    proxy.close();

    // 5) lifecycle that needs real signatures: not exercised, by design
    for (const step of ['wallet sign-in (SIWS message signature)', 'commit (burn vouchers + bind island)', 'operator sync', 'publish (manifest + ToS hash signature)', 'F.U.N. mint (ĐUST payment)']) {
        blocked.push(step);
        log(`BLOCKED  ${step} — needs a signing key; this smoke never signs, sends or simulates`);
    }
    const writes = rpcLog.filter((l) => WRITE_METHODS.has(l.method));
    check('whole run: no write method reached the upstream (only the explicit refused probe was attempted)', writes.every((w) => w.refused) && writes.every((w) => w.method === 'sendTransaction')
        && writes.length === forms.length, `${writes.length} refused write probe(s)`);
    const methods = {};
    for (const l of rpcLog) { methods[l.method] = (methods[l.method] || 0) + 1; }
    const summary = {at: new Date().toISOString(), result: failed ? 'FAIL' : 'PASS', site: SITE, cluster: 'devnet', genesis, programId: PROGRAM_ID, config: cfgKey, fubCount,
        upstream: UPSTREAM_LABEL, proxy: PROXY, bundle, rpcMethods: methods, browserOriginRpc: rpcLog.filter((l) => l.origin === SITE).length, shots, blocked, consoleErrors: consoleErrors.slice(0, 20), checks: results};
    fs.writeFileSync(path.join(SHOTS, 'devnet-summary.json'), redact(JSON.stringify(summary, null, 2)));
    log(`\nRPC methods via proxy: ${JSON.stringify(methods)}`);
    if (consoleErrors.length) { log(`console/network errors (${consoleErrors.length}):\n  ${[...new Set(consoleErrors)].join('\n  ')}`); }
    log(`screenshots in ${SHOTS}: ${shots.join(', ')}`);
}

const cleanup = () => { for (const c of children) { try { c.kill('SIGTERM'); } catch (e) { /* gone */ } } };
process.on('SIGINT', () => { cleanup(); process.exit(130); });
main().catch((e) => { check('smoke run', false, e && e.stack ? e.stack.split('\n').slice(0, 3).join(' | ') : String(e)); }).finally(() => {
    cleanup();
    log(`\n${failed ? 'FAIL' : 'PASS'}  Solana FUB devnet read-only smoke (${results.filter((r) => r.ok).length}/${results.length} checks, ${blocked.length} signed steps BLOCKED by design)`);
    process.exit(failed ? 1 : 0);
});
