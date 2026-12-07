/**
 * The island preselected at Commit in the FUB studio (/builder/fub?island=<island asset>: the island page's "Build a FUB
 * here"). Kept for the visit (sessionStorage) so it survives "New draft" → /builder/fub/{id}; used once per page, so a
 * later pick by hand is never overridden. Only a free island of the wallet (no FUB yet) can be preselected.
 */
const KEY = 'flovatar.solfub.island';
const ADDRESS = /^[1-9A-HJ-NP-Za-km-z]{32,44}$/;

export function wantedIsland(search, storage) {
    const q = new URLSearchParams(search || '').get('island') || '';
    if (ADDRESS.test(q)) {
        try { storage && storage.setItem(KEY, q); } catch (e) { /* private mode */ }
        return q;
    }
    try { const s = storage ? storage.getItem(KEY) || '' : ''; return ADDRESS.test(s) ? s : ''; } catch (e) { return ''; }
}

/** The commit island: the wanted one when it is free, else the current pick when still free, else the first free one. */
export function pickIsland(islands, want, current) {
    const free = (islands || []).filter((i) => i.free);
    if (want && free.some((i) => i.address === want)) { return want; }
    if (current && free.some((i) => i.address === current)) { return current; }
    return free.length ? free[0].address : '';
}

/** One-shot: the wanted island the first time it is asked for, '' afterwards. */
export function islandPreference(search, storage) {
    let want = wantedIsland(search, storage);
    return {
        get wanted() { return want; },
        take() { const w = want; want = ''; return w; },
    };
}
