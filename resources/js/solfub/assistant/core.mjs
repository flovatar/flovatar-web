// Desiglicious assistant on the Solana FUB studio (docs/SOLFUB-ASSISTANT.md): pure checks + byte builders shared by
// the browser adapter (./session.mjs) and the Node tests (tests/js/solfub-assistant.test.mjs). No secrets, no keys:
// the studio's existing wallet (../wallet.mjs) signs; this file only builds bytes and refuses anything off-contract.
// Contract: ~/work/desiglicious SOLANA-DEVNET.md §2 + SOLANA-BROWSER.md §2 (SIWS, refill intent, refill_tank, credit).
import {PublicKey, TransactionInstruction, VersionedMessage} from '@solana/web3.js';
import {Buffer} from 'buffer';
import * as C from '../client.mjs';
import {PRIORITY_FEE_MICROLAMPORTS} from '../../sol-wallet/send.mjs';

/**
 * The devnet constants this panel accepts. The FUB program and its ĐUST mint are NOT constants: the server pins them
 * per deployment (SolFubAssistant::bootstrap() program/dustMint, devnet only) — see pinned(). Every value the
 * Desiglicious API or a refill plan names must equal the pinned ones, and the program's on-chain FubConfig must hold
 * the pinned mint.
 */
export const DEVNET = Object.freeze({
    cluster: 'devnet',
    genesis: C.DEVNET_GENESIS,
    tokenProgram: 'TokenzQdBNbLqP5VEhdkAS6EPFLC1PHnBqCXEpPxuEb',
    decimals: 8,
    minDust: 100,
    maxDust: 10000000,
});

export const SIWS_TTL_MINUTES = 10;
export const GRANT_PATTERN = /^sfg1_[A-Za-z0-9_-]{43}$/;
export const REF_PATTERN = /^dg-[a-z0-9]{24}$/;
const B58 = /^[1-9A-HJ-NP-Za-km-z]{32,44}$/;

const check = (name, ok, detail = '') => ({name, ok: Boolean(ok), detail: String(detail)});
export const allPass = (checks) => Array.isArray(checks) && checks.length > 0 && checks.every((c) => c.ok);
export const failed = (checks) => checks.filter((c) => !c.ok).map((c) => c.name);

/** Canonical base58 32-byte key (no case folding). */
export function isAddress(s) {
    if (typeof s !== 'string' || !B58.test(s)) { return false; }
    try { return new PublicKey(s).toBase58() === s; } catch (e) { return false; }
}

const isLoopback = (host) => host === '127.0.0.1' || host === 'localhost' || host === '[::1]';

/**
 * The deployment pinned by the server boot: {cluster, program, config (= program's fub_config PDA), mint, tokenProgram,
 * decimals}, or null unless boot.cluster is devnet and program/dustMint are canonical addresses.
 */
export function pinned(boot) {
    if (!boot || boot.cluster !== 'devnet' || !isAddress(boot.program) || !isAddress(boot.dustMint)) { return null; }
    return Object.freeze({cluster: 'devnet', program: boot.program, config: C.configPda(boot.program).toBase58(), mint: boot.dustMint,
        tokenProgram: DEVNET.tokenProgram, decimals: DEVNET.decimals});
}

/**
 * The approved Desiglicious API base from the server boot (config SOLFUB_DESIGLICIOUS_API_URL). https only, except a
 * loopback http URL when the server says this is a local/testing build. No credentials, query or fragment.
 * @returns {{ok: boolean, base?: string, origin?: string, reason?: string}}
 */
export function approvedApi(boot) {
    let u;
    try { u = new URL(String(boot && boot.apiBase)); } catch (e) { return {ok: false, reason: 'no Desiglicious API URL'}; }
    if (u.username || u.password || u.search || u.hash) { return {ok: false, reason: 'the API URL must not carry credentials, a query or a fragment'}; }
    const httpsOk = u.protocol === 'https:';
    const loopOk = u.protocol === 'http:' && boot.allowLoopback === true && isLoopback(u.hostname);
    if (!httpsOk && !loopOk) { return {ok: false, reason: 'the API URL must be https'}; }
    if (boot.apiOrigin !== u.origin) { return {ok: false, reason: 'API origin mismatch'}; }
    return {ok: true, base: u.origin + u.pathname.replace(/\/+$/, ''), origin: u.origin};
}

