/**
 * Asteroid Islands on Solana: scene rendering in the browser = the Flow testnet build's renderer
 * (resources/js/islands/compose.mjs: byte-identical composition, premium residents at the art's anchors, the first
 * standard resident on the display screen), fed with Solana data. The result is shown as an <img> of a blob URL so the
 * animated templates keep playing; residents are embedded as data: URIs (an <img>-embedded SVG loads nothing else).
 */
import {
    composeScene, displayFix, insertScreen, screenFragment, templateScreen, defaultAnchors, residentGroupSvg, injectResidents,
    SCREEN_PLACEHOLDER,
} from '../islands/compose.mjs';

const svgCache = new Map();
const artCache = new Map();

/** Template art {svg, svgFront, svgLength, svgFrontLength} by id (fetched once per page). */
export async function loadTemplates(api, ids) {
    const want = [...new Set(ids.map(Number).filter((id) => id > 0 && !svgCache.has(id)))];
    await Promise.all(want.map((id) => api.template(id).then((t) => svgCache.set(id, t), () => svgCache.set(id, null))));
    const out = {};
    for (const id of ids) { const t = svgCache.get(Number(id)); if (t) { out[id] = t; } }
    return out;
}

/** Resident art as a data: URI (same-origin /islands/api/art/{asset}), null when it can't be drawn. */
export function artDataUri(api, asset) {
    if (!artCache.has(asset)) {
        artCache.set(asset, fetch(api.artUrl(asset), {credentials: 'same-origin'})
            .then((r) => (r.ok ? r.blob() : null))
            .then((b) => (b ? new Promise((resolve) => { const fr = new FileReader(); fr.onload = () => resolve(String(fr.result)); fr.onerror = () => resolve(null); fr.readAsDataURL(b); }) : null))
            .catch(() => null));
    }
    return artCache.get(asset);
}

/** Premium anchors of a scene: structure metadata wins over base, defaults fill the rest (IslandScene::anchors). */
export function anchorsFor(cfg, rarity, layers) {
    const n = (cfg.premium || {})[rarity] || 0;
    const byId = Object.fromEntries((cfg.templates || []).map((t) => [t.id, t]));
    const found = {};
    for (const layer of ['base', 'structure']) {
        const t = byId[(layers || {})[layer]];
        for (const [slot, a] of Object.entries((t && t.anchors) || {})) { found[slot] = a; }
    }
    const out = {};
    const defs = defaultAnchors(n);
    for (let i = 1; i <= n; i++) { out['P' + i] = found['P' + i] || defs['P' + i]; }
    return out;
}

/**
 * Full scene SVG. island = {layers, tint, serial, rarity}; residents = [{slot, href}] (premium, valid, drawn),
 * screen = {href} | 'placeholder' | null (first standard resident on the display).
 */
export function sceneSvg(cfg, island, templates, residents = [], screen = null) {
    let svg = composeScene(cfg, island.layers || {}, island.tint || null, island.serial ?? null, templates);
    const displayId = (island.layers || {}).display;
    const displayInfo = (cfg.templates || []).find((t) => t.id === Number(displayId));
    const scr = displayInfo ? templateScreen(displayInfo) : null;
    if (scr && screen) {
        const href = screen === 'placeholder' ? SCREEN_PLACEHOLDER : screen.href;
        if (href) { svg = insertScreen(svg, screenFragment(scr, href, island.serial ?? 'preview', screen.slot || 'S1'), templates[displayId]); }
    }
    if (residents.length) {
        const anchors = anchorsFor(cfg, island.rarity, island.layers);
        const tier = (cfg.tierScale || {})[island.rarity] || 0.16;
        const groups = {back: [], front: []};
        for (const r of residents) {
            const a = anchors[r.slot];
            if (!a || !r.href) { continue; }
            groups[a[3] === 'back' ? 'back' : 'front'].push([a[1], residentGroupSvg(r.slot, a, r.href, tier, 1)]);
        }
        const join = (l) => l.sort((x, y) => x[0] - y[0]).map((x) => x[1]).join('');
        svg = injectResidents(svg, join(groups.back), join(groups.front), '');
    }
    return displayFix(svg);
}

let lastUrls = new Map();
/** svg → blob URL (the previous URL of the same `slot` is revoked). */
export function blobUrl(svg, slot = 'main') {
    const url = URL.createObjectURL(new Blob([svg], {type: 'image/svg+xml'}));
    const old = lastUrls.get(slot);
    if (old) { setTimeout(() => URL.revokeObjectURL(old), 2000); }
    lastUrls.set(slot, url);
    return url;
}
