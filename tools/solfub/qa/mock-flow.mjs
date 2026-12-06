// Demo walk-through of the Solana FUB pages (?mock=1): studio (create, layers) -> commit -> operator sync -> publish
// review (manifest rebuilt from events, terms) -> publish -> builder -> mint. Desktop + phone screenshots.
//   node tools/solfub/qa/mock-flow.mjs <base-url> [desktop|mobile|both]
// Base URL = the Solana FUB host, e.g. http://sol.localhost:18461. Nothing is signed or sent (demo wallet + demo chain).
import assert from 'node:assert/strict';
import {open, shot} from './common.mjs';

const BASE = (process.argv[2] || 'http://sol.localhost:18461').replace(/\/$/, '');
const WHICH = process.argv[3] || 'both';
const host = new URL(BASE).hostname;

async function run(view) {
    const {browser, page, errors} = await open(view, {resolveHost: host});
    const p = (n) => view + '-mock-' + n;
    const out = [];
    try {
        await page.goto(BASE + '/fub?mock=1&speed=6', {waitUntil: 'networkidle'});
        await page.waitForSelector('[data-solfub="fub-card"]');
        assert.ok(await page.isVisible('[data-solfub-demo]'));
        out.push(await shot(page, p('01-home')));

        await page.goto(BASE + '/fub/studio?mock=1&speed=6', {waitUntil: 'networkidle'});
        await page.waitForSelector('[data-solfub="create"]');
        await page.fill('input.fub-name', 'Orbit Pets');
        await page.click('[data-solfub="create"]');
        await page.waitForSelector('[data-solfub="studio-item"]');
        out.push(await shot(page, p('02-studio-layers')));

        await page.click('[data-solfub="tab-commit"]');
        await page.waitForSelector('.sf-voucher');
        await page.click('.sf-voucher >> nth=0');
        out.push(await shot(page, p('03-commit'), '[data-solfub="commit-panel"]'));
        await page.click('[data-solfub="commit"]');
        await page.waitForSelector('[data-solfub="confirm-dialog"]');
        out.push(await shot(page, p('04-commit-confirm')));
        await page.click('[data-solfub="confirm-ok"]');
        await page.waitForSelector('[data-solfub="in-sync"]', {state: 'visible', timeout: 30000});
        const logLines = await page.locator('[data-solfub="sync-log"] li').count();
        assert.ok(logLines >= 8, 'operator ops shown: ' + logLines);
        out.push(await shot(page, p('05-on-chain'), '[data-solfub="sync-panel"]'));

        await page.click('[data-solfub="tab-publish"]');
        await page.waitForSelector('[data-solfub="manifest-ok"]', {state: 'visible'});
        const manifest = (await page.textContent('[data-solfub="manifest"]')).trim();
        assert.match(manifest, /^[0-9a-f]{64}$/);
        assert.equal(await page.isDisabled('[data-solfub="publish"]'), true, 'publish needs the terms');
        await page.check('[data-solfub="terms"]');
        out.push(await shot(page, p('06-publish-review'), '[data-solfub="manifest"]'));
        await page.click('[data-solfub="publish"]');
        await page.click('[data-solfub="confirm-ok"]');
        await page.waitForSelector('[data-solfub="manage-panel"]', {state: 'visible'});
        assert.equal((await page.textContent('[data-solfub="status"]')).trim(), 'published');
        out.push(await shot(page, p('07-published'), '[data-solfub="manage-panel"]'));

        await page.goto(BASE + '/fub/1?mock=1&speed=6', {waitUntil: 'networkidle'});
        await page.waitForSelector('[data-solfub="item"]');
        await page.waitForFunction(() => document.querySelector('[data-solfub="balance"]') && /\d/.test(document.querySelector('[data-solfub="balance"]').textContent));
        out.push(await shot(page, p('08-builder')));
        await page.click('[data-solfub="item"] >> nth=1');
        await page.click('[data-solfub="mint"]');
        await page.waitForSelector('[data-solfub="minted"]', {state: 'visible', timeout: 20000});
        await page.waitForFunction(() => /^1 \//.test(document.querySelector('[data-solfub="minted-count"]')?.textContent.trim() || ''), null, {timeout: 15000});
        out.push(await shot(page, p('09-minted'), '[data-solfub="minted"]'));
        assert.deepEqual(errors, []);
        return {view, ok: true, shots: out};
    } catch (e) {
        out.push(await shot(page, p('zz-failure')));
        return {view, ok: false, error: e.message, errors, shots: out};
    } finally {
        await browser.close();
    }
}

const views = WHICH === 'both' ? ['desktop', 'mobile'] : [WHICH];
const results = [];
for (const v of views) { results.push(await run(v)); }
console.log(JSON.stringify(results, null, 2));
process.exitCode = results.every((r) => r.ok) ? 0 : 1;
