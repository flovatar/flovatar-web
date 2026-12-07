/**
 * Sign → send → confirm for every browser-wallet transaction of the Solana host (docs/SOLANA-SITE.md §Sending).
 *
 * Why Phantom was slow (measured with the real extension, notes/phantom-slow-investigation.md in the KB): on devnet
 * Phantom talks to the PUBLIC devnet RPC (api.devnet.solana.com) from the user's browser. When that endpoint
 * rate-limits the user's IP (HTTP 429), two of Phantom's calls retry with back-off:
 *   - BEFORE the approval window opens: a simulateTransaction it runs to price its own priority fee — only when the
 *     transaction has no SetComputeUnitPrice instruction (~27 s of retries, then the window opens anyway);
 *   - in the window: getFeeForMessage for the "Network fee" line (Confirm stays disabled ~8 s).
 * So every transaction gets OUR compute-unit price (`ensurePriorityFee`): Phantom then skips its fee estimate, opens
 * at once and signs our bytes unchanged. On mainnet Phantom uses its own RPC; the price is still ours there.
 *
 *   1. build with a blockhash fetched IMMEDIATELY before the wallet is asked (commitment confirmed, its
 *      lastValidBlockHeight kept). A prebuilt single-signer transaction gets the fresh blockhash patched into its
 *      message, and a SetComputeUnitPrice instruction appended when it has none (unsigned bytes only).
 *   2. the wallet is asked ONCE. If it returns after the blockhash can no longer land (block height within
 *      `marginBlocks` of lastValidBlockHeight, or past it), nothing is sent: once that is provable (or the signature
 *      turned up — a wallet that broadcast it itself) the user gets one clear message: the wallet took longer than
 *      Solana allows, nothing was charged (TxExpiredError, `slow = true`). The page's own button starts over.
 *   3. broadcast through the page's relay with skipPreflight (the page simulated before asking the wallet) and keep
 *      re-broadcasting the SAME signed bytes every `rebroadcastMs` until it is confirmed, fails on chain, or the block
 *      height passes lastValidBlockHeight with no status → TxExpiredError ("expired, nothing was charged"). A signed
 *      transaction that was broadcast is never replaced by another one (no double execution).
 *
 * No web3.js here (the wallet bundle stays small). Everything is injected: tests/js/sol-send.test.mjs.
 *
 *   rpc          {call(method, params)} read RPC of the page (getLatestBlockhash, getBlockHeight, isBlockhashValid,
 *                getSignatureStatuses) — the site's proxies, never a public RPC
 *   broadcast    async (wire) => signature | void; throw with `refused = true` when the relay refused it (nothing sent)
 *   sign         async (unsignedWire, built) => signed wire bytes (or a web3.js transaction)
 *   build        async ({blockhash, lastValidBlockHeight}) => transaction | wire bytes   (or pass `tx`, prebuilt)
 *   check        async (signedWire, unsignedWire, built) => void  (throw to refuse sending what the wallet signed)
 *   priorityFee  micro-lamports per compute unit added when the transaction sets no price (0 = leave it alone)
 *   walletName   for the slow-wallet message ("Phantom took longer…")
 */
import {readCompactU16, firstSignature, wireOf, b58encode, b58decode} from './core.mjs';

export const EXPIRED_TEXT = 'The transaction expired before it landed on Solana. Nothing was charged: try again.';
export const SIGN_TEXT = 'Approve the transaction in your wallet\u2026';
export const SEND_TEXT = 'Sending to Solana\u2026';
export const CONFIRM_TEXT = 'Sent. Waiting for Solana to confirm\u2026';
/** micro-lamports per CU: 200k CU → 2,000 lamports (0.000002 SOL). Phantom's own devnet pick was 375,000. */
export const PRIORITY_FEE_MICROLAMPORTS = 10000;
export const COMPUTE_BUDGET_PROGRAM = 'ComputeBudget111111111111111111111111111111';
export const TX_MAX_BYTES = 1232;

/** One wallet request only: what the user reads when the wallet answered after the blockhash expired. */
export function slowWalletText(walletName) {
    const who = walletName && String(walletName).trim() ? String(walletName).trim() : 'Your wallet';
    return who + ' took longer than the network allows (a Solana transaction is only valid for under a minute), so it expired. Nothing was charged: try again.';
}

