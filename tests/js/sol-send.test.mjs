// node --test tests/js/sol-send.test.mjs — sign → send → confirm for slow wallets (resources/js/sol-wallet/send.mjs,
// docs/SOLANA-SITE.md §Sending): fresh blockhash right before the wallet, re-ask after an expiry, re-broadcast of the
// same bytes until confirmed, "expired, nothing charged" only when provably expired. A virtual devnet: every sleep moves
// a clock and the block height (1 block / 400 ms); real ed25519 signatures.
import test from 'node:test';
import assert from 'node:assert/strict';
import crypto from 'node:crypto';
import {b58encode, b58decode, firstSignature} from '../../resources/js/sol-wallet/core.mjs';
import {
    signSendConfirm, TxExpiredError, blockhashOf, blockhashOffset, withBlockhash, isUnsigned, relayFromApi, REASK_TEXT,
} from '../../resources/js/sol-wallet/send.mjs';

function keypair() {
    const {publicKey, privateKey} = crypto.generateKeyPairSync('ed25519');
    const raw = publicKey.export({format: 'der', type: 'spki'}).subarray(-32);
    return {address: b58encode(raw), sign: (bytes) => new Uint8Array(crypto.sign(null, Buffer.from(bytes), privateKey))};
}
const randomKey = () => b58encode(crypto.randomBytes(32));

/** Unsigned wire bytes: 1 signer (payer), one instruction of `program`; legacy or v0 (no lookup table). */
export function makeTx({payer, blockhash, program = randomKey(), v0 = true, data = [7]}) {
    const msg = [...(v0 ? [0x80] : []), 1, 0, 1, 2, ...b58decode(payer), ...b58decode(program), ...b58decode(blockhash),
        1, 1, 1, 0, data.length, ...data, ...(v0 ? [0] : [])];
    return Uint8Array.from([1, ...new Array(64).fill(0), ...msg]);
}
const signWire = (kp, wire) => { const out = Uint8Array.from(wire); out.set(kp.sign(wire.subarray(65)), 1); return out; };

/** virtual devnet + relay: {call, broadcast} with knobs */
function fakeChain({dropAll = false, dropFirst = 0, failOnChain = false, landAfterPolls = 1, refuse = false} = {}) {
    const st = {now: 0, height: 1000, hashes: new Map(), txs: new Map(), broadcasts: [], calls: [], drops: dropFirst};
    const sleep = async (ms) => { st.now += ms; st.height += Math.floor(ms / 400); };
    const lvbh = (bh) => (st.hashes.has(bh) ? st.hashes.get(bh) : -1);
    const land = (sig, bh) => { if (!st.txs.has(sig) && st.height <= lvbh(bh)) { st.txs.set(sig, {polls: 0, err: failOnChain ? {InstructionError: [0, {Custom: 6003}]} : null}); } };
    const rpc = {
        async call(method, params) {
            st.calls.push(method);
            if (method === 'getLatestBlockhash') { const bh = randomKey(); st.hashes.set(bh, st.height + 150); return {context: {slot: st.height}, value: {blockhash: bh, lastValidBlockHeight: st.height + 150}}; }
            if (method === 'getBlockHeight') { return st.height; }
            if (method === 'isBlockhashValid') { return {context: {slot: st.height}, value: st.height <= lvbh(params[0])}; }
            if (method === 'getSignatureStatuses') {
                return {context: {slot: st.height}, value: params[0].map((s) => {
                    const t = st.txs.get(s);
                    if (!t) { return null; }
                    t.polls++;
                    return {slot: 1, confirmations: 1, err: t.err, confirmationStatus: t.polls >= landAfterPolls ? 'confirmed' : 'processed'};
                })};
            }
            throw new Error('unexpected ' + method);
        },
    };
    const broadcast = async (wire) => {
        const sig = firstSignature(wire);
        st.broadcasts.push(sig);
        if (refuse) { const e = new Error('refused: instruction outside the allowed programs'); e.refused = true; throw e; }
        if (dropAll || st.drops > 0) { st.drops--; return sig; } // accepted by the RPC, dropped by the leader
        land(sig, blockhashOf(wire));
        return sig;
    };
    return {st, rpc, broadcast, sleep, now: () => st.now, land};
}

/** wallet that takes `delays[i]` ms for its i-th signature (last value repeats) */
function slowWallet(kp, chain, delays = [0], {selfSend = false} = {}) {
    const seen = [];
    return {
        seen,
        sign: async (wire) => {
            const ms = delays[Math.min(seen.length, delays.length - 1)];
            seen.push(blockhashOf(wire));
            await chain.sleep(ms);
            const signed = signWire(kp, wire);
            if (selfSend) { chain.land(firstSignature(signed), blockhashOf(signed)); } // e.g. a wallet that broadcasts
            return signed;
        },
    };
}

