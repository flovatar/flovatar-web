/* Site v2 transaction loader: which Flovatar rides the Transtator. Pure helpers (tests/js/tx-loader.test.mjs).
 *
 * Order: the one the caller named → the item the visitor just acted on (the Flovatar picture next to the button they
 * pressed) → the Flovatar of the item page → the signed-in visitor's first Flovatar (remembered when their collection
 * was read on some page) → a community pick, a different one each transaction (the homepage list, config/site_v2.php).
 * Only ids already known on the page: nothing is looked up during a transaction.
 */
const SRC = [
    /\/api\/image\/(?:nobg\/|png\/|png\/nobg\/|jpg\/)?(\d+)(?:[/?#]|$)/,
    /\/flovatars?\/(?:png\/)?(\d+)(?:-nobg)?\.(?:png|jpe?g|svg)/,
];

export function idFromSrc(src) {
    const s = String(src || '');
    for (const re of SRC) { const m = re.exec(s); if (m) { return Number(m[1]); } }
    return null;
}

/** /flovatars/123 or /flovatars/123/0xabc… */
export function idFromPath(path) {
    const m = /^\/flovatars\/(\d+)(?:\/|$)/.exec(String(path || ''));
    return m ? Number(m[1]) : null;
}

export const svgUrl = (id) => '/api/image/nobg/' + Number(id);

export function parsePicks(raw) {
    return String(raw || '').split(',').map((x) => parseInt(x, 10)).filter((n) => Number.isInteger(n) && n > 0);
}

export function choose(c = {}) {
    const ok = (v) => Number.isInteger(Number(v)) && Number(v) > 0;
    if (typeof c.explicit === 'string' && /^(\/|https?:)/.test(c.explicit)) { return { url: c.explicit, id: null, source: 'explicit' }; }
    for (const k of ['explicit', 'clicked', 'pathId', 'mine']) {
        if (ok(c[k])) { return { id: Number(c[k]), url: svgUrl(c[k]), source: k }; }
    }
    const picks = (c.picks || []).filter(ok);
    if (picks.length) { const id = Number(picks[((Number(c.turn) || 0) % picks.length + picks.length) % picks.length]); return { id, url: svgUrl(id), source: 'community' }; }
    return null;
}

/** The one Flovatar picture around the control the visitor pressed (a card, a detail panel); null when ambiguous. */
export function idNear(el, maxUp = 7) {
    for (let n = el, up = 0; n && n.querySelectorAll && up <= maxUp; n = n.parentElement, up++) {
        const ids = new Set();
        const imgs = n.querySelectorAll('img');
        if (imgs.length > 24) { return null; }
        for (const img of imgs) { const id = idFromSrc(img.getAttribute('src')); if (id) { ids.add(id); } }
        if (ids.size === 1) { return [...ids][0]; }
        if (ids.size > 1) { return null; }
    }
    return null;
}
