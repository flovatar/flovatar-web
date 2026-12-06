// REAL page code against REAL Solana devnet, read-only (docs/SOLANA-FUB.md §QA):
//  - /fub: the FUB program's config + FUBs read from devnet
//  - /fub/1 and /fub/<address>: what the builder says when there is no such FUB
//  - /fub/studio with a throwaway QA wallet (window.phantom stand-in): sign-in through the real server (ed25519 message,
//    no transaction), create a draft, add layers, upload SVG items (server sanitiser), then the Commit tab reads the
//    wallet's vouchers + islands from devnet (getProgramAccounts on Metaplex Core).
// The QA wallet refuses every transaction signature, so nothing can be sent. Desktop + phone screenshots.
//   node tools/solfub/qa/devnet-readonly.mjs <base-url> [desktop|mobile|both]
import assert from 'node:assert/strict';
import {open, shot, qaWallet, svgFile} from './common.mjs';

const BASE = (process.argv[2] || 'http://sol.localhost:18461').replace(/\/$/, '');
const WHICH = process.argv[3] || 'both';
const host = new URL(BASE).hostname;
const PROGRAM = '83hJbmm6erKXeBHMLk6XNDLnzFTfUzJW3KUUPkKAEXHz';

async function run(view) {
    const {browser, page, errors} = await open(view, {resolveHost: host});
    const p = (n) => view + '-devnet-' + n;
    const out = [];
    const rpc = [];
    page.on('request', (r) => { if (/api\.devnet\.solana\.com/.test(r.url()) && r.method() === 'POST') { try { rpc.push(JSON.parse(r.postData()).method); } catch (e) { /* batch */ } } });
    try {
        const wallet = await qaWallet(page);
        await page.goto(BASE + '/fub', {waitUntil: 'networkidle'});
        await page.waitForFunction(() => /operator\(s\) registered|Could not read/.test(document.body.innerText), null, {timeout: 60000});
        const homeText = await page.innerText('[data-solfub="home"]');
        assert.match(homeText, /Program 83hJ…EXHz · \d+ FUB\(s\) · \d+ operator\(s\) registered/);
        out.push(await shot(page, p('01-home')));

        await page.goto(BASE + '/fub/1', {waitUntil: 'networkidle'});
        await page.waitForSelector('[data-solfub="error"]', {state: 'visible', timeout: 60000});
        const missing = await page.textContent('[data-solfub="error"]');
        out.push(await shot(page, p('02-builder-no-fub')));
        await page.goto(BASE + '/fub/' + PROGRAM, {waitUntil: 'networkidle'});
        await page.waitForSelector('[data-solfub="error"]', {state: 'visible', timeout: 60000});
        const notFub = await page.textContent('[data-solfub="error"]');

        await page.goto(BASE + '/fub/studio', {waitUntil: 'networkidle'});
        await page.click('[data-solfub="connect"]');
        await page.click('[data-wallet="phantom"]');
        await page.waitForSelector('[data-solfub="sign-in"]', {state: 'visible'});
        out.push(await shot(page, p('03-studio-sign-in')));
        await page.click('[data-solfub="sign-in"]');
        await page.waitForSelector('[data-solfub="create"]', {state: 'visible'});
        assert.equal(wallet.log.messages, 1);
        await page.fill('input.fub-name', 'Devnet QA Pets');
        await page.click('[data-solfub="create"]');
        await page.waitForURL(/\/fub\/studio\/\d+$/);
        await page.waitForSelector('[data-solfub="layer-name"]');
        for (const [name, req] of [['Background', true], ['Critter', true]]) {
            await page.fill('[data-solfub="layer-name"]', name);
            if (!req) { await page.uncheck('input[type=checkbox] >> nth=0'); }
            await page.click('[data-solfub="add-layer"]');
            await page.waitForFunction((n) => document.body.innerText.includes(n), name);
        }
        const art = [
            ['background', 'Sky', 5, svgFile('sky', '<rect x="0" y="0" width="3000" height="3000" fill="#91E3F9"/><circle cx="2400" cy="600" r="380" fill="#ffffff" opacity="0.6"/>')],
            ['critter', 'Blob', 20, svgFile('blob', '<ellipse cx="1500" cy="1850" rx="760" ry="800" fill="#EF2AC1" stroke="#000" stroke-width="40"/><circle cx="1250" cy="1650" r="90"/><circle cx="1750" cy="1650" r="90"/>')],
            ['critter', 'Evil', 3, svgFile('evil', '<script>alert(1)</script><circle cx="1500" cy="1500" r="500" fill="#5BE38E" onclick="alert(2)"/>')],
        ];
        for (const [layer, name, price, file] of art) {
            const n = await page.locator('[data-solfub="studio-item"]').count();
            await page.click(`.fub-layerbox:has-text("${layer === 'background' ? 'Background' : 'Critter'}") [data-solfub="add-item"]`);
            await page.waitForSelector('[data-solfub="item-dialog"]');
            await page.setInputFiles('[data-solfub="item-file"]', file);
            await page.fill('[data-solfub="item-name"]', name);
            await page.fill('[data-solfub="item-price"]', String(price));
            await page.click('[data-solfub="item-save"]');
            await page.waitForFunction((k) => document.querySelectorAll('[data-solfub="studio-item"]').length > k, n);
        }
        out.push(await shot(page, p('04-studio-draft')));
        // the sanitised "Evil" item is served as image/svg+xml with a sandbox CSP and no script left
        const evilSha = await page.evaluate(() => [...document.querySelectorAll('[data-solfub="studio-item"] img')].map((i) => i.getAttribute('src')).pop());
        const svg = await page.evaluate(async (u) => { const r = await fetch(u); return {csp: r.headers.get('content-security-policy'), body: await r.text()}; }, evilSha);
        assert.match(svg.csp, /sandbox/);
        assert.ok(!/script|onclick/i.test(svg.body), 'sanitised');

        await page.click('[data-solfub="tab-commit"]');
        await page.waitForSelector('[data-solfub="no-vouchers"]', {state: 'visible', timeout: 90000});
        assert.equal(await page.isDisabled('[data-solfub="commit"]'), true);
        out.push(await shot(page, p('05-commit-devnet-reads'), '[data-solfub="commit-panel"]'));
        assert.equal(wallet.log.txRefused, 0, 'no transaction was ever requested');
        assert.deepEqual(errors, []);
        return {view, ok: true, wallet: wallet.address, rpcMethods: [...new Set(rpc)], missing: missing.trim(), notFub: notFub.trim(), shots: out};
    } catch (e) {
        out.push(await shot(page, p('zz-failure')));
        return {view, ok: false, error: e.message, errors, rpcMethods: [...new Set(rpc)], shots: out};
    } finally {
        await browser.close();
    }
}

const views = WHICH === 'both' ? ['desktop', 'mobile'] : [WHICH];
const results = [];
for (const v of views) { results.push(await run(v)); }
console.log(JSON.stringify(results, null, 2));
process.exitCode = results.every((r) => r.ok) ? 0 : 1;