/** Everything that must hold before the panel does anything: devnet site, the pinned program/mint, this host, approved API. */
export function checkBoot(boot, page) {
    const api = approvedApi(boot || {});
    const pin = pinned(boot);
    return [
        check('studio cluster is devnet', boot && boot.cluster === 'devnet' && page.cluster === 'devnet', String(page.cluster)),
        check('studio program is the pinned devnet FUB program', pin !== null && page.programId === pin.program, String(page.programId) + ' vs ' + String(boot && boot.program)),
        check('ĐUST mint is pinned', boot && isAddress(boot.dustMint), String(boot && boot.dustMint)),
        check('page is the Solana FUB host', boot && typeof boot.siteHost === 'string' && boot.siteHost !== '' && page.host === boot.siteHost, page.host + ' vs ' + (boot && boot.siteHost)),
        check('Desiglicious API origin is approved', api.ok, api.reason || api.origin),
    ];
}

/** GET /meta: Solana login on, devnet, the pinned ids, SIWS domain = this host. */
export function checkMeta(meta, page, pin) {
    const s = (meta && meta.login && meta.login.solana) || {};
    const chains = (meta && meta.login && meta.login.chains) || [];
    const out = [check('Solana login is enabled', Array.isArray(chains) && chains.includes('solana'), JSON.stringify(chains)), check('API cluster is devnet', s.cluster === 'devnet', s.cluster)];
    for (const k of ['program', 'config', 'mint', 'tokenProgram', 'decimals']) { out.push(check('API ' + k + ' is the pinned devnet one', !!pin && s[k] === pin[k], s[k])); }
    out.push(check('SIWS domain is this page', s.siwsDomain === page.host, s.siwsDomain + ' vs ' + page.host));
    return out;
}

// ------------------------------------------------------------------ SIWS
/** Same text as Desiglicious App\Services\Solana\Siws::message. */
export function siwsMessage(f) {
    return f.domain + ' wants you to sign in with your Solana account:\n' + f.address + '\n\n' + f.statement
        + '\n\nURI: ' + f.uri + '\nVersion: ' + f.version + '\nChain ID: ' + f.chainId + '\nNonce: ' + f.nonce
        + '\nIssued At: ' + f.issuedAt + '\nExpiration Time: ' + f.expirationTime;
}

/**
 * Checks on POST /auth/nonce BEFORE the wallet is asked: the server's real nonce, this page's domain/origin, devnet,
 * fresh, short-lived, the connected account, and the message is exactly the text of those fields.
 * ctx = {address, origin (page origin), host (page host), siwsDomain (from /meta), now}
 */
export function checkSiws(n, ctx) {
    const f = (n && n.siws) || {};
    const now = ctx.now === undefined ? Date.now() : ctx.now;
    let uriOrigin = '';
    try { uriOrigin = new URL(f.uri).origin; } catch (e) { /* refused below */ }
    const issued = Date.parse(f.issuedAt), expires = Date.parse(f.expirationTime);
    return [
        check('chain is solana', n && n.chain === 'solana', n && n.chain),
        check('address is the connected wallet', f.address === ctx.address && isAddress(ctx.address), f.address),
        check('domain is this page', typeof f.domain === 'string' && f.domain === ctx.host, f.domain + ' vs ' + ctx.host),
        check('domain is the API’s SIWS domain', f.domain === ctx.siwsDomain, f.domain + ' vs ' + ctx.siwsDomain),
        check('URI origin is this page', uriOrigin !== '' && uriOrigin === ctx.origin, uriOrigin + ' vs ' + ctx.origin),
        check('chain id is devnet', f.chainId === 'devnet', f.chainId),
        check('version 1', f.version === '1', f.version),
        check('nonce is the server’s (64 hex)', typeof n.nonce === 'string' && /^[0-9a-f]{64}$/.test(n.nonce) && f.nonce === n.nonce, ''),
        check('issued now (±2 min)', Number.isFinite(issued) && Math.abs(issued - now) <= 120000, f.issuedAt),
        check('not expired (≥ 30 s left)', Number.isFinite(expires) && expires - now >= 30000, f.expirationTime),
        check('lifetime ≤ ' + SIWS_TTL_MINUTES + ' min', Number.isFinite(issued) && Number.isFinite(expires) && expires > issued && expires - issued <= SIWS_TTL_MINUTES * 60000 + 1000, ''),
        check('message is exactly the SIWS text', typeof n.message === 'string' && n.message === siwsMessage(f), ''),
    ];
}

