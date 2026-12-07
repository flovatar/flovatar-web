/**
 * Sign → send → confirm for every browser-wallet transaction of the Solana host (docs/SOLANA-SITE.md §Sending), robust
 * to SLOW wallets. Phantom can take a minute or more to SHOW a transaction (its own simulation + guard building); a
 * blockhash fetched before that is then close to (or past) its expiry when the user approves, and the send failed with
 * "Blockhash not found" (preflight) or the transaction never landed ("not confirmed in time").
 *
 *   1. build with a blockhash fetched IMMEDIATELY before the wallet is asked (commitment confirmed, its
 *      lastValidBlockHeight kept). A prebuilt single-signer transaction gets the fresh blockhash patched into its
 *      message (nothing else changes; it is unsigned, so nothing is invalidated).
 *   2. the wallet signs. If the blockhash can no longer land (block height within `marginBlocks` of
 *      lastValidBlockHeight, or past it), nothing is sent: once the old one is PROVABLY expired (block height past
 *      lastValidBlockHeight and no status for its signature) the transaction is rebuilt with a fresh blockhash and the
 *      wallet is asked again ("Your wallet took a while…"), at most `maxReasks` times.
 *   3. broadcast through the page's relay with skipPreflight (the page simulated before asking the wallet) and keep
 *      re-broadcasting the SAME signed bytes every `rebroadcastMs` until it is confirmed, fails on chain, or the block
 *      height passes lastValidBlockHeight with no status → TxExpiredError ("expired, nothing was charged"). A signed
 *      transaction that was broadcast is never replaced by another one (no double execution).
 *
 * No web3.js here (the wallet bundle stays small). Everything is injected: tests/js/sol-send.test.mjs.
 *
 *   rpc        {call(method, params)} read RPC of the page (getLatestBlockhash, getBlockHeight, isBlockhashValid,
 *              getSignatureStatuses) — the site's proxies, never a public RPC
 *   broadcast  async (wire) => signature | void; throw with `refused = true` when the relay refused it (nothing sent)
 *   sign       async (unsignedWire, built) => signed wire bytes (or a web3.js transaction)
 *   build      async ({blockhash, lastValidBlockHeight}) => transaction | wire bytes   (or pass `tx`, prebuilt)
 *   check      async (signedWire, unsignedWire, built) => void  (throw to refuse sending what the wallet signed)
 */
import {readCompactU16, firstSignature, wireOf, b58encode, b58decode} from './core.mjs';

export const REASK_TEXT = 'Your wallet took a while and the transaction expired \u2014 please approve again.';
export const EXPIRED_TEXT = 'The transaction expired before it landed on Solana. Nothing was charged: try again.';
export const SIGN_TEXT = 'Approve the transaction in your wallet\u2026';
export const SEND_TEXT = 'Sending to Solana\u2026';
export const CONFIRM_TEXT = 'Sent. Waiting for Solana to confirm\u2026';

/** The transaction expired without landing: nothing was charged. `signature` = the last signed (never landed) one. */
export class TxExpiredError extends Error {
    constructor(signature = null, message = EXPIRED_TEXT) {
        super(message);
        this.name = 'TxExpiredError';
        this.expired = true;
        this.charged = false;
        this.signature = signature;
    }
}

// ------------------------------------------------------------------------------------------------ wire helpers

/** Byte offset of the recent blockhash inside serialized wire bytes (legacy or v0). */
export function blockhashOffset(wire) {
    const [n, l1] = readCompactU16(wire, 0);
    let o = l1 + n * 64;
    if (o >= wire.length) { throw new Error('truncated transaction'); }
    if (wire[o] & 0x80) { o += 1; } // v0 prefix
    o += 3; // header
    const [keys, l2] = readCompactU16(wire, o);
    o += l2 + keys * 32;
    if (o + 32 > wire.length) { throw new Error('truncated transaction'); }
    return o;
}

export const blockhashOf = (wire) => { const o = blockhashOffset(wire); return b58encode(wire.slice(o, o + 32)); };

/** Every signature slot still empty (nobody signed yet: the blockhash may change). */
export function isUnsigned(wire) {
    const [n, l] = readCompactU16(wire, 0);
    for (let i = l; i < l + n * 64; i++) { if (wire[i] !== 0) { return false; } }
    return true;
}

/** Copy of UNSIGNED wire bytes with another recent blockhash (refuses signed bytes: their signatures would break). */
export function withBlockhash(wire, blockhash) {
    if (!isUnsigned(wire)) { throw new Error('cannot change the blockhash of a signed transaction'); }
    const bh = b58decode(blockhash);
    if (bh.length !== 32) { throw new Error('bad blockhash'); }
    const out = Uint8Array.from(wire);
    out.set(bh, blockhashOffset(out));
    return out;
}

