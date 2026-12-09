// Unit tests for the takeover layer + avatar overlay tool helpers: `node --test tests/js/*.test.mjs`
import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import {burstFrames, cornerBox, cornerOrder, effectOnly, flovanTime, formatCountdown, formatFt, MASK_DEFAULTS, maskDuration, maskPlan, MIN_FRAME_MS, nextBurstDelay, nextMaskDelay, QUIET_SEGMENTS, quietPath, safeHref, stripParts} from '../../resources/js/standalone/takeover-core.mjs';
import {composeLayout, withSize} from '../../resources/js/standalone/pfp-core.mjs';

const root = path.resolve(path.dirname(new URL(import.meta.url).pathname), '../..');

test('Flovan time: FT = 5000 + (decimal year - 2000) * 2.5, 4 decimals', () => {
    const at = (s) => formatFt(new Date(s));
    assert.equal(at('2000-01-01T00:00:00Z'), '5000.0000');
    // reference values computed independently (Python, same formula); 365- and 366-day years
    assert.equal(at('2026-01-01T00:00:00Z'), '5065.0000');
    assert.equal(at('2026-04-15T06:00:00Z'), '5065.7140');
    assert.equal(at('2026-07-02T12:00:00Z'), '5066.2500');
    assert.equal(at('2027-03-01T17:00:00Z'), '5067.9090');
    assert.equal(at('2024-02-29T17:00:00Z'), '5060.4078');

    // leap year: Dec 31 2024 is day 366
    assert.ok(Math.abs(flovanTime(new Date('2025-01-01T00:00:00Z')) - 5062.5) < 1e-9);
});

test('countdown format never goes negative', () => {
    assert.equal(formatCountdown(-5000), '00:00:00');
    assert.equal(formatCountdown(59 * 1000), '00:00:59');
    assert.equal(formatCountdown((2 * 86400 + 4 * 3600 + 12 * 60 + 33) * 1000), '2d 04:12:33');
});

test('glitch bursts: every frame >= 340 ms (<= 3 changes / s, WCAG 2.3.1), at most 2 frames, hue only', () => {
    assert.ok(MIN_FRAME_MS >= 334);
    for (let i = 0; i < 2000; i++) {
        const frames = burstFrames(Math.random());
        assert.ok(frames.length >= 1 && frames.length <= 2);
        for (const f of frames) {
            assert.ok(f.ms >= MIN_FRAME_MS);
            for (const b of f.bands) assert.ok(b.hue >= 60 && b.hue <= 300 && b.height > 0);
        }
        // changes within any 1 s window: frame starts + final off
        let t = 0; const changes = [];
        for (const f of frames) { changes.push(t); t += f.ms; }
        changes.push(t);
        for (const c of changes) assert.ok(changes.filter((x) => x >= c && x < c + 1000).length <= 3);
    }
    assert.ok(nextBurstDelay(1, 2, () => 0) >= 8, 'bursts never closer than 8 s');
    assert.equal(nextBurstDelay(25, 70, () => 1), 70);
});

test('strip parts: signature as sent, FT stamps only when ft === true (default off)', () => {
    const base = { from: '2026-12-10T17:00:00Z', signature: 'SIG', labels: { next: 'next', now: 'flovan time' } };
    // default: no ft key → signature without FT, no clock at all (no next target)
    let p = stripParts(base);
    assert.deepEqual(p, { sig: 'SIG', sigFt: null, clock: null });
    for (const junk of [false, 'true', 1, null, undefined]) assert.equal(stripParts({ ...base, ft: junk }).sigFt, null);
    // ft on → FT next to the signature + the live FT clock
    p = stripParts({ ...base, ft: true }, new Date('2026-12-10T18:00:00Z'));
    assert.equal(p.sigFt, 'FT ' + formatFt(new Date('2026-12-10T17:00:00Z')));
    assert.deepEqual(p.clock, { label: 'flovan time', ft: 'FT ' + formatFt(new Date('2026-12-10T18:00:00Z')), countdown: false, live: true });
    // next target: countdown always, target FT only with ft on
    const nx = { ...base, next: { at: '2026-12-12T17:00:00Z', label: 'two' } };
    assert.deepEqual(stripParts(nx).clock, { label: 'next · two', ft: null, countdown: true });
    assert.equal(stripParts({ ...nx, ft: true }).clock.ft, 'FT ' + formatFt(new Date('2026-12-12T17:00:00Z')));
    // no signature → nothing in the signature row
    assert.deepEqual(stripParts({ ...base, signature: null, ft: true }).sig, null);
    assert.equal(stripParts({ ...base, signature: null, ft: true }).sigFt, null);
});

test('effect-only phases: explicit strip flag wins; no title/lines/link = effect only (works with an older server)', () => {
    assert.equal(effectOnly(null), false);
    assert.equal(effectOnly({ strip: false, title: 'T', lines: ['x'] }), true);
    assert.equal(effectOnly({ strip: true }), false);
    // older server (no `strip` key): derived from the content
    assert.equal(effectOnly({ title: null, lines: [], link: null, signature: null }), true);
    assert.equal(effectOnly({ title: null, lines: [], link: null, signature: 'SIG' }), true, 'a lone signature never makes a strip');
    assert.equal(effectOnly({ title: 'T', lines: [] }), false);
    assert.equal(effectOnly({ title: null, lines: ['x'] }), false);
    assert.equal(effectOnly({ title: null, lines: [], link: { url: '/x' } }), false);
});