const run = (chain, wallet, kp, extra = {}) => {
    const stages = [];
    const p = signSendConfirm({rpc: chain.rpc, broadcast: chain.broadcast, sign: wallet.sign,
        build: ({blockhash}) => makeTx({payer: kp.address, blockhash}), sleep: chain.sleep, now: chain.now,
        onStatus: (stage, text) => stages.push([stage, text]), ...extra});
    return {p, stages};
};

// ------------------------------------------------------------------------------------------------ wire helpers

test('wire: blockhash offset (legacy + v0), patch only unsigned bytes', () => {
    const kp = keypair();
    for (const v0 of [false, true]) {
        const bh = randomKey();
        const tx = makeTx({payer: kp.address, blockhash: bh, v0});
        assert.equal(blockhashOffset(tx), 1 + 64 + (v0 ? 1 : 0) + 3 + 1 + 64);
        assert.equal(blockhashOf(tx), bh);
        assert.equal(isUnsigned(tx), true);
        const fresh = randomKey();
        const patched = withBlockhash(tx, fresh);
        assert.equal(blockhashOf(patched), fresh);
        assert.equal(patched.length, tx.length);
        assert.equal(blockhashOf(tx), bh, 'the original is not modified');
        const signed = signWire(kp, tx);
        assert.equal(isUnsigned(signed), false);
        assert.throws(() => withBlockhash(signed, fresh), /signed transaction/);
    }
});

// ------------------------------------------------------------------------------------------------ the flow

test('instant wallet: one ask, one broadcast, confirmed', async () => {
    const kp = keypair();
    const chain = fakeChain();
    const w = slowWallet(kp, chain, [500]);
    const {p, stages} = run(chain, w, kp);
    const out = await p;
    assert.equal(w.seen.length, 1);
    assert.deepEqual(chain.st.broadcasts, [out.signature]);
    assert.equal(out.status.confirmationStatus, 'confirmed');
    assert.deepEqual(stages.map((s) => s[0]), ['sign', 'send', 'confirm']);
});

test('slow wallet that returns after expiry: nothing sent, re-asked once with a fresh blockhash, lands', async () => {
    const kp = keypair();
    const chain = fakeChain();
    const w = slowWallet(kp, chain, [90000, 1000]); // 90 s = 225 blocks > 150
    const {p, stages} = run(chain, w, kp);
    const out = await p;
    assert.equal(w.seen.length, 2, 'asked twice');
    assert.notEqual(w.seen[0], w.seen[1], 'the second ask has a fresh blockhash');
    assert.deepEqual(chain.st.broadcasts, [out.signature], 'the expired signature was never broadcast');
    assert.ok(stages.some(([s, t]) => s === 'resign' && t === REASK_TEXT));
    assert.ok(chain.st.txs.has(out.signature));
});

test('slow wallet whose transaction DID land (wallet broadcast it): no re-ask, that signature is the result', async () => {
    const kp = keypair();
    const chain = fakeChain();
    const w = slowWallet(kp, chain, [59500], {selfSend: true}); // returns with ~1 block left; already landed
    const out = await run(chain, w, kp).p;
    assert.equal(w.seen.length, 1, 'never asked again');
    assert.equal(chain.st.txs.size, 1);
    assert.ok(chain.st.txs.has(out.signature));
});

test('returns just before expiry (inside the margin): waits until provably expired, then re-asks', async () => {
    const kp = keypair();
    const chain = fakeChain();
    const w = slowWallet(kp, chain, [58000, 0]); // 145 blocks: 5 left < margin 10
    const out = await run(chain, w, kp).p;
    assert.equal(w.seen.length, 2);
    assert.deepEqual(chain.st.broadcasts, [out.signature]);
});

test('expiry after send: re-broadcasts the same bytes, then "expired, nothing charged" (no re-ask)', async () => {
    const kp = keypair();
    const chain = fakeChain({dropAll: true});
    const w = slowWallet(kp, chain, [0]);
    const {p} = run(chain, w, kp);
    await assert.rejects(p, (e) => e instanceof TxExpiredError && e.expired === true && e.charged === false && /Nothing was charged/.test(e.message));
    assert.equal(w.seen.length, 1, 'a broadcast transaction is never replaced by a re-ask');
    assert.ok(chain.st.broadcasts.length > 10, 're-broadcast while waiting (' + chain.st.broadcasts.length + ')');
    assert.equal(new Set(chain.st.broadcasts).size, 1, 'always the same signed bytes');
});