/** POST /auth/verify answer + GET /me: the session is this wallet on Solana. */
export function checkSession(v, me, address) {
    return [
        check('token returned', v && typeof v.token === 'string' && v.token.length >= 10 && v.token.length <= 400, ''),
        check('session chain is solana', v && v.chain === 'solana' && me && me.chain === 'solana', me && me.chain),
        check('session account is the connected wallet', v && v.address === address && me && me.address === address, me && me.address),
    ];
}

// ------------------------------------------------------------------ grant (same-origin, from SolFubToolGrantController)
export function checkGrant(g, {address, draftId, now = Date.now()}) {
    return [
        check('grant format', g && typeof g.grant === 'string' && GRANT_PATTERN.test(g.grant), ''),
        check('grant is for this draft', g && Number(g.draftId) === Number(draftId) && Number(draftId) > 0, g && g.draftId),
        check('grant is for this wallet', g && g.address === address, g && g.address),
        check('grant not expired', g && Number.isFinite(g.expires) && g.expires * 1000 > now + 60000, g && g.expires),
    ];
}

// ------------------------------------------------------------------ refill plan
export function pow10(n) { let v = 1n; for (let i = 0; i < n; i++) { v *= 10n; } return v; } // (no ** on BigInt: see tests/js/no-bigint-pow)
export const dustToBaseUnits = (amount, decimals = DEVNET.decimals) => (BigInt(amount) * pow10(decimals)).toString();

export function refillBounds(meta) {
    const r = (meta && meta.refill) || {};
    return {min: Math.max(DEVNET.minDust, Number(r.min) || DEVNET.minDust), max: Math.min(DEVNET.maxDust, Number(r.max) || DEVNET.maxDust)};
}

/**
 * POST /tank/refills/intent answer, checked before anything is built: the typed amount, exact base units, the pinned
 * devnet accounts, a reference that is this intent's own, unexpired.
 */
export function checkPlan(intent, amount, {meta, now = Date.now(), pin = null} = {}) {
    const p = (intent && intent.solana) || {};
    const {min, max} = refillBounds(meta);
    const amountOk = Number.isSafeInteger(amount) && amount >= min && amount <= max;
    const expires = Date.parse(intent && intent.expiresAt);
    const out = [
        check('amount is a whole number in ' + min + '…' + max + ' Đ', amountOk, amount),
        check('server amount is the typed amount', intent && intent.amount === amount, intent && intent.amount),
        check('cluster is devnet', p.cluster === 'devnet', p.cluster),
    ];
    for (const k of ['program', 'config', 'mint', 'tokenProgram', 'decimals']) { out.push(check(k + ' is the pinned devnet one', !!pin && p[k] === pin[k], p[k])); }
    out.push(
        check('config is the program’s fub_config PDA', !!pin && p.program === pin.program && C.configPda(pin.program).toBase58() === p.config, p.config),
        check('base units = amount × 10^8 exactly', amountOk && p.baseUnits === dustToBaseUnits(amount), p.baseUnits),
        check('reference is this intent (dg-…)', intent && p.reference === intent.ref && REF_PATTERN.test(String(intent.ref)), intent && intent.ref),
        check('intent not expired (≥ 60 s left)', Number.isFinite(expires) && expires - now >= 60000, intent && intent.expiresAt),
    );
    return out;
}

/** A frozen copy of exactly what the user confirms (nothing the server says later can change it). */
export function pinPlan(intent, amount, owner) {
    const p = intent.solana;
    return Object.freeze({amount, owner, ref: intent.ref, expiresAt: intent.expiresAt, baseUnits: p.baseUnits, program: p.program, config: p.config, mint: p.mint,
        tokenProgram: p.tokenProgram, decimals: p.decimals, tokenAccount: C.ata(owner, p.mint).toBase58(), version: 0});
}

