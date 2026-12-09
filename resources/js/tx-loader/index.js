/* Site v2 transaction loader "The Transtator" (SITE_V2_MODE, App\Support\SiteV2): own bundle (public/js/tx-loader.js),
 * loaded by resources/views/partials/v2/tx-loader.blade.php, i.e. only on pages rendered with body.site-v2.
 *
 * window.txLoader = { start({kind, label, retry, flovatar}), status(n | fclStatus, txId), success(msg),
 *                     error(msg, {retry, declined}), declined(), done(), expand(), minimize(), state }
 * Minimized by default: every wait is a compact toast; clicking it opens the full overlay. Full screen only when needed:
 * while a wallet / passkey prompt is open the overlay guards the page, then it minimizes by itself. Nothing is remembered.
 * The site's own events (loading-start / waiting-seal / loading-completed / transaction-error) are mapped in
 * adapter.mjs, and resources/js/flow/fcl-tx.js reports the real status of every transaction it sends.
 * No console calls in this bundle (NodePolyfillPlugin would pull console-browserify into it).
 */
import { createController } from './machine.mjs';
import { listen, publicApi } from './adapter.mjs';
import { choose, idNear, idFromPath, parsePicks } from './flovatar.mjs';
import { createView } from './view.js';

(function boot() {
    const el = document.getElementById('tx-loader');
    if (!el || window.txLoader || !document.body || !document.body.classList.contains('site-v2')) { return; }

    let store = null;
    try { store = window.sessionStorage; store.getItem('txl.turn'); } catch (e) { store = null; }
    const get = (k) => { try { return store ? store.getItem(k) : null; } catch (e) { return null; } };
    const set = (k, v) => { try { if (store) { store.setItem(k, v); } } catch (e) { /* private mode */ } };

    const ctl = createController({ net: el.dataset.net });
    const picks = parsePicks(el.dataset.picks);

    // The Flovatar picture next to the control the visitor pressed (the item being bought / acted on).
    let clicked = null;
    document.addEventListener('click', (e) => {
        const t = e.target;
        if (!t || !t.closest || t.closest('.txl')) { return; }
        const id = idNear(t.closest('button,a,[role="button"],.btn') || t);
        if (id) { clicked = { id, at: Date.now() }; }
    }, true);

    // The signed-in visitor's first Flovatar, remembered when a page read their collection (no request of our own).
    const me = () => String((window.user && window.user.addr) || '').toLowerCase();
    window.addEventListener('collections-flovatar-ids-loaded', (e) => {
        try {
            const c = e.detail && e.detail.collections;
            const ids = c && Array.isArray(c.flovatarIds) ? c.flovatarIds.map(Number).filter((n) => n > 0) : [];
            if (ids.length && me() && String(c.address || '').toLowerCase() === me()) { set('txl.mine', me() + ':' + Math.min.apply(null, ids)); }
        } catch (err) { /* not ours */ }
    });
    const mine = () => {
        const v = String(get('txl.mine') || '').split(':');
        return v.length === 2 && v[0] && v[0] === me() ? Number(v[1]) : null;
    };
    const turn = () => {
        let n = parseInt(get('txl.turn'), 10);
        if (!Number.isInteger(n)) { n = Math.floor(Math.random() * Math.max(1, picks.length)); }
        set('txl.turn', String(n + 1));
        return n;
    };

    const view = createView(ctl, {
        flovatar: (s) => choose({
            explicit: s.flovatar,
            clicked: clicked && Date.now() - clicked.at < 90000 ? clicked.id : null,
            pathId: idFromPath(window.location.pathname),
            mine: mine(),
            picks,
            turn: turn(),
        }),
    });

    listen(ctl, window, { isPasskey: () => !!(window.extSession && window.extSession.active) });
    const api = publicApi(ctl);
    // QA handle (freeze frames, shorter timers); not part of the API
    Object.defineProperty(api, '_', { value: { ctl, view }, enumerable: false });
    window.txLoader = api;
    window.dispatchEvent(new CustomEvent('txl:ready'));
})();
