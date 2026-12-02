/* Site v2 transaction loader: adapter for the window events the site already fires (layouts/guest.blade.php,
 * resources/js/actions.js and the feature bundles), so every existing flow gets the loader without edits.
 *
 *   loading-start         → start (detail may carry kind / label / retry / flovatar; passkey session → kind 'passkey')
 *   waiting-seal          → submitted (detail may carry txId)
 *   executing-transaction → tx id for the chip
 *   tx-status             → a real status {status, txId}
 *   loading-completed     → success; a start that never submitted a transaction closes quietly
 *   transaction-error     → error (wallet rejection = "declined": soft copy)
 *   passkey-confirm       → the page needs a tap ("Continue with passkey"): the full overlay steps aside
 */
export function listen(ctl, target, env = {}) {
    const on = (name, f) => target.addEventListener(name, (e) => { try { f((e && e.detail) || {}); } catch (err) { /* never break the page */ } });
    const kind = (d) => d.kind || (env.isPasskey && env.isPasskey() ? 'passkey' : 'wallet');
    on('loading-start', (d) => ctl.start({ kind: kind(d), label: d.label, retry: d.retry, flovatar: d.flovatar }));
    on('waiting-seal', (d) => ctl.submitted(d.txId));
    on('executing-transaction', (d) => ctl.setTx(d.txId));
    on('tx-status', (d) => ctl.status(d.status, d.txId));
    on('loading-completed', () => ctl.completed());
    on('transaction-error', (d) => ctl.error(d.message));
    on('passkey-confirm', () => ctl.minimize({ keep: false }));
}

/** window.txLoader: the small public API for the bundles (everything else stays internal). */
export function publicApi(ctl) {
    return {
        start: (o) => ctl.start(o || {}),
        status: (n, txId) => ctl.status(n, txId),
        success: (msg) => ctl.success(msg),
        error: (msg, o) => ctl.error(msg, o || {}),
        declined: () => ctl.declined(),
        done: () => ctl.done(),
        expand: () => ctl.expand(),
        minimize: () => ctl.minimize(),
        get state() { return ctl.state; },
        get kind() { return ctl.kind; },
        get expanded() { return ctl.expanded; },
    };
}