/** On-chain FubConfig must agree with the plan: same mint, tank not paused, amount within tank_min…tank_max. */
export function checkChainConfig(cfg, plan) {
    const base = BigInt(plan.baseUnits);
    return [
        check('on-chain ĐUST mint is the pinned one', cfg && cfg.dustMint && cfg.dustMint.toBase58() === plan.mint, cfg && cfg.dustMint && cfg.dustMint.toBase58()),
        check('tank refills are not paused on chain', cfg && (cfg.paused & C.PAUSE.TANK) === 0, cfg && cfg.paused),
        check('amount within the program’s tank limits', cfg && base >= BigInt(cfg.tankMin) && base <= BigInt(cfg.tankMax), cfg && (cfg.tankMin + '…' + cfg.tankMax)),
        check('ĐUST decimals = 8', cfg && cfg.dustDecimals === DEVNET.decimals, cfg && cfg.dustDecimals),
    ];
}

// ------------------------------------------------------------------ refill_tank (v0, no lookup tables)
export const REFILL_TANK_DISCRIMINATOR = Uint8Array.from([211, 53, 46, 9, 231, 241, 156, 130]);

export function refillTankData(baseUnits, reference) {
    const ref = Buffer.from(String(reference), 'utf8');
    if (ref.length > 64 || !/^[A-Za-z0-9_-]*$/.test(String(reference))) { throw new Error('bad refill reference'); }
    const amt = Buffer.alloc(8);
    amt.writeBigUInt64LE(BigInt(baseUnits));
    const len = Buffer.alloc(4);
    len.writeUInt32LE(ref.length);
    return Buffer.concat([Buffer.from(REFILL_TANK_DISCRIMINATOR), amt, len, ref]);
}

/** Accounts in program order: owner (signer), config, mint, owner token account, Token-2022. */
export function refillTankIx(plan) {
    return new TransactionInstruction({
        programId: new PublicKey(plan.program),
        keys: [
            {pubkey: new PublicKey(plan.owner), isSigner: true, isWritable: true},
            {pubkey: new PublicKey(plan.config), isSigner: false, isWritable: false},
            {pubkey: new PublicKey(plan.mint), isSigner: false, isWritable: true},
            {pubkey: new PublicKey(plan.tokenAccount), isSigner: false, isWritable: true},
            {pubkey: new PublicKey(plan.tokenProgram), isSigner: false, isWritable: false},
        ],
        data: refillTankData(plan.baseUnits, plan.ref),
    });
}

/**
 * Plain v0 tx, no lookup tables, fits in 1,232 B: the refill instruction + OUR compute-unit price, appended last
 * (Desiglicious reads only the FUB program's top-level instructions; with a price set Phantom adds no instruction of
 * its own and opens at once instead of estimating a fee on the public devnet RPC: ../../sol-wallet/send.mjs).
 */
export function buildRefillTx(plan, blockhash) {
    const tx = C.buildV0NoAlt(plan.owner, blockhash, [refillTankIx(plan)], 0, {cuPrice: PRIORITY_FEE_MICROLAMPORTS});
    C.assertFits(tx);
    return tx;
}

function readCompactU16(buf, o) {
    let n = 0, shift = 0, b;
    do { b = buf[o++]; n |= (b & 0x7f) << shift; shift += 7; } while (b & 0x80);
    return [n, o];
}

/** Split serialized tx bytes into signatures + message bytes. */
export function splitWire(wire) {
    const w = Uint8Array.from(wire);
    const [n, o] = readCompactU16(w, 0);
    const signatures = [];
    for (let i = 0; i < n; i++) { signatures.push(w.subarray(o + i * 64, o + (i + 1) * 64)); }
    return {signatures, message: w.subarray(o + n * 64)};
}

const same = (a, b) => a.length === b.length && a.every((x, i) => x === b[i]);

// Programs a wallet may ADD around our instructions: Phantom adds Lighthouse assertion instructions (they only assert
// account state and make the tx fail if it changed) and may add/adjust ComputeBudget (priority fee, CU limit).
export const WALLET_ADDED_PROGRAMS = Object.freeze([
    'ComputeBudget111111111111111111111111111111',
    'L2TExMFKdjpN9kozasaurPirfHy9P8sbXoAN1qA3S95', // Lighthouse (Phantom transaction guard)
]);

