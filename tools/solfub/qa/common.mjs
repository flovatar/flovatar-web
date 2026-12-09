// Shared Playwright helpers for the Solana FUB QA scripts (docs/SOLANA-FUB.md §QA). playwright-core is loaded from
// PLAYWRIGHT_DIR (a directory with node_modules/playwright-core); nothing is added to the site's dependencies.
import {createRequire} from 'node:module';
import crypto from 'node:crypto';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import {b58encode} from '../../../resources/js/portal/core.mjs';

const dir = process.env.PLAYWRIGHT_DIR || path.join(os.homedir(), 'work/flovatar-solana/claim-service');
export const {chromium} = createRequire(path.join(dir, 'x.js'))('playwright-core');
export const OUT = process.env.SOLFUB_SHOTS || path.join(os.homedir(), '.hermes/cache/scratch/sol-fub-shots');
fs.mkdirSync(OUT, {recursive: true});
export const VIEWS = {
    desktop: {viewport: {width: 1440, height: 900}, deviceScaleFactor: 1},
    mobile: {viewport: {width: 390, height: 844}, deviceScaleFactor: 2, isMobile: true, hasTouch: true},
};
const UA = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';

export async function open(view, {resolveHost} = {}) {
    const args = resolveHost ? [`--host-resolver-rules=MAP ${resolveHost} 127.0.0.1`] : [];
    const browser = await chromium.launch({headless: true, args});
    const ctx = await browser.newContext({...VIEWS[view], userAgent: UA});
    const page = await ctx.newPage();
    const errors = [];
    page.on('pageerror', (e) => errors.push('pageerror: ' + e.message));
    page.on('console', (m) => { if (m.type() === 'error' && !/typekit|favicon|Failed to load resource|fonts\.g/.test(m.text())) { errors.push('console: ' + m.text().slice(0, 240)); } });
    return {browser, ctx, page, errors};
}

/** focus = a selector to bring into view inside its scroll panel; the window itself is scrolled back to the top */
export async function shot(page, name, focus = null) {
    const f = path.join(OUT, name + '.png');
    await page.evaluate((sel) => {
        const el = sel && document.querySelector(sel);
        if (el) { el.scrollIntoView({block: 'start'}); }
        if (!el || window.innerWidth >= 1024) { window.scrollTo(0, 0); }
    }, focus);
    await page.waitForTimeout(300);
    await page.screenshot({path: f, fullPage: false});
    return f;
}

/**
 * A QA wallet injected as window.phantom.solana: a throwaway ed25519 key generated in THIS process. It signs the
 * sign-in message only; every transaction signature request is refused (so a QA run can never send anything).
 */
export async function qaWallet(page) {
    const {publicKey, privateKey} = crypto.generateKeyPairSync('ed25519');
    const raw = Buffer.from(publicKey.export({format: 'jwk'}).x, 'base64url');
    const address = b58encode(raw);
    const log = {messages: 0, txRefused: 0};
    await page.exposeFunction('__qaSignMessage', (bytes) => { log.messages++; return Array.from(crypto.sign(null, Buffer.from(bytes), privateKey)); });
    await page.exposeFunction('__qaTxRefused', () => { log.txRefused++; });
    await page.addInitScript((addr) => {
        const pk = {toBase58: () => addr, toString: () => addr};
        window.phantom = {solana: {
            isPhantom: true, isConnected: false, publicKey: null,
            async connect() { this.isConnected = true; this.publicKey = pk; return {publicKey: pk}; },
            async disconnect() { this.isConnected = false; },
            async signMessage(bytes) { return {signature: Uint8Array.from(await window.__qaSignMessage(Array.from(bytes)))}; },
            async signTransaction() { await window.__qaTxRefused(); throw new Error('User rejected the request (QA wallet never signs transactions)'); },
            on() {},
        }};
    }, address);
    return {address, log};
}

export function svgFile(name, body) {
    const f = path.join(os.tmpdir(), 'solfub-qa-' + name + '.svg');
    fs.writeFileSync(f, '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 3000 3000">' + body + '</svg>');
    return f;
}
