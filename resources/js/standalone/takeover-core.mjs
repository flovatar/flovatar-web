// Pure helpers of the takeover layer (resources/js/standalone/takeover.js). No DOM, no network: unit-tested by
// tests/js/takeover.test.mjs.

/** Shortest time any burst frame stays on screen. 340 ms → at most 3 changes / 1.5 flashes per second (WCAG 2.3.1). */
export const MIN_FRAME_MS = 340;

/** Flovan time: FT = 5000 + (decimal Earth year − 2000) × 2.5 (UTC), 4 decimals. */
export function flovanTime(date) {
    const t = date instanceof Date ? date.getTime() : Number(date);
    const y = new Date(t).getUTCFullYear();
    const start = Date.UTC(y, 0, 1);
    const end = Date.UTC(y + 1, 0, 1);
    return 5000 + (y + (t - start) / (end - start) - 2000) * 2.5;
}

export function formatFt(date) {
    return flovanTime(date).toFixed(4);
}

/** "2d 04:12:33" / "04:12:33" (never negative). */
export function formatCountdown(ms) {
    let s = Math.max(0, Math.floor(ms / 1000));
    const d = Math.floor(s / 86400);
    s -= d * 86400;
    const h = Math.floor(s / 3600);
    s -= h * 3600;
    const m = Math.floor(s / 60);
    s -= m * 60;
    const pad = (n) => String(n).padStart(2, '0');
    return (d > 0 ? d + 'd ' : '') + pad(h) + ':' + pad(m) + ':' + pad(s);
}

/**
 * Frames of one glitch burst: [{bands: [{top, height, shift, hue}], ms}], each frame ≥ MIN_FRAME_MS, at most 2 frames
 * (= one burst never exceeds 2 changes + the final "off"). `rand` is injectable for tests.
 */
export function burstFrames(intensity = 0.6, rand = Math.random) {
    const k = Math.max(0, Math.min(1, Number(intensity) || 0));
    const frames = [];
    const n = k > 0.4 ? 2 : 1;
    for (let f = 0; f < n; f++) {
        const bands = [];
        const count = 2 + Math.round(k * 4 * rand());
        for (let i = 0; i < count; i++) {
            bands.push({
                top: Math.round(rand() * 96),            // % of the viewport
                height: Math.round(1 + rand() * (2 + 10 * k)), // % of the viewport
                shift: Math.round((rand() - 0.5) * 40 * k),    // px
                hue: Math.round(60 + rand() * 240),            // deg (hue-rotate: keeps luminance)
            });
        }
        frames.push({ bands, ms: MIN_FRAME_MS + Math.round(rand() * 120) });
    }
    return frames;
}

/** Seconds until the next burst: uniform in [min, max] (min clamped to ≥ 8 s). */
export function nextBurstDelay(min = 25, max = 70, rand = Math.random) {
    const lo = Math.max(8, Number(min) || 25);
    const hi = Math.max(lo, Number(max) || lo);
    return lo + (hi - lo) * rand();
}

/**
 * What the strip shows besides the title/lines, from the public overlay config `o` (App\Support\Takeover):
 *  - sig:   the signature line or null; sigFt: the phase start as "FT …" next to it (only while o.ft)
 *  - clock: null (nothing on the right) or {label, ft, countdown}
 *      next target set: label "next · <label>", ft = target FT (only while o.ft), countdown = true
 *      no next target:  the live FT clock (label "now") while o.ft, else no clock at all
 * FT stamps are OFF unless the server sends ft === true (default off).
 */
export function stripParts(o, now = new Date()) {
    const L = (o && o.labels) || {};
    const ft = !!(o && o.ft === true);
    const out = { sig: null, sigFt: null, clock: null };
    if (o && o.signature) {
        out.sig = o.signature;
        if (ft && o.from) out.sigFt = 'FT ' + formatFt(new Date(o.from));
    }
    if (o && o.next) {
        out.clock = {
            label: (L.next || 'Next') + (o.next.label ? ' · ' + o.next.label : ''),
            ft: ft ? 'FT ' + formatFt(new Date(o.next.at)) : null,
            countdown: true,
        };
    } else if (ft) {
        out.clock = { label: L.now || 'FT', ft: 'FT ' + formatFt(now), countdown: false, live: true };
    }
    return out;
}

/**
 * Effect-only phase ("glitch only"): no strip, no text, no buttons — just the glitch bursts (+ the rare mask flash).
 * Explicit `strip: false|true` from the server wins; otherwise a phase without title, lines and link is effect-only
 * (so the same script also works with an older server that does not send `strip`).
 */
