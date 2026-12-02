/**
 * FCL for the transaction files (resources/js/flow/*.tx.js): everything is @onflow/fcl, except mutate().
 *
 * mutate() = fcl.mutate() unchanged for wallet users (Flow Wallet, Dapper). When a passkey session is active
 * (testnet passkey sign-in, resources/js/passkey.js sets window.extSession) the same options go to
 * window.extMutate(): the server looks the Cadence up by its SHA-256 in an allowlist of these very files, builds the
 * transaction with the passkey account as proposer + authorizer and the sponsor as payer, the passkey signs (FLIP-264)
 * and the transaction id comes back — so callers keep using fcl.tx(txId) as before.
 * Without the passkey feature window.extSession is never set and this is exactly fcl.mutate.
 *
 * Site v2 (SITE_V2_MODE): when the transaction loader is on the page (window.txLoader, resources/js/tx-loader) every
 * transaction sent from here also reports to it: the prompt (wallet / passkey), then the real Flow statuses, read-only.
 * Without window.txLoader (v1, every page with the flag off) nothing below runs.
 */
import * as fcl from "@onflow/fcl"

export * from "@onflow/fcl"

function send(opts) {
    if (window.extSession && window.extSession.active && typeof window.extMutate === 'function') {
        return window.extMutate(opts);
    }
    return fcl.mutate(opts);
}

/** Follow one transaction for the v2 loader: status 1..4 as the chain reports them (a sealed error is a failure). */
export function txLoaderFollow(txId) {
    const loader = window.txLoader;
    if (!loader || !txId) { return; }
    try {
        loader.status(1, txId);
        let off = null;
        let ended = false;
        const stop = () => { ended = true; if (typeof off === 'function') { off(); off = null; } };
        off = fcl.tx(txId).subscribe((transaction) => {
            if (ended || !transaction) { return; }
            try { loader.status(transaction, txId); } catch (e) { /* the loader never breaks a transaction */ }
            if (transaction.status >= 4) { stop(); }
        }, () => { stop(); });
        if (ended) { stop(); }
    } catch (e) { /* read-only extra: ignore */ }
}

export async function mutate(opts) {
    const loader = window.txLoader;
    if (!loader) {
        return send(opts);
    }
    const passkey = !!(window.extSession && window.extSession.active && typeof window.extMutate === 'function');
    try {
        // the page may already have announced the wait (loading-start); a plain "preparing" becomes the real prompt
        if (loader.state !== 'sign' || loader.kind === 'work') { loader.start({kind: passkey ? 'passkey' : 'wallet'}); }
    } catch (e) { /* never block the transaction */ }
    let txId;
    try {
        txId = await send(opts);
    } catch (error) {
        try { loader.error(error); } catch (e) { /* keep the original error */ }
        throw error;
    }
    txLoaderFollow(txId);
    return txId;
}