/** Decode a v0 message (no lookup tables) into {payer, blockhash, ixs: [{program, keys: [{k, w, s}], data}], writable:Set}. */
export function decodeV0(bytes) {
    const m = VersionedMessage.deserialize(Uint8Array.from(bytes));
    if (m.version !== 0) { throw new Error('not v0'); }
    if ((m.addressTableLookups || []).length) { throw new Error('lookup tables'); }
    const keys = m.staticAccountKeys.map((k) => k.toBase58());
    const meta = (i) => ({k: keys[i], w: m.isAccountWritable(i), s: m.isAccountSigner(i)});
    const writable = new Set(keys.filter((_, i) => m.isAccountWritable(i)));
    const ixs = m.compiledInstructions.map((ix) => ({
        program: keys[ix.programIdIndex],
        keys: ix.accountKeyIndexes.map(meta),
        data: Uint8Array.from(ix.data),
    }));
    return {payer: keys[0], blockhash: m.recentBlockhash, signers: m.header.numRequiredSignatures, ixs, writable};
}

const sameIx = (a, b) => a.program === b.program && same(a.data, b.data) && a.keys.length === b.keys.length
    && a.keys.every((k, i) => k.k === b.keys[i].k && k.w === b.keys[i].w && k.s === b.keys[i].s);

/**
 * Wallet-modified message check: same payer, blockhash and single signer; our instructions all present, byte-identical
 * and in order; every extra instruction belongs to WALLET_ADDED_PROGRAMS; no account becomes writable that our message
 * did not make writable. Returns [ok, detail].
 */
export function walletOnlyAddedGuards(signedBytes, expectedBytes) {
    let s, e;
    try { s = decodeV0(signedBytes); e = decodeV0(expectedBytes); } catch (err) { return [false, String(err && err.message || err)]; }
    if (s.payer !== e.payer) { return [false, 'fee payer changed']; }
    if (s.blockhash !== e.blockhash) { return [false, 'blockhash changed']; }
    if (s.signers !== 1) { return [false, 'extra signers']; }
    let j = 0;
    for (const ix of s.ixs) {
        if (j < e.ixs.length && sameIx(ix, e.ixs[j])) { j++; continue; }
        if (!WALLET_ADDED_PROGRAMS.includes(ix.program)) { return [false, 'unexpected instruction for ' + ix.program]; }
        // ComputeBudget changes are only allowed when we did not set our own budget
        if (ix.program === WALLET_ADDED_PROGRAMS[0] && e.ixs.some((x) => x.program === WALLET_ADDED_PROGRAMS[0])) { return [false, 'compute budget replaced']; }
    }
    if (j !== e.ixs.length) { return [false, 'our instructions changed or missing']; }
    for (const k of s.writable) { if (!e.writable.has(k)) { return [false, 'new writable account ' + k]; } }
    return [true, s.ixs.length - e.ixs.length + ' wallet guard instruction(s) added'];
}

/** The wallet must sign the message we built (v0, one signature, non-zero); wallets may only ADD their own guard
 *  instructions (Phantom: Lighthouse + ComputeBudget), never change ours. Returns the base58 signature. */
export function checkSignedWire(wire, tx) {
    const {signatures, message} = splitWire(wire);
    const expected = tx.message.serialize();
    const sig = signatures[0] || new Uint8Array(0);
    const exact = same(message, expected);
    const [guardOk, guardDetail] = exact ? [true, 'exact'] : walletOnlyAddedGuards(message, expected);
    const out = [
        check('one signature', signatures.length === 1 && sig.length === 64, signatures.length),
        check('signature present', sig.some((b) => b !== 0), ''),
        check('message is v0', message[0] === 0x80, message[0]),
        check('wallet signed the built message (wallet guard instructions allowed)', guardOk, exact ? 'exact' : guardDetail),
    ];
    return {checks: out, signature: allPass(out) ? b58(sig) : null};
}

