/**
 * flovatar.com/portal (resources/views/portal-page.blade.php, docs/PORTAL-PAGE.md): the porthole + the notify form.
 *
 * Porthole: the Portal's WebGL porthole (portal/porthole.js, same file as on the Solana site), calm/closed ("idle") in
 * tease and paused, open ("ready") in live. No WebGL / context lost = the CSS still under it stays. Reduced motion: the
 * porthole draws one still frame by itself. Decorative (aria-hidden).
 *
 * Notify form: POST /portal/notify with axios (bootstrap.js adds the CSRF token from /csrf-token: the page is
 * edge-cached and carries none). Messages come from the form's data-msg-* attributes (copy lives in the view).
 */
import {createPorthole} from './portal/porthole.js';

function startPorthole() {
    const gate = document.querySelector('[data-pp-gate]');
    if (!gate) { return; }
    const canvas = gate.querySelector('canvas');
    if (/[?&]gl=0\b/.test(window.location.search)) { return; }
    let p = null;
    const flat = () => gate.classList.remove('is-gl');
    const live = () => { gate.classList.add('is-gl'); if (p) { p.setPhase(gate.dataset.phase || 'idle'); } };
    try {
        p = createPorthole(canvas, {gate, span: 2.5, seed: 7, onLost: flat, onRestored: live});
    } catch (e) {
        p = null;
    }
    if (p) {
        live();
        window.__portalPage = {porthole: p};
    }
}

function setupNotify(form) {
    const box = form.closest('.pp-notify');
    const msg = form.querySelector('[data-pp-msg]');
    const btn = form.querySelector('[data-pp-submit]');
    const done = box && box.querySelector('[data-pp-done]');
    const say = (key) => {
        msg.textContent = form.dataset['msg' + key.charAt(0).toUpperCase() + key.slice(1)] || '';
        msg.hidden = false;
        msg.classList.add('is-error');
    };
    form.addEventListener('submit', (ev) => {
        ev.preventDefault();
        if (form.__busy) { return; }
        if (!window.axios) { say('busy'); return; }
        const data = new FormData(form);
        const body = {email: String(data.get('email') || '').trim(), consent: data.get('consent') ? 1 : 0, hp: String(data.get('hp') || '')};
        form.__busy = true;
        btn.disabled = true;
        msg.hidden = true;
        window.axios.post(form.getAttribute('action'), body, {headers: {Accept: 'application/json'}}).then((res) => {
            const state = res && res.data && res.data.state === 'already' ? 'already' : 'done';
            if (done) {
                done.querySelector('[data-pp-done-text]').textContent = form.dataset[state === 'already' ? 'msgAlready' : 'msgDone'];
                form.hidden = true;
                done.hidden = false;
                done.focus();
            }
            box && box.setAttribute('data-pp-state', state);
        }).catch((err) => {
            const r = err && err.response;
            if (r && r.status === 422 && r.data && r.data.error === 'consent') {
                const c = form.querySelector('input[name=consent]');
                if (c && c.reportValidity) { c.reportValidity(); }
                return;
            }
            say(r && r.status === 422 ? 'invalid' : 'busy');
        }).finally(() => {
            form.__busy = false;
            btn.disabled = false;
        });
    });
}

function init() {
    startPorthole();
    document.querySelectorAll('[data-pp-notify]').forEach(setupNotify);
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
} else {
    init();
}