export function effectOnly(o) {
    if (!o) return false;
    if (o.strip === false) return true;
    if (o.strip === true) return false;
    return !o.title && !(Array.isArray(o.lines) && o.lines.length) && !o.link;
}

export const MASK_DEFAULTS = Object.freeze({ min: 40, max: 90, msMin: 150, msMax: 300, size: 40 });

const num = (v, d) => (v === null || v === '' || v === undefined || !Number.isFinite(Number(v)) ? d : Number(v));
const clamp = (v, lo, hi) => Math.max(lo, Math.min(hi, v));

/**
 * Mask flash settings of an effect-only phase, or null (no flashes): needs the glyph image, `mask: null|false` turns it
 * off, a missing `mask` key = defaults (one flash every 40–90 s, 150–300 ms, 40 px). Clamped: ≥ 20 s apart, 80–400 ms,
 * 24–64 px — one short appearance, never a repeated flash (WCAG 2.3.1).
 */
export function maskPlan(o) {
    if (!o || !o.glyph || !effectOnly(o) || o.mask === null || o.mask === false) return null;
    const m = o.mask && typeof o.mask === 'object' ? o.mask : {};
    const min = Math.max(20, num(m.min, MASK_DEFAULTS.min));
    const max = Math.max(min, num(m.max, MASK_DEFAULTS.max));
    const msMin = clamp(num(m.msMin, MASK_DEFAULTS.msMin), 80, 400);
    const msMax = clamp(Math.max(msMin, num(m.msMax, MASK_DEFAULTS.msMax)), msMin, 400);
    const size = clamp(Math.round(num(m.size, MASK_DEFAULTS.size)), 24, 64);
    return { min, max, msMin, msMax, size };
}

/** Seconds until the next mask flash (uniform in [min, max]). */
export function nextMaskDelay(plan, rand = Math.random) {
    return plan.min + (plan.max - plan.min) * rand();
}

/** How long one flash stays (ms, uniform in [msMin, msMax]). */
export function maskDuration(plan, rand = Math.random) {
    return Math.round(plan.msMin + (plan.msMax - plan.msMin) * rand());
}

/** The four corners in random order (tl, tr, bl, br). */
export function cornerOrder(rand = Math.random) {
    const c = ['tl', 'tr', 'bl', 'br'];
    for (let i = c.length - 1; i > 0; i--) {
        const j = Math.floor(rand() * (i + 1));
        [c[i], c[j]] = [c[j], c[i]];
    }
    return c;
}

/**
 * Top-left of a `size` box in `corner` of a vw × vh viewport, `inset` px from the edges, below a top bar of `topBar` px
 * and above a bottom bar of `bottomBar` px. null when it does not fit.
 */
export function cornerBox(corner, size, vw, vh, { inset = 18, topBar = 0, bottomBar = 0 } = {}) {
    const left = corner[1] === 'l' ? inset : vw - inset - size;
    const top = corner[0] === 't' ? topBar + inset : vh - bottomBar - inset - size;
    if (left < 0 || top < 0 || left + size > vw || top + size > vh - bottomBar || top < topBar) return null;
    return { left, top };
}

/**
 * Pages where the layer does nothing at all (wallet / transaction / sign-in flows): any path segment in this list or in
 * the server's extra `quiet` list. Segments, not full paths, so /collection/0x… and /builder/flobot are covered.
 */
export const QUIET_SEGMENTS = Object.freeze(['builder', 'pack', 'packs', 'sportpacks', 'collection', 'passkey', 'login',
    'admin', 'checkout', 'sign', 'claim', 'swap', 'wallet', 'airdrops', 'inbox']);

export function quietPath(pathname, extra = []) {
    const segs = String(pathname || '/').toLowerCase().split('/').filter(Boolean);
    const list = QUIET_SEGMENTS.concat(Array.isArray(extra) ? extra.map((s) => String(s).toLowerCase()) : []);
    return segs.some((s) => list.includes(s));
}

/** Same-site path or https URL (everything else — javascript:, data:, … — is dropped). */
export function safeHref(url) {
    if (typeof url !== 'string') return null;
    if (/^\/(?!\/)[A-Za-z0-9/_\-.?=&%]*$/.test(url)) return url;
    if (/^https:\/\/[A-Za-z0-9.-]+(\/[A-Za-z0-9/_\-.?=&%]*)?$/.test(url)) return url;
    return null;
}
