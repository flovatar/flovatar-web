/* Site v2 transaction loader: the two faces of one state (resources/js/tx-loader/machine.mjs).
 *   toast    compact, bottom corner, never blocks the page; a tiny live Transtator + state line + real status steps +
 *            tx chip. Click / Enter / Space opens the overlay.
 *   overlay  the full Transtator: a modal dialog (focus trapped, page inert) with "Minimize" (and Esc) back to the toast.
 * Markup is built here (the Blade partial is only a mount point), every class is under .txl (resources/scss/v2/_tx-loader.scss).
 */
import { WAIT, explorer, shortId, friendly } from './machine.mjs';
import { COPY, LORE, NOTE, NO_POPUP, SR, RAIL, STEPS, STEP_LORE, KICKER, copyKey } from './copy.mjs';
import { createScene } from './scene.js';

const ARROW = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 18 18 6M8 6h10v10"/></svg>';
const MINI = '<span class="txa-m"><i></i><i></i><i></i><b></b></span>';
const esc = (s) => String(s == null ? '' : s).replace(/[&<>"]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]));
const mq = typeof window.matchMedia === 'function' ? window.matchMedia('(prefers-reduced-motion: reduce)') : { matches: false };

export function createView(ctl, opt = {}) {
    const env = { reduce: null };                       // QA can force the reduced-motion path
    const isReduce = () => (env.reduce == null ? mq.matches : env.reduce);
    const mountTo = () => opt.mount || document.body;
    let snap = ctl.snapshot(), toast = null, overlay = null, live = null, raf = 0, frozen = null;
    let fvUrl = '', lastRun = -1, inerted = [], returnFocus = null, wasExpanded = false, hideTimer = { t: 0, o: 0 };
    const born = new WeakMap();                         // QA freeze(): the state an animation first appeared in

    // ───────────────────────── shared bits
    const setTxt = (node, txt) => { if (node && node.dataset.v !== txt) { node.dataset.v = txt; node.innerHTML = '<span>' + esc(txt) + '</span>'; } };
    function ensureLive() {
        if (live) { return live; }
        const box = document.createElement('div');
        box.className = 'txl txl-live';
        box.innerHTML = '<p class="txl__vh" role="status" aria-live="polite"></p><p class="txl__vh" role="alert"></p>';
        mountTo().appendChild(box);
        live = { box, status: box.firstChild, alert: box.lastChild, v: '' };
        return live;
    }
    function announce(s) {
        const L = ensureLive();
        const key = copyKey(s);
        const waiting = WAIT.includes(s.state);
        let text = '', loud = false;
        if (s.state === 'error' && !s.declined) { loud = true; text = (s.notice ? '' : SR.error + ' ') + (friendly(s.message) || (s.notice ? 'Something went wrong.' : '')); }
        else if (s.state !== 'idle') { text = s.long && waiting ? SR.long : (s.state === 'sealed' && s.note) ? SR.sealed + ' ' + s.note : SR[key] || ''; }
        text = text.trim();
        const v = (loud ? '!' : '') + text;
        if (L.v === v) { return; }
        L.v = v;
        L.status.textContent = loud ? '' : text;
        L.alert.textContent = loud ? text : '';
    }
    const fx = (s) => {
        const now = Date.now(), r = isReduce();
        return { state: s.state, prev: s.prev, declined: s.declined || s.notice, t: frozen ? frozen.t : r ? 1e7 : now - s.enteredAt, T: frozen ? frozen.T : r ? 0 : now - s.openedAt };
    };
    function texts(s) {
        const key = copyKey(s), cp = COPY[key] || {}, waiting = WAIT.includes(s.state);
        const reason = s.state === 'error' ? friendly(s.message) : '';
        const stop = reason && !/[.!?…]$/.test(reason) ? '.' : '';
        let line = cp.cs || cp.s || '';
        if (s.state === 'error' && !s.declined) { line = s.notice ? (reason || 'Something went wrong. Open for details.') : (reason ? reason + stop + ' ' : '') + (reason ? 'No changes were made.' : 'No changes were made. Open for details.'); }
        else if (s.state === 'sealed' && s.note) { line = s.note; }
        else if (s.long && waiting) { line = LORE[s.lore % LORE.length]; }
        else if (s.long && s.state === 'sign' && s.kind === 'wallet') { line = NO_POPUP; }
        return { key, cp, waiting, reason, line };
    }

    // ───────────────────────── toast
    function buildToast() {
        const el = document.createElement('div');
        el.className = 'txl txl--toast txl--a';
        el.hidden = true;
        el.setAttribute('role', 'group');
        el.setAttribute('aria-label', 'Transaction progress');
        el.innerHTML = `<button type="button" class="txl__open" data-act="expand" aria-haspopup="dialog" aria-expanded="false">
<span class="txl__mini" aria-hidden="true">${MINI}</span>
<span class="txl__ct"><span class="txl__title"></span><span class="txl__sub"></span></span></button>
<button type="button" class="txl__x" data-act="dismiss" aria-label="Hide">×</button>
<div class="txl__foot"><span class="txl__rail" aria-hidden="true"><i></i><i></i><i></i><i></i><em></em></span><a class="txl__chip" target="_blank" rel="noopener" hidden></a></div>
<div class="txl__acts" hidden></div>`;
        mountTo().appendChild(el);
        const $ = (q) => el.querySelector(q);
        const t = { el, open: $('.txl__open'), title: $('.txl__title'), sub: $('.txl__sub'), x: $('.txl__x'), foot: $('.txl__foot'), rail: $('.txl__rail'), railTxt: $('.txl__rail em'), chip: $('.txl__chip'), acts: $('.txl__acts'), actKey: '' };
        t.scene = createScene(el, $('.txl__mini'), { mini: true, reduce: isReduce });
        el.addEventListener('click', (e) => {
            const b = e.target.closest('[data-act],a');
            if (b && b.tagName === 'A') { return; }
            act(b ? b.dataset.act : 'expand', 'toast');
        });
        return t;
    }
    function renderToast(s) {
        const t = toast, { key, waiting, cp, line } = texts(s);
        const el = t.el;
        el.dataset.state = s.state; el.dataset.prev = s.prev; el.dataset.kind = s.kind;
        el.toggleAttribute('data-long', !!s.long); el.toggleAttribute('data-declined', !!s.declined); el.toggleAttribute('data-notice', !!s.notice);
        el.classList.toggle('txl--reduce', isReduce());
        const banner = document.getElementById('env-banner');
        el.style.setProperty('--txl-b', (banner ? banner.offsetHeight : 0) + 'px');
        const head = cp.c || cp.t || '';
        setTxt(t.title, head);
        setTxt(t.sub, line);
        const step = RAIL[key] || '';
        t.open.setAttribute('aria-label', 'Transaction: ' + head + (step && step !== head ? ', ' + step.toLowerCase() : '') + '. Show the Transtator');
        t.rail.querySelectorAll('i').forEach((p, i) => {
            p.className = i < s.reached ? 'is-done' : (s.state === 'error' && !s.declined && !s.notice && i === s.reached) ? 'is-err' : ((waiting || s.state === 'sign') && i === s.reached) ? 'is-now' : '';
        });
        if (t.railTxt.textContent !== step) { t.railTxt.textContent = step; }
        t.rail.hidden = s.notice;
        t.chip.hidden = !s.txId;
        t.foot.hidden = s.notice && !s.txId;
        if (s.txId && t.chip.dataset.id !== s.txId) {
            t.chip.dataset.id = s.txId; t.chip.href = explorer(s.txId, s.net);
            t.chip.innerHTML = '<span>TX ' + esc(shortId(s.txId)) + '</span>' + ARROW;
            t.chip.setAttribute('aria-label', 'View transaction ' + shortId(s.txId) + ' on Flowscan' + (s.net === 'testnet' ? ' testnet' : '') + ' (new tab)');
        }
        const isErr = s.state === 'error';
        t.x.hidden = isErr;
        t.x.setAttribute('aria-label', s.state === 'sealed' ? 'Dismiss' : 'Hide');
        const acts = isErr ? (s.hasRetry && !s.notice ? [['retry', 'Try again', '']] : []).concat([['close', 'Close', s.hasRetry && !s.notice ? 'ghost' : '']]) : [];
        const k = acts.map((a) => a[0]).join();
        if (k !== t.actKey) { t.actKey = k; t.acts.innerHTML = acts.map((a) => `<button type="button" class="txl__btn txl__btn--sm${a[2] ? ' txl__btn--' + a[2] : ''}" data-act="${a[0]}">${a[1]}</button>`).join(''); }
        t.acts.hidden = !acts.length;
    }

    // ───────────────────────── overlay
    function buildOverlay() {
        const el = document.createElement('div');
        el.className = 'txl txl--overlay txl--a';
        el.hidden = true;
        el.setAttribute('role', 'dialog'); el.setAttribute('aria-modal', 'true'); el.tabIndex = -1;
        el.setAttribute('aria-labelledby', 'txl-title'); el.setAttribute('aria-describedby', 'txl-sub');
        el.innerHTML = `<div class="txl__grid" aria-hidden="true"></div><div class="txl__in">
<p class="txl__kicker"><i aria-hidden="true"></i><span></span></p>
<div class="txl__top"><a class="txl__chip" target="_blank" rel="noopener" hidden></a><button type="button" class="txl__btn txl__btn--ghost txl__btn--sm txl__min" data-act="min">Minimize</button></div>
<div class="txl__scene" aria-hidden="true"><div class="txl__burst"></div><div class="txl__word"></div></div>
<div class="txl__hud"><h2 class="txl__title" id="txl-title"></h2><p class="txl__sub" id="txl-sub"></p><p class="txl__note" hidden></p>
<details class="txl__err" hidden><summary>Technical details</summary><pre></pre></details><div class="txl__actions"></div></div>
<ol class="txl__steps" aria-label="Transaction progress">${STEPS.map((x, i) => `<li><i aria-hidden="true"></i><b>${x}</b><span>${esc(STEP_LORE[i])}</span></li>`).join('')}</ol>
</div>`;
        mountTo().appendChild(el);
        const $ = (q) => el.querySelector(q);
        const v = { el, title: $('.txl__title'), sub: $('.txl__sub'), note: $('.txl__note'), err: $('.txl__err'), actions: $('.txl__actions'), word: $('.txl__word'), burst: $('.txl__burst'), chip: $('.txl__chip'), kick: $('.txl__kicker span'), min: $('.txl__min'), actKey: '' };
        v.scene = createScene(el, $('.txl__scene'), { mini: false, reduce: isReduce });
        el.addEventListener('click', (e) => { const b = e.target.closest('[data-act]'); if (b) { act(b.dataset.act, 'overlay'); } });
        el.addEventListener('keydown', (e) => {
            if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); if (!(snap && snap.locked)) { act('min', 'overlay'); } return; }
            if (e.key !== 'Tab') { return; }
            const f = [...el.querySelectorAll('a[href],button,summary')].filter((n) => !n.closest('[hidden]') && n.offsetParent);
            if (!f.length) { e.preventDefault(); el.focus(); return; }
            const first = f[0], last = f[f.length - 1], a = document.activeElement;
            if (e.shiftKey && (a === first || a === el)) { e.preventDefault(); last.focus(); }
            else if (!e.shiftKey && (a === last || !el.contains(a))) { e.preventDefault(); first.focus(); }
        });
        return v;
    }
    function renderOverlay(s) {
        const v = overlay, { key, waiting, cp, reason } = texts(s);
        const el = v.el;
        el.dataset.state = s.state; el.dataset.prev = s.prev; el.dataset.kind = s.kind;
        v.min.hidden = !!s.locked;                       // prompt overlay: no way around the wallet until the hint shows
        el.toggleAttribute('data-long', !!s.long); el.toggleAttribute('data-declined', !!(s.declined || s.notice));
        el.classList.toggle('txl--reduce', isReduce());
        const bn = document.getElementById('env-banner');
        el.style.setProperty('--txl-b', (bn ? bn.offsetHeight : 0) + 'px');
        setTxt(v.title, cp.t || '');
        let sub = cp.s || '';
        if (s.state === 'error' && !s.declined && reason) { sub = s.notice ? reason : reason + (/[.!?…]$/.test(reason) ? '' : '.') + ' No changes were made.'; }
        else if (s.state === 'sealed' && s.note) { sub = s.note; }
        else if (s.long && waiting) { sub = LORE[s.lore % LORE.length]; }
        setTxt(v.sub, sub);
        v.kick.textContent = KICKER + (s.label ? ' · ' + s.label : '');
        setTxt(v.word, cp.w || '');
        const showNote = s.long && (waiting || (s.state === 'sign' && s.kind === 'wallet'));
        v.note.hidden = !showNote;
        if (showNote) { const nn = NOTE[waiting ? 'wait' : 'sign']; v.note.innerHTML = '<b>' + esc(nn[0]) + '</b>' + esc(nn[1]); }
        const tech = s.state === 'error' && !s.declined && s.message && s.message !== reason;
        v.err.hidden = !tech;
        if (tech) { v.err.querySelector('pre').textContent = String(s.message).slice(0, 1200); } else { v.err.open = false; }
        const acts = s.state === 'error' ? (s.hasRetry && !s.notice ? [['retry', 'Try again', '']] : []).concat([['close', 'Close', s.hasRetry && !s.notice ? 'ghost' : '']]) : [];
        const k = acts.map((a) => a[0]).join();
        if (k !== v.actKey) { v.actKey = k; v.actions.innerHTML = acts.map((a) => `<button type="button" class="txl__btn${a[2] ? ' txl__btn--' + a[2] : ''}" data-act="${a[0]}">${a[1]}</button>`).join(''); }
        const reached = s.reached ? s.reached + 1 : 0;            // rail of five: Signed · Submitted · Finalized · Executed · Sealed
        const failed = s.state === 'error' && !s.declined && !s.notice;
        el.querySelectorAll('.txl__steps li').forEach((li, i) => {
            const done = i < reached, now = i === reached && s.state !== 'error' && s.state !== 'sealed', err = failed && i === reached;
            li.className = (done ? 'is-done ' : '') + (now ? 'is-now ' : '') + (err ? 'is-err ' : '') + (i < reached - 1 ? 'is-fill ' : '') + (i === reached - 1 && waiting ? 'is-wait' : '');
            if (now) { li.setAttribute('aria-current', 'step'); } else { li.removeAttribute('aria-current'); }
        });
        v.burst.style.animation = s.state === 'sealed' && !isReduce() ? 'txl-burst .9s 1400ms cubic-bezier(.2,.9,.1,1) both' : 'none';
        v.chip.hidden = !s.txId;
        if (s.txId && v.chip.dataset.id !== s.txId) {
            v.chip.dataset.id = s.txId; v.chip.href = explorer(s.txId, s.net);
            v.chip.innerHTML = '<span>TX ' + esc(shortId(s.txId)) + '</span>' + ARROW;
            v.chip.setAttribute('aria-label', 'View transaction ' + shortId(s.txId) + ' on Flowscan' + (s.net === 'testnet' ? ' testnet' : '') + ' (new tab)');
        }
    }

    // ───────────────────────── show / hide, focus
    function show(v, which) {
        clearTimeout(hideTimer[which]); hideTimer[which] = 0;
        if (!v.el.hidden && !v.el.classList.contains('is-leaving')) { return false; }
        v.el.hidden = false; v.el.classList.remove('is-leaving');
        return true;
    }
    function hide(v, which, instant) {
        if (!v || v.el.hidden) { return; }
        const done = () => { v.el.hidden = true; v.el.classList.remove('is-leaving'); v.scene.stop(); };
        clearTimeout(hideTimer[which]);
        if (instant || isReduce()) { done(); } else { v.el.classList.add('is-leaving'); hideTimer[which] = setTimeout(done, 220); }
    }
    function trap(on) {
        if (on) {
            const keep = (n) => n === overlay.el || (n.classList && (n.classList.contains('txl') || n.id === 'env-banner'));
            for (const n of document.body.children) { if (!keep(n) && !n.inert) { n.inert = true; inerted.push(n); } }
        } else { inerted.forEach((n) => { n.inert = false; }); inerted = []; }
    }
    function act(a, from) {
        if (a === 'expand') { returnFocus = document.activeElement && document.activeElement !== document.body && !toast.el.contains(document.activeElement) ? document.activeElement : null; ctl.expand(); }
        else if (a === 'min') { ctl.minimize(); }
        else if (a === 'dismiss') { ctl.dismiss(); }
        else if (a === 'close') { ctl.close(); }
        else if (a === 'retry') { ctl.retry(); }
        void from;
    }

    function pickFlovatar(s) {
        if (s.run === lastRun) { return; }
        lastRun = s.run;
        let url = '';
        try { const c = opt.flovatar ? opt.flovatar(s) : null; url = (c && c.url) || ''; } catch (e) { url = ''; }
        fvUrl = url;
    }

    function render(s) {
        const prev = snap; snap = s;
        announce(s);
        if (s.state === 'idle') {
            const hadFocus = overlay && overlay.el.contains(document.activeElement);
            if (overlay) { hide(overlay, 'o'); }
            if (toast) { hide(toast, 't'); }
            if (wasExpanded) { trap(false); wasExpanded = false; if (hadFocus && returnFocus && returnFocus.isConnected) { try { returnFocus.focus({ preventScroll: true }); } catch (e) { /* gone */ } } }
            returnFocus = null;
            stopLoop();
            return;
        }
        pickFlovatar(s);
        if (!toast) { toast = buildToast(); }
        if (s.expanded && !overlay) { overlay = buildOverlay(); }
        const showOverlay = s.expanded, showToast = !s.expanded && !s.dismissed;
        toast.open.setAttribute('aria-expanded', showOverlay ? 'true' : 'false');
        if (showOverlay) {
            overlay.scene.setUrl(fvUrl);
            renderOverlay(s);
            const opened = show(overlay, 'o');
            hide(toast, 't', true);
            if (!wasExpanded) { wasExpanded = true; trap(true); }
            if (opened || (s.state === 'error' && prev.state !== 'error')) {
                const target = s.state === 'error' ? overlay.actions.querySelector('button') : overlay.el;
                try { (target || overlay.el).focus({ preventScroll: true }); } catch (e) { /* not focusable yet */ }
            }
        } else {
            if (showToast) { toast.scene.setUrl(fvUrl); renderToast(s); show(toast, 't'); } else { hide(toast, 't'); }
            if (overlay) {
                const hadFocus = overlay.el.contains(document.activeElement);
                hide(overlay, 'o');
                if (wasExpanded) {
                    wasExpanded = false; trap(false);                // the page is usable again before focus moves back
                    if (hadFocus && showToast) { try { toast.open.focus({ preventScroll: true }); } catch (e) { /* hidden */ } }
                }
            }
        }
        if (isReduce()) { stopLoop(); const v = showOverlay ? overlay : showToast ? toast : null; if (v) { v.scene.still(); } }
        else if (showOverlay || showToast) { startLoop(); } else { stopLoop(); }
    }

    // ───────────────────────── one rAF loop, only while a loader is on screen
    function tick() {
        raf = 0;
        const s = snap;
        if (s.state === 'idle' || frozen) { return; }
        const v = s.expanded ? overlay : s.dismissed ? null : toast;
        if (v && !v.el.hidden) { v.scene.frame(fx(s)); }
        raf = requestAnimationFrame(tick);
    }
    function startLoop() { if (!raf && !frozen) { raf = requestAnimationFrame(tick); } }
    function stopLoop() { if (raf) { cancelAnimationFrame(raf); raf = 0; } }

    const off = ctl.subscribe(render);
    if (mq.addEventListener) { mq.addEventListener('change', () => render(ctl.snapshot())); }

    return {
        env,
        get toast() { return toast; }, get overlay() { return overlay; },
        refresh() { render(ctl.snapshot()); },
        /** QA: hold the picture at `ms` into the current state (null = run again). */
        freeze(ms, T) {
            const s = snap, v = s.expanded ? overlay : toast;
            if (ms == null) { frozen = null; if (v) { v.el.getAnimations({ subtree: true }).forEach((a) => { try { a.play(); } catch (e) { /* done */ } }); } if (s.state !== 'idle' && !isReduce()) { startLoop(); } return; }
            frozen = { t: ms, T: T == null ? ms : T };
            stopLoop();
            if (!v) { return; }
            v.el.getAnimations({ subtree: true }).forEach((a) => {
                try {
                    if (!born.has(a)) { born.set(a, s.serial); }
                    const end = a.effect ? a.effect.getComputedTiming().endTime : Infinity;
                    a.pause();
                    // animations of earlier states stay finished, endless ones follow the global clock
                    a.currentTime = born.get(a) === s.serial ? (isFinite(end) ? Math.min(ms, end) : ms) : isFinite(end) ? end : frozen.T;
                } catch (e) { /* detached */ }
            });
            v.scene.stop(); v.scene.frame(fx(s));
        },
        info() { return { toast: toast ? toast.scene.info() : null, overlay: overlay ? overlay.scene.info() : null, raf: !!raf, flovatar: fvUrl }; },
        destroy() { off(); stopLoop(); trap(false); [toast, overlay].forEach((v) => { if (v) { v.scene.destroy(); v.el.remove(); } }); if (live) { live.box.remove(); } },
    };
}