// ------------------------------------------------------------------------------------------------ the flow

const defaultSleep = (ms) => new Promise((r) => setTimeout(r, ms));
const done = (s) => !!s && (s.confirmationStatus === 'confirmed' || s.confirmationStatus === 'finalized');

export async function signSendConfirm({
    rpc, broadcast, sign, build = null, tx = null, check = null, confirm = true, commitment = 'confirmed',
    maxReasks = 2, marginBlocks = 10, rebroadcastMs = 2000, pollMs = 1000, maxWaitMs = 240000,
    onStatus = () => {}, onSigned = () => {}, onSent = () => {}, sleep = defaultSleep, now = () => Date.now(),
} = {}) {
    if (!rpc || typeof rpc.call !== 'function' || typeof broadcast !== 'function' || typeof sign !== 'function') { throw new Error('signSendConfirm: rpc, broadcast and sign are required'); }
    if (!build && !tx) { throw new Error('signSendConfirm: nothing to sign'); }
    const prebuilt = build ? null : wireOf(tx);
    const rebuildable = !!build || isUnsigned(prebuilt);
    const say = (stage, text) => { try { onStatus(stage, text); } catch (e) { /* UI */ } };

    const latest = async () => {
        const r = await rpc.call('getLatestBlockhash', [{commitment}]);
        const v = (r && r.value) || r;
        if (!v || !v.blockhash) { throw new Error('Solana did not return a blockhash. Try again.'); }
        return {blockhash: v.blockhash, lastValidBlockHeight: Number.isFinite(Number(v.lastValidBlockHeight)) ? Number(v.lastValidBlockHeight) : null};
    };
    const height = async () => Number(await rpc.call('getBlockHeight', [{commitment}]));
    const statusOf = async (sig, history = false) => {
        const r = await rpc.call('getSignatureStatuses', [[sig], {searchTransactionHistory: history}]);
        return (r && r.value && r.value[0]) || null;
    };
    /** blocks left before the blockhash expires (Infinity when unknown but still valid, -1 when expired) */
    const blocksLeft = async (bh) => {
        if (bh.lastValidBlockHeight !== null) { return bh.lastValidBlockHeight - await height(); }
        const r = await rpc.call('isBlockhashValid', [bh.blockhash, {commitment}]);
        const ok = r && typeof r === 'object' && 'value' in r ? r.value : r;
        return ok ? Infinity : -1;
    };
    const chainFail = (s, sig) => { const e = new Error('The transaction failed on chain: ' + JSON.stringify(s.err)); e.chainError = s.err; e.signature = sig; return e; };

    /** Waits (polling, nothing sent) until `bh` is provably expired; returns the signature's status if it landed. */
    async function settle(sig, bh) {
        const t0 = now();
        for (;;) {
            let left = 0;
            try { left = await blocksLeft(bh); } catch (e) { left = 0; }
            if (left < 0) {
                try { return await statusOf(sig, true); } catch (e) { /* unknown: keep waiting */ }
            }
            if (now() - t0 > maxWaitMs) { const e = new Error('Solana did not answer in time. Check your wallet activity before trying again.'); e.signature = sig; e.unknown = true; throw e; }
            await sleep(pollMs);
        }
    }

    /** Polls until confirmed; re-broadcasts the same bytes until then or until the blockhash expired. */
    async function land(signed, sig, bh, sent) {
        say('confirm', CONFIRM_TEXT);
        const t0 = now();
        let last = now();
        for (;;) {
            await sleep(pollMs);
            let s = null;
            try { s = await statusOf(sig); } catch (e) { s = null; }
            if (s && s.err) { throw chainFail(s, sig); }
            if (done(s)) { return {signature: sig, status: s}; }
            if (!s) {
                let left = 1;
                try { left = await blocksLeft(bh); } catch (e) { left = 1; }
                if (left < 0) {
                    let f = null;
                    try { f = await statusOf(sig, true); } catch (e) { f = undefined; }
                    if (f && f.err) { throw chainFail(f, sig); }
                    if (done(f)) { return {signature: sig, status: f}; }
                    if (f === null) { throw new TxExpiredError(sig); }
                }
                if (sent && now() - last >= rebroadcastMs) {
                    last = now();
                    try { await broadcast(signed); } catch (e) { /* the first send was accepted: a re-broadcast error changes nothing */ }
                }
            }
            if (now() - t0 > maxWaitMs) {
                const e = new Error('Solana did not confirm the transaction in time. It may still land: check the explorer, then reload.');
                e.signature = sig; e.unknown = true;
                throw e;
            }
        }
    }

    for (let ask = 0; ; ask++) {
        let bh, built, unsigned;
        if (rebuildable) {
            bh = await latest();
            if (build) { built = await build(bh); unsigned = wireOf(built); } else { unsigned = withBlockhash(prebuilt, bh.blockhash); built = unsigned; }
        } else {
            built = tx; unsigned = prebuilt; bh = {blockhash: blockhashOf(prebuilt), lastValidBlockHeight: null};
        }
        say(ask ? 'resign' : 'sign', ask ? REASK_TEXT : SIGN_TEXT);
        const signed = wireOf(await sign(unsigned, built));
        if (check) { await check(signed, unsigned, built); }
        const sig = firstSignature(signed);
        if (!sig) { throw new Error('The wallet did not sign the transaction.'); }
        // the wallet may have used another blockhash: judge expiry on what it signed
        const signedBh = blockhashOf(signed);
        if (signedBh !== bh.blockhash) { bh = {blockhash: signedBh, lastValidBlockHeight: null}; }
        let left = 0;
        try { left = await blocksLeft(bh); } catch (e) { left = Infinity; } // can't tell: try to send (the loop judges)
        if (left <= marginBlocks) {
            // too late to land: send nothing, wait until it is provably dead (or turned up: a wallet that broadcasts)
            say('expired', 'The transaction expired while your wallet was open\u2026');
            const s = await settle(sig, bh);
            if (s && s.err) { throw chainFail(s, sig); }
            if (s) { onSigned(sig); onSent(sig); return confirm ? land(signed, sig, bh, false) : {signature: sig, status: s}; }
            if (rebuildable && ask < maxReasks) { continue; }
            throw new TxExpiredError(sig, rebuildable ? 'Your wallet took too long and the transaction expired each time. Nothing was charged: try again.' : EXPIRED_TEXT);
        }
        onSigned(sig);
        say('send', SEND_TEXT);
        let reported = null;
        try {
            reported = await broadcast(signed);
        } catch (e) {
            if (e && e.refused) { throw e; }
            // lost answer: the status polling below tells whether it went out (and re-broadcasts it meanwhile)
        }
        if (reported && reported !== sig) { const e = new Error('The network reported another signature.'); e.signature = sig; throw e; }
        onSent(sig);
        if (!confirm) { return {signature: sig, status: null}; }
        return land(signed, sig, bh, true);
    }
}