/** The transaction expired without landing: nothing was charged. `signature` = the signed (never landed) one. */
export class TxExpiredError extends Error {
    constructor(signature = null, message = EXPIRED_TEXT, {slow = false} = {}) {
        super(message);
        this.name = 'TxExpiredError';
        this.expired = true;
        this.charged = false;
        this.slow = slow;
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

function compactU16(n) {
    const out = [];
    let v = n;
    for (;;) {
        let b = v & 0x7f;
        v >>= 7;
        if (v) { b |= 0x80; }
        out.push(b);
        if (!v) { return out; }
    }
}

/**
 * Splits wire bytes into their parts (legacy or v0). Instructions keep their raw bytes; `lookups` = raw bytes of the
 * v0 address-table section (null for legacy).
 */
export function parseWire(wire) {
    const [nSig, l0] = readCompactU16(wire, 0);
    let o = l0 + nSig * 64;
    const msgStart = o;
    const v0 = !!(wire[o] & 0x80);
    if (v0) { if ((wire[o] & 0x7f) !== 0) { throw new Error('unsupported transaction version'); } o += 1; }
    const header = Array.from(wire.slice(o, o + 3));
    o += 3;
    const [nKeys, l1] = readCompactU16(wire, o);
    o += l1;
    const keys = [];
    for (let i = 0; i < nKeys; i++) { keys.push(wire.slice(o, o + 32)); o += 32; }
    const blockhash = wire.slice(o, o + 32);
    o += 32;
    const [nIx, l2] = readCompactU16(wire, o);
    o += l2;
    const ixs = [];
    for (let i = 0; i < nIx; i++) {
        const s = o;
        const program = wire[o]; o += 1;
        const [na, la] = readCompactU16(wire, o); o += la + na;
        const [nd, ld] = readCompactU16(wire, o);
        const data = wire.slice(o + ld, o + ld + nd);
        o += ld + nd;
        ixs.push({program, data, raw: wire.slice(s, o)});
    }
    if (o > wire.length) { throw new Error('truncated transaction'); }
    const lookups = v0 ? wire.slice(o) : null;
    return {nSig, signatures: wire.slice(l0, msgStart), v0, header, keys, blockhash, ixs, lookups};
}

/**
 * Unsigned wire bytes + a ComputeBudget SetComputeUnitPrice instruction (appended LAST, so no existing instruction
 * index moves) when the transaction sets no price. The ComputeBudget program key is appended to the read-only
 * non-signer keys when missing (existing account indexes unchanged). Returned unchanged when: signed, a price is
 * already set, `microLamports` is 0, the transaction uses address lookup tables, or the result would exceed 1232 bytes.
 */
export function ensurePriorityFee(wire, microLamports = PRIORITY_FEE_MICROLAMPORTS) {
    const price = BigInt(Math.max(0, Math.floor(Number(microLamports) || 0)));
    if (price === 0n || !isUnsigned(wire)) { return wire; }
    let t;
    try { t = parseWire(wire); } catch (e) { return wire; }
    if (t.lookups && !(t.lookups.length === 1 && t.lookups[0] === 0)) { return wire; } // lookup tables: leave it
    const cb = b58decode(COMPUTE_BUDGET_PROGRAM);
    let cbIndex = t.keys.findIndex((k) => k.length === 32 && k.every((b, i) => b === cb[i]));
    if (cbIndex >= 0 && t.ixs.some((ix) => ix.program === cbIndex && ix.data[0] === 3)) { return wire; } // price already set
    const keys = t.keys.slice();
    const header = t.header.slice();
    if (cbIndex < 0) {
        if (keys.length >= 256) { return wire; }
        keys.push(cb);
        header[2] += 1; // one more read-only non-signer (the last section of the key list)
        cbIndex = keys.length - 1;
    }
    const data = new Uint8Array(9);
    data[0] = 3;
    let p = price;
    for (let i = 1; i < 9; i++) { data[i] = Number(p & 0xffn); p >>= 8n; }
    const ix = Uint8Array.from([cbIndex, 0, data.length, ...data]);
    const parts = [
        ...compactU16(t.nSig), ...t.signatures,
        ...(t.v0 ? [0x80] : []), ...header,
        ...compactU16(keys.length), ...keys.flatMap((k) => Array.from(k)),
        ...t.blockhash,
        ...compactU16(t.ixs.length + 1), ...t.ixs.flatMap((x) => Array.from(x.raw)), ...ix,
        ...(t.v0 ? Array.from(t.lookups) : []),
    ];
    if (parts.length > TX_MAX_BYTES) { return wire; }
    return Uint8Array.from(parts);
}

/** Compute-unit price (micro-lamports) the wire bytes set, null when none. */
export function priorityFeeOf(wire) {
    const t = parseWire(wire);
    const cb = t.keys.findIndex((k) => b58encode(k) === COMPUTE_BUDGET_PROGRAM);
    const ix = cb < 0 ? null : t.ixs.find((x) => x.program === cb && x.data[0] === 3);
    if (!ix) { return null; }
    let v = 0n;
    for (let i = 8; i >= 1; i--) { v = (v << 8n) | BigInt(ix.data[i]); }
    return v;
}

// ------------------------------------------------------------------------------------------------ the flow

const defaultSleep = (ms) => new Promise((r) => setTimeout(r, ms));
const done = (s) => !!s && (s.confirmationStatus === 'confirmed' || s.confirmationStatus === 'finalized');

export async function signSendConfirm({
    rpc, broadcast, sign, build = null, tx = null, check = null, confirm = true, commitment = 'confirmed',
    priorityFee = PRIORITY_FEE_MICROLAMPORTS, walletName = '',
    marginBlocks = 10, rebroadcastMs = 2000, pollMs = 1000, maxWaitMs = 240000,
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

    let bh, built, unsigned;
    if (rebuildable) {
        bh = await latest();
        if (build) { built = await build(bh); unsigned = wireOf(built); } else { unsigned = withBlockhash(prebuilt, bh.blockhash); built = unsigned; }
        // our own compute-unit price: Phantom then skips its fee estimate (a simulation on the public devnet RPC)
        const priced = ensurePriorityFee(unsigned, priorityFee);
        if (priced !== unsigned) { unsigned = priced; if (!build) { built = unsigned; } }
    } else {
        built = tx; unsigned = prebuilt; bh = {blockhash: blockhashOf(prebuilt), lastValidBlockHeight: null};
    }
    say('sign', SIGN_TEXT);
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
        // too late to land: send nothing, wait until it is provably dead (or turned up: a wallet that broadcasts).
        // One wallet request only: asking again would only repeat the same wait (owner's decision).
        say('expired', 'The transaction expired while your wallet was open\u2026');
        const s = await settle(sig, bh);
        if (s && s.err) { throw chainFail(s, sig); }
        if (s) { onSigned(sig); onSent(sig); return confirm ? land(signed, sig, bh, false) : {signature: sig, status: s}; }
        throw new TxExpiredError(sig, slowWalletText(walletName), {slow: true});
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