const ALPHABET = '123456789ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz';
export function b58(bytes) {
    const digits = [];
    for (const byte of bytes) {
        let carry = byte;
        for (let i = 0; i < digits.length; i++) { carry += digits[i] << 8; digits[i] = carry % 58; carry = (carry / 58) | 0; }
        while (carry) { digits.push(carry % 58); carry = (carry / 58) | 0; }
    }
    let out = '';
    for (const b of bytes) { if (b !== 0) { break; } out += '1'; }
    for (let i = digits.length - 1; i >= 0; i--) { out += ALPHABET[digits[i]]; }
    return out;
}

export const toBase64 = (bytes) => Buffer.from(bytes).toString('base64');

// ------------------------------------------------------------------ HTTP (approved origin only, bearer in memory)
export class ApiError extends Error {
    constructor(status, body, message) { super(message); this.status = status; this.body = body; }
}

/**
 * Calls to the approved Desiglicious API only: no cookies, no referrer, no redirects (a redirect to another origin is
 * refused by fetch itself), and the final URL must still be on the approved base. The token is passed per call by the
 * caller (session.mjs keeps it in a closure) and is never part of a URL.
 */
export function createDesigApi(base, fetchImpl) {
    const f = fetchImpl || ((...a) => fetch(...a));
    return async function call(method, path, {body, token} = {}) {
        if (typeof path !== 'string' || !/^\/[a-z0-9/_-]*$/i.test(path)) { throw new Error('bad API path'); }
        const headers = {Accept: 'application/json'};
        if (body !== undefined) { headers['Content-Type'] = 'application/json'; }
        if (token) { headers.Authorization = 'Bearer ' + token; }
        const url = base + path;
        const res = await f(url, {method, headers, body: body === undefined ? undefined : JSON.stringify(body), credentials: 'omit', mode: 'cors', redirect: 'error', referrerPolicy: 'no-referrer', cache: 'no-store'});
        if (res.url && res.url !== url) { throw new Error('refusing: the API answered from another URL'); }
        const text = await res.text();
        let json = null;
        try { json = JSON.parse(text); } catch (e) { /* not JSON */ }
        if (!res.ok) {
            const msg = json && json.errors ? Object.values(json.errors).flat().join(' ') : (json && json.message) || ('request failed (' + res.status + ')');
            throw new ApiError(res.status, json, String(msg).slice(0, 300));
        }
        if (json === null || typeof json !== 'object') { throw new ApiError(res.status, null, 'the API did not answer JSON'); }
        return {status: res.status, json};
    };
}

const defaultSleep = (ms) => new Promise((r) => setTimeout(r, ms));

/** Poll getSignatureStatuses until "finalized" (throws on a failed tx or timeout). */
export async function waitFinalized(conn, signature, {timeoutMs = 120000, intervalMs = 2000, sleep = defaultSleep, now = Date.now, onStatus = () => {}} = {}) {
    const t0 = now();
    for (;;) {
        const s = (await conn.getSignatureStatuses([signature], {searchTransactionHistory: true})).value[0] || null;
        if (s && s.err) { throw new Error('The refill failed on chain: ' + JSON.stringify(s.err)); }
        onStatus((s && s.confirmationStatus) || 'not seen yet');
        if (s && s.confirmationStatus === 'finalized') { return s; }
        if (now() - t0 >= timeoutMs) { throw new Error('Not finalized in time: use “Credit again” later (same signature)'); }
        await sleep(intervalMs);
    }
}

/** POST /tank/refills {tx}: idempotent per signature; retries only "not finalized yet" / "could not reach devnet". */
export async function creditRefill(call, token, signature, {attempts = 5, intervalMs = 3000, sleep = defaultSleep} = {}) {
    for (let i = 1; ; i++) {
        try {
            return (await call('POST', '/tank/refills', {body: {tx: signature}, token})).json;
        } catch (e) {
            const retry = e instanceof ApiError && e.status === 422 && /not finalized|could not reach/i.test(e.message);
            if (!retry || i >= attempts) { throw e; }
            await sleep(intervalMs);
        }
    }
}

export function formatDust(baseUnits, decimals = DEVNET.decimals) {
    const s = String(baseUnits).padStart(decimals + 1, '0');
    const whole = s.slice(0, -decimals).replace(/\B(?=(\d{3})+(?!\d))/g, ',');
    const frac = s.slice(-decimals).replace(/0+$/, '');
    return 'Đ' + whole + (frac ? '.' + frac : '');
}