// ------------------------------------------------------------------------------------------------ relays

/**
 * {call, broadcast} for a page API that has `rpc(method, params) -> result` and `send(base64) -> {signature}` (the
 * islands /islands/api and market /market/api clients). Their 4xx = refused by the server (nothing sent).
 */
export function relayFromApi(api, toB64) {
    return {
        call: (method, params) => api.rpc(method, params),
        async broadcast(wire) {
            try {
                const out = await api.send(toB64(wire));
                return out && out.signature;
            } catch (e) {
                const st = Number(e && e.status) || 0;
                if (st >= 400 && st < 500 && st !== 408 && st !== 429) { e.refused = true; }
                throw e;
            }
        },
    };
}

/** {call, broadcast} over a web3.js Connection (the FUB studio's chain through POST /sol/rpc). */
export function relayFromConnection(conn, {maxRetries = 5} = {}) {
    return {
        async call(method, params) {
            const cfg = (params && params[params.length - 1]) || {};
            switch (method) {
                case 'getLatestBlockhash': return {value: await conn.getLatestBlockhash(cfg.commitment || 'confirmed')};
                case 'getBlockHeight': return conn.getBlockHeight(cfg.commitment || 'confirmed');
                case 'isBlockhashValid': return conn.isBlockhashValid(params[0], {commitment: cfg.commitment || 'confirmed'});
                case 'getSignatureStatuses': return conn.getSignatureStatuses(params[0], params[1] || {});
                default: throw new Error('unsupported ' + method);
            }
        },
        async broadcast(wire) {
            try {
                return await conn.sendRawTransaction(wire, {skipPreflight: true, maxRetries});
            } catch (e) {
                // the proxy's own refusals (JSON-RPC -32601/-32602: method/programs/signatures) mean nothing was sent
                if (/refused|not allowed|-3260[12]/i.test(String(e && e.message))) { e.refused = true; }
                throw e;
            }
        },
    };
}