test('a dropped first broadcast lands through the re-broadcast', async () => {
    const kp = keypair();
    const chain = fakeChain({dropFirst: 3});
    const w = slowWallet(kp, chain, [0]);
    const out = await run(chain, w, kp).p;
    assert.ok(chain.st.broadcasts.length >= 4);
    assert.ok(chain.st.txs.has(out.signature));
});

test('re-asks are capped: a wallet that is always too slow ends in TxExpiredError after 1 + 2 asks', async () => {
    const kp = keypair();
    const chain = fakeChain();
    const w = slowWallet(kp, chain, [90000]);
    await assert.rejects(run(chain, w, kp).p, (e) => e.expired === true);
    assert.equal(w.seen.length, 3);
    assert.deepEqual(chain.st.broadcasts, []);
});

test('failed on chain: chainError, no re-ask; refused by the relay: thrown at once', async () => {
    const kp = keypair();
    const bad = fakeChain({failOnChain: true});
    await assert.rejects(run(bad, slowWallet(kp, bad, [0]), kp).p, (e) => !!(e.chainError && e.chainError.InstructionError && e.signature));
    const refused = fakeChain({refuse: true});
    const w = slowWallet(kp, refused, [0]);
    await assert.rejects(run(refused, w, kp).p, (e) => e.refused === true);
    assert.equal(refused.st.broadcasts.length, 1);
    assert.equal(refused.st.calls.filter((c) => c === 'getSignatureStatuses').length, 0);
});

test('check() refuses what the wallet signed: nothing is broadcast', async () => {
    const kp = keypair();
    const chain = fakeChain();
    const w = slowWallet(kp, chain, [0]);
    await assert.rejects(run(chain, w, kp, {check: () => { throw new Error('Not sending: the wallet changed the transaction'); }}).p, /changed/);
    assert.deepEqual(chain.st.broadcasts, []);
});

test('prebuilt transaction: its stale blockhash is replaced right before the wallet; re-ask patches again', async () => {
    const kp = keypair();
    const chain = fakeChain();
    const stale = randomKey();
    const tx = makeTx({payer: kp.address, blockhash: stale, v0: false});
    const w = slowWallet(kp, chain, [90000, 0]);
    const out = await signSendConfirm({rpc: chain.rpc, broadcast: chain.broadcast, sign: w.sign, tx, sleep: chain.sleep, now: chain.now});
    assert.equal(w.seen.length, 2);
    assert.ok(!w.seen.includes(stale));
    assert.ok(chain.st.txs.has(out.signature));
});

test('already-signed transaction (another signer): blockhash kept, expiry judged with isBlockhashValid, no re-ask', async () => {
    const kp = keypair();
    const chain = fakeChain();
    const {value} = await chain.rpc.call('getLatestBlockhash', [{}]);
    const pre = signWire(keypair(), makeTx({payer: kp.address, blockhash: value.blockhash})); // co-signed slot filled
    const w = {sign: async (wire) => { assert.equal(blockhashOf(wire), value.blockhash); await chain.sleep(90000); return pre; }};
    await assert.rejects(signSendConfirm({rpc: chain.rpc, broadcast: chain.broadcast, sign: w.sign, tx: pre, sleep: chain.sleep, now: chain.now}), (e) => e.expired);
    assert.ok(chain.st.calls.includes('isBlockhashValid'));
});

test('confirm: false returns after the first accepted broadcast', async () => {
    const kp = keypair();
    const chain = fakeChain({dropAll: true});
    const out = await run(chain, slowWallet(kp, chain, [0]), kp, {confirm: false}).p;
    assert.equal(chain.st.broadcasts.length, 1);
    assert.equal(out.status, null);
});

test('relayFromApi: 4xx = refused (nothing sent), 429 / 5xx / network = transient', async () => {
    const mk = (status) => relayFromApi({rpc: async () => 1, send: async () => { const e = new Error('x'); e.status = status; throw e; }}, () => 'b64');
    await assert.rejects(mk(400).broadcast(new Uint8Array(1)), (e) => e.refused === true);
    for (const s of [0, 429, 503]) { await assert.rejects(mk(s).broadcast(new Uint8Array(1)), (e) => !e.refused); }
    const ok = relayFromApi({rpc: async (m, p) => [m, p], send: async (b) => ({signature: 'S-' + b})}, () => 'b64');
    assert.equal(await ok.broadcast(new Uint8Array(1)), 'S-b64');
    assert.deepEqual(await ok.call('getBlockHeight', []), ['getBlockHeight', []]);
});