test('mask flash: rare, short, small; off without glyph / with mask null|false / on strip phases', () => {
    const fxo = { strip: false, glyph: '/api/v2/takeover/asset/m.svg?v=1' };
    assert.deepEqual(maskPlan(fxo), { ...MASK_DEFAULTS });
    assert.deepEqual(MASK_DEFAULTS, { min: 40, max: 90, msMin: 150, msMax: 300, size: 40 });
    assert.equal(maskPlan({ ...fxo, glyph: null }), null);
    assert.equal(maskPlan({ ...fxo, mask: null }), null);
    assert.equal(maskPlan({ ...fxo, mask: false }), null);
    assert.equal(maskPlan({ ...fxo, strip: true, title: 'T' }), null);
    // clamps: ≥ 20 s apart, 80–400 ms, 24–64 px
    assert.deepEqual(maskPlan({ ...fxo, mask: { min: 1, max: 0, msMin: 1, msMax: 9999, size: 500 } }), { min: 20, max: 20, msMin: 80, msMax: 400, size: 64 });
    assert.deepEqual(maskPlan({ ...fxo, mask: { min: 'x', size: 2 } }), { ...MASK_DEFAULTS, size: 24 });
    const p = maskPlan(fxo);
    for (let i = 0; i < 500; i++) {
        const d = nextMaskDelay(p);
        assert.ok(d >= 40 && d <= 90);
        const ms = maskDuration(p);
        assert.ok(ms >= 150 && ms <= 300);
    }
    assert.equal(nextMaskDelay(p, () => 0), 40);
    assert.equal(maskDuration(p, () => 1), 300);
});

test('mask spot: four corners in random order, inside the viewport, below the nav and above the env banner', () => {
    for (let i = 0; i < 50; i++) assert.deepEqual([...cornerOrder()].sort(), ['bl', 'br', 'tl', 'tr']);
    assert.deepEqual(cornerOrder(() => 0.99), ['tl', 'tr', 'bl', 'br']);
    const o = { inset: 18, topBar: 72, bottomBar: 28 };
    assert.deepEqual(cornerBox('tl', 40, 1440, 900, o), { left: 18, top: 90 });
    assert.deepEqual(cornerBox('tr', 40, 1440, 900, o), { left: 1382, top: 90 });
    assert.deepEqual(cornerBox('bl', 40, 1440, 900, o), { left: 18, top: 814 });
    assert.deepEqual(cornerBox('br', 40, 390, 844, { inset: 18 }), { left: 332, top: 786 });
    assert.equal(cornerBox('tl', 40, 50, 900, o), null, 'too narrow');
    assert.equal(cornerBox('tl', 40, 1440, 120, o), null, 'no room under the nav');
});

test('quiet pages: wallet / transaction / sign-in flows get no effect at all', () => {
    for (const p of ['/builder', '/builder/flobot', '/flobot/builder', '/pack', '/pack/buy', '/collection/0x2538515561c0c431', '/passkey', '/login', '/admin/x', '/swap'])
        assert.equal(quietPath(p), true, p);
    for (const p of ['/', '/explore', '/flovatar/1', '/marketplace', '/story', '/dust', '/portal', '/flovatars'])
        assert.equal(quietPath(p), false, p);
    assert.equal(quietPath('/marketplace', ['marketplace']), true, 'extra segments from the server');
    assert.equal(quietPath('/BUILDER'), true);
    assert.ok(QUIET_SEGMENTS.includes('collection'));
});

test('links from the runtime config: same-site paths or https only', () => {
    assert.equal(safeHref('/somewhere?x=1'), '/somewhere?x=1');
    assert.equal(safeHref('https://flovatar.com/x'), 'https://flovatar.com/x');
    for (const bad of ['javascript:alert(1)', 'data:text/html,x', '//evil.example', 'http://flovatar.com', ' /x', null]) assert.equal(safeHref(bad), null);
});

test('SVG gets explicit size for canvas drawing; export layouts', () => {
    assert.match(withSize('<svg viewBox="0 0 3000 3000"><g/></svg>'), /^<svg xmlns="http:\/\/www.w3.org\/2000\/svg" height="3000" width="3000" viewBox/);
    assert.equal(withSize('<svg width="10" height="10" xmlns="http://www.w3.org/2000/svg"></svg>'), '<svg width="10" height="10" xmlns="http://www.w3.org/2000/svg"></svg>');
    const sq = composeLayout(1080, 1080);
    assert.deepEqual([sq.ax, sq.ay, sq.as, sq.band], [0, 0, 1080, false]);
    const pt = composeLayout(1080, 1350);
    assert.equal(pt.as, 1080);
    assert.ok(pt.ay > 0 && pt.ay + pt.as < 1350 && pt.tagY > pt.ay + pt.as && pt.tagY < 1350 && pt.band);
});

test('the takeover layer never talks to a wallet and ships no copy', () => {
    for (const f of ['resources/js/standalone/takeover.js', 'resources/js/standalone/takeover-core.mjs']) {
        const src = fs.readFileSync(path.join(root, f), 'utf8').replace(/^\s*\/\/.*$/gm, '');
        for (const bad of ['fcl.', 'window.fcl', '@onflow', 'authenticate', 'currentUser', 'ensureLoginNonce', 'loadLoginNonce', 'createSignature', '/login', 'connectWallet', 'axios', "setAttribute('@click", "setAttribute('x-on:click", 'innerHTML', 'eval(']) {
            assert.ok(!src.includes(bad), `${f} must not contain ${bad}`);
        }
    }
    // the tool reads the connected address only from FCL's stored session (snapshot), never authenticate/sign
    const tool = fs.readFileSync(path.join(root, 'resources/js/standalone/pfp-tool.js'), 'utf8');
    for (const bad of ['authenticate(', 'authorization', 'mutate(', 'signUserMessage', 'createSignature', 'innerHTML']) assert.ok(!tool.includes(bad), `pfp-tool must not contain ${bad}`);
});
