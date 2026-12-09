/* Site v2 transaction loader ("The Transtator"): the state machine. No DOM in here (tests/js/tx-loader.test.mjs).
 *
 * States: idle → sign → pending (1) → finalized (2) → executed (3) → sealed (4) | error.
 * A step is only reached when the chain really reported that status: no fake progress, no percentages.
 * The loader is a compact toast by default; `expanded` is the full overlay the visitor opens by clicking the toast.
 * Full screen only when needed (Luca, 3 Dec 2026): while a wallet / passkey prompt is open the overlay covers the page
 * (`auto`, no second click can start a second request); it minimizes by itself as soon as the transaction is sent.
 * Minimizing is locked during the prompt until the "no popup?" hint shows (s.long). Nothing is remembered between
 * transactions (Luca: "don't remember the previous state").
 */
export const WAIT = ['pending', 'finalized', 'executed'];
export const BY_NUM = ['sign', 'pending', 'finalized', 'executed', 'sealed'];
export const REACHED = { idle: 0, sign: 0, pending: 1, finalized: 2, executed: 3, sealed: 4 };
export const KINDS = ['wallet', 'passkey', 'work'];
export const CFG = {
    longSign: 25000,     // wallet prompt still open: show the "no popup?" hint
    longWait: 20000,     // after submission: lore lines start rotating
    lore: 5200,          // one lore line every …
    successMs: 4000,     // sealed: celebrate, then close
    dupMs: 8000,         // late duplicates of a finished transaction are ignored for …
    otherMs: 3000,       // a `loading-completed` right after an older transaction sealed belongs to that one
    otherTtl: 120000,    // an older transaction nobody reported on again is forgotten after …
};

const clip = (s, n) => { s = String(s == null ? '' : s).trim(); return s.length > n ? s.slice(0, n - 1).trimEnd() + '…' : s; };

/** Whatever the site throws at `transaction-error` (string, Error, FCL status object) as plain text. */
export function errorText(m) {
    if (m == null || m === false) { return ''; }
    if (typeof m === 'string') { return m.trim(); }
    if (typeof m === 'object') {
        const s = m.errorMessage || m.errorMsg || m.message || (m.response && m.response.data && (m.response.data.error || m.response.data.message));
        if (s) { return String(s).trim(); }
        try { const t = String(m); return t === '[object Object]' ? '' : t.trim(); } catch (e) { return ''; }
    }
    return String(m).trim();
}

/** The visitor said no in the wallet / passkey prompt (only meaningful before the transaction was submitted). */
export function isDeclined(text) {
    return /declin|reject|cancel|denied by (the )?user|user (closed|denied|aborted)|externally halted|nothing was signed|not allowed/i.test(String(text || ''));
}

/** A short line a person can read, or '' when the text is a raw chain error (those go to "Technical details"). */
export function friendly(text) {
    const s = String(text || '').trim();
    if (!s) { return ''; }
    const m = /(?:assertion failed|panic|pre-condition failed|post-condition failed): ([^\n]+)/i.exec(s);
    if (m) { return clip(m[1].replace(/^["'\s]+|["'\s]+$/g, ''), 150); }
    if (s.length <= 170 && !/error code|cadence|\[error|-->|execution failed|0x[0-9a-f]{16}\b.*\b(error|failed)/i.test(s)) { return s; }
    return '';
}

export function explorer(id, net) {
    return 'https://' + (net === 'testnet' ? 'testnet.' : '') + 'flowscan.io/tx/' + encodeURIComponent(id);
}
export function shortId(id) {
    id = String(id || '');
    return id.length > 12 ? id.slice(0, 6) + '…' + id.slice(-4) : id;
}

export function createController(opt = {}) {
    const cfg = Object.assign({}, CFG, opt.cfg || {});
    const T = opt.timers || {
        setTimeout: (f, ms) => setTimeout(f, ms), clearTimeout: (i) => clearTimeout(i),
        setInterval: (f, ms) => setInterval(f, ms), clearInterval: (i) => clearInterval(i),
    };
    const now = opt.now || (() => Date.now());
    const subs = new Set();
    const timers = {};
    const others = new Map();          // older transactions still in flight (id → seen at): never shown, never mixed up
    let serial = 0, run = 0, retryFn = null, subAt = 0, otherDoneAt = -1e12, finishedAt = -1e12, doneTx = '';

    const s = {
        state: 'idle', prev: 'idle', kind: 'wallet', label: '', txId: '', net: opt.net === 'testnet' ? 'testnet' : 'mainnet',
        message: '', declined: false, notice: false, origin: 'idle', note: '', long: false, lore: 0, reached: 0,
        expanded: false, auto: false, locked: false, unlocked: false, dismissed: false, hasRetry: false, flovatar: null, serial: 0, run: 0, enteredAt: 0, openedAt: 0,
    };

    const stop = (k) => { if (timers[k] != null) { (k === 'lore' ? T.clearInterval : T.clearTimeout)(timers[k]); timers[k] = null; } };
    // the prompt overlay: covers the page while the visitor has to approve (wallet / passkey), never for plain work
    const lockNow = () => s.state === 'sign' && s.auto && !s.long && !s.unlocked;
    const emit = () => { s.locked = lockNow(); const snap = Object.assign({}, s); subs.forEach((f) => { try { f(snap); } catch (e) { /* a view must never break a transaction */ } }); };

    function setLong() {
        timers.long = null;
        s.long = true; s.lore = 0;
        if (WAIT.includes(s.state)) { stop('lore'); timers.lore = T.setInterval(() => { s.lore++; emit(); }, cfg.lore); }
        emit();
    }

    function enter(state, patch) {
        const was = s.state;
        const keepLong = s.long && WAIT.includes(was) && WAIT.includes(state);
        stop('long'); stop('auto'); stop('unlock');
        if (!keepLong) { stop('lore'); s.long = false; s.lore = 0; }
        s.prev = was; s.state = state; s.serial = ++serial; s.enteredAt = now();
        if (state !== 'error') { s.reached = REACHED[state]; s.message = ''; s.declined = false; s.notice = false; s.origin = state; }
        Object.assign(s, patch || {});
        if (state !== 'sign' && s.auto) { s.auto = false; s.expanded = false; }      // sent / failed / closed: back to the toast
        if (was === 'idle' && state !== 'idle') { s.openedAt = s.enteredAt; }
        if (state === 'sign' && s.kind === 'wallet') { timers.long = T.setTimeout(setLong, cfg.longSign); }
        s.unlocked = false;
        if (state === 'sign' && s.auto) { timers.unlock = T.setTimeout(() => { timers.unlock = null; s.unlocked = true; emit(); }, cfg.longSign); }
        if (WAIT.includes(state) && !keepLong) {
            if (!subAt) { subAt = now(); }
            timers.long = T.setTimeout(setLong, Math.max(0, cfg.longWait - (now() - subAt)));
        }
        if (state === 'sealed') { timers.auto = T.setTimeout(() => api.close(), cfg.successMs); }
        emit();
    }

    /** A new transaction takes the screen (start(), or a status for a transaction nobody announced). */
    function begin(state, patch) {
        if (WAIT.includes(s.state) && s.txId) { others.set(s.txId, now()); }
        subAt = 0;
        enter(state, Object.assign({
            kind: 'wallet', label: '', txId: '', note: '', flovatar: null, expanded: false, auto: false, dismissed: false,
            hasRetry: !!retryFn, run: ++run, openedAt: now(),
        }, patch, state === 'sign' && (!patch || patch.kind !== 'work') ? { expanded: true, auto: true } : {}));
    }

    function prune() {
        const t = now();
        others.forEach((at, id) => { if (t - at > cfg.otherTtl) { others.delete(id); } });
    }

    const api = {
        /** A wait begins. kind: 'wallet' (approve in the wallet) | 'passkey' (sponsored, no popup) | 'work' (nothing to sign). */
        start(o = {}) {
            retryFn = typeof o.retry === 'function' ? o.retry : null;
            begin('sign', { kind: KINDS.includes(o.kind) ? o.kind : 'wallet', label: clip(o.label, 60), flovatar: o.flovatar || null });
        },

        /**
         * A real Flow status for a transaction: 1 pending · 2 finalized · 3 executed · 4 sealed · 5 expired (FCL numbers).
         * Also takes the FCL status object itself: a sealed transaction that carries an error is a failure, not "Sealed".
         * Never steps backwards; late duplicates of a finished transaction are ignored.
         */
        status(n, txId) {
            let err = '';
            if (n && typeof n === 'object') {
                err = errorText({ errorMessage: n.errorMessage, errorMsg: n.errorMsg }) || (Number(n.statusCode) ? 'The transaction failed (status code ' + Number(n.statusCode) + ').' : '');
                n = n.status;
            }
            n = Number(n) | 0;
            const id = txId ? String(txId) : '';
            if (id && others.has(id)) { if (n >= 4) { others.delete(id); otherDoneAt = now(); } return; }
            if (id && id === doneTx) { return; }
            const terminal = s.state === 'sealed' || s.state === 'error';
            let fresh = s.state === 'idle';
            if (terminal) { if (!id) { return; } fresh = true; }
            if (WAIT.includes(s.state) && id && s.txId && id !== s.txId) { fresh = true; }
            if (fresh) {
                if (n >= 4 && !err && n !== 5) { doneTx = id || doneTx; return; }        // sealed clean before anyone showed it: nothing to tell
                retryFn = null;
                begin(BY_NUM[Math.max(1, Math.min(3, n))], { txId: id });
            } else if (id && !s.txId) { s.txId = id; }
            if (n === 5) { return api.error('The transaction expired before it was sealed.'); }
            if (n >= 4) { return err ? api.error(err) : api.success(); }
            if (fresh) { return; }
            const target = BY_NUM[Math.max(1, Math.min(3, n))];
            if (BY_NUM.indexOf(target) > BY_NUM.indexOf(s.state)) { enter(target); } else { emit(); }
        },

        /** `waiting-seal`: the transaction left the wallet (the id may not be known yet). */
        submitted(txId) {
            if (s.state === 'sealed' || s.state === 'error') { return; }
            if (s.state === 'idle' && now() - finishedAt < cfg.dupMs) { return; }
            api.status(1, txId);
        },

        /** The id became known later (`executing-transaction`). */
        setTx(txId) {
            if (!txId || s.txId || !(s.state === 'sign' || WAIT.includes(s.state))) { return; }
            const id = String(txId);
            if (id === doneTx || others.has(id)) { return; }
            s.txId = id; emit();
        },

        /** Sealed and checked: short celebration, then the loader closes by itself. */
        success(msg) {
            if (s.state === 'sealed') { if (msg) { s.note = clip(msg, 120); emit(); } return; }
            if (s.txId) { doneTx = s.txId; }
            finishedAt = now();
            enter('sealed', { note: clip(msg, 120) });
        },

        /** Failed. Stays on screen until closed. opt.retry: show "Try again"; opt.declined: force / forbid the soft copy. */
        error(msg, o = {}) {
            const text = errorText(msg);
            const first = s.state !== 'error';
            const origin = first ? s.state : s.origin;
            if (typeof o.retry === 'function') { retryFn = o.retry; }
            // a "no" can only happen before the transaction was submitted; once declined, a second report doesn't turn it red
            const declined = o.declined != null ? !!o.declined : (origin === 'sign' && (isDeclined(text) || (!first && s.declined)));
            const patch = {
                declined, origin, notice: !declined && (origin === 'idle' || origin === 'sealed'), hasRetry: !!retryFn, dismissed: false,
            };
            if (text || first) { patch.message = clip(text, 4000); }
            if (s.txId) { doneTx = s.txId; }
            finishedAt = now();
            if (!first) { Object.assign(s, patch); emit(); return; }       // the same failure reported twice (shared helper + the page): one entry
            enter('error', patch);
        },

        declined() { api.error('', { declined: true }); },

        /** `loading-completed`: sealed and checked by the page; a start without a transaction just closes. */
        completed() {
            prune();
            if (others.size || now() - otherDoneAt < cfg.otherMs) { otherDoneAt = -1e12; return; }
            if (s.state === 'sign') { api.close(); } else if (WAIT.includes(s.state)) { api.success(); }
        },

        /** Close quietly (no celebration). */
        done() { api.close(); },
        close() {
            if (s.state === 'idle') { return; }
            if (s.txId) { doneTx = s.txId; }
            if (WAIT.includes(s.state)) { finishedAt = now(); }
            retryFn = null;
            enter('idle', { expanded: false, dismissed: false, hasRetry: false, txId: '', label: '', note: '', flovatar: null });
        },

        retry() { const f = retryFn; api.close(); if (f) { try { f(); } catch (e) { /* the page's own handler */ } } },

        /** Toast → full overlay, for this transaction only (the visitor chose it: it stays open after the prompt). */
        expand() { if (s.state === 'idle' || (s.expanded && !s.auto)) { return; } s.expanded = true; s.auto = false; s.dismissed = false; emit(); },
        /** Overlay → toast. Locked while the prompt overlay guards the page (opt.force: the page itself needs the screen). */
        minimize(o = {}) { if (s.state === 'idle' || !s.expanded || (lockNow() && !o.force)) { return; } s.expanded = false; s.auto = false; emit(); },
        /** The visitor hid the toast while waiting: the transaction goes on, only a failure brings it back. */
        dismiss() { if (s.state === 'idle') { return; } if (s.state === 'sealed' || s.state === 'error') { return api.close(); } s.dismissed = true; s.expanded = false; emit(); },

        subscribe(f) { subs.add(f); return () => subs.delete(f); },
        snapshot() { return Object.assign({}, s); },
        cfg,
        get state() { return s.state; },
        get kind() { return s.kind; },
        get expanded() { return s.expanded; },
        get txId() { return s.txId; },
        destroy() { Object.keys(timers).forEach(stop); subs.clear(); },
    };
    return api;
}
