// node --test tests/js/sol-send.test.mjs — sign → send → confirm (resources/js/sol-wallet/send.mjs, docs/SOLANA-SITE.md
// §Sending): fresh blockhash right before the wallet, OUR compute-unit price on every unsigned transaction (Phantom then
// skips its own fee estimate), ONE wallet request (a wallet that answers after expiry → one clear "took longer than the
// network allows… nothing was charged"), re-broadcast of the same bytes until confirmed, "expired, nothing charged" only
// when provably expired. A virtual devnet: every sleep moves a clock and the block height (1 block / 400 ms); real
// ed25519 signatures; web3.js decodes what the wallet was given.
import test from 'node:test';
import assert from 'node:assert/strict';
import crypto from 'node:crypto';
import {VersionedTransaction, Transaction, ComputeBudgetProgram, SystemProgram, TransactionMessage, PublicKey, Keypair, AddressLookupTableAccount} from '@solana/web3.js';
import {b58encode, b58decode, firstSignature} from '../../resources/js/sol-wallet/core.mjs';
import {
    signSendConfirm, TxExpiredError, blockhashOf, blockhashOffset, withBlockhash, isUnsigned, relayFromApi,
    ensurePriorityFee, priorityFeeOf, slowWalletText, PRIORITY_FEE_MICROLAMPORTS, COMPUTE_BUDGET_PROGRAM,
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
const msgStart = (wire) => 1 + wire[0] * 64; // < 128 signatures
const signWire = (kp, wire) => { const out = Uint8Array.from(wire); out.set(kp.sign(wire.subarray(msgStart(wire))), 1); return out; };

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

/** wallet that takes `delays[i]` ms for its i-th signature (last value repeats); keeps what it was given */
function slowWallet(kp, chain, delays = [0], {selfSend = false} = {}) {
    const seen = [];
    const given = [];
    return {
        seen, given,
        sign: async (wire) => {
            const ms = delays[Math.min(seen.length, delays.length - 1)];
            seen.push(blockhashOf(wire));
            given.push(Uint8Array.from(wire));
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

// ------------------------------------------------------------------------------------------------ priority fee

const ixView = (keys, ix) => ({program: keys[ix.programIdIndex], accounts: [...ix.accountKeyIndexes].map((i) => keys[i]), data: Buffer.from(ix.data).toString('hex')});

test('ensurePriorityFee: v0 without ComputeBudget gets the program key (read-only, last) + SetComputeUnitPrice appended last', () => {
    const payer = Keypair.generate().publicKey;
    const to = Keypair.generate().publicKey;
    const bh = randomKey();
    const before = new VersionedTransaction(new TransactionMessage({payerKey: payer, recentBlockhash: bh, instructions: [SystemProgram.transfer({fromPubkey: payer, toPubkey: to, lamports: 1000})]}).compileToV0Message([]));
    const wire = before.serialize();
    const out = ensurePriorityFee(wire, 10000);
    assert.notEqual(out, wire);
    const t = VersionedTransaction.deserialize(out);
    const b = before.message;
    const keys = t.message.staticAccountKeys.map((k) => k.toBase58());
    assert.deepEqual(keys.slice(0, -1), b.staticAccountKeys.map((k) => k.toBase58()), 'existing keys keep their indexes');
    assert.equal(keys[keys.length - 1], COMPUTE_BUDGET_PROGRAM);
    assert.deepEqual(t.message.header, {...b.header, numReadonlyUnsignedAccounts: b.header.numReadonlyUnsignedAccounts + 1});
    assert.equal(t.message.isAccountWritable(keys.length - 1), false);
    assert.equal(t.message.isAccountSigner(keys.length - 1), false);
    assert.equal(t.message.recentBlockhash, bh);
    const ixs = t.message.compiledInstructions.map((x) => ixView(keys, x));
    assert.deepEqual(ixs[0], ixView(b.staticAccountKeys.map((k) => k.toBase58()), b.compiledInstructions[0]), 'our instruction unchanged, still first');
    const want = ComputeBudgetProgram.setComputeUnitPrice({microLamports: 10000});
    assert.deepEqual(ixs[1], {program: COMPUTE_BUDGET_PROGRAM, accounts: [], data: Buffer.from(want.data).toString('hex')});
    assert.equal(priorityFeeOf(out), 10000n);
    assert.equal(priorityFeeOf(wire), null);
    assert.equal(out.length, wire.length + 32 + 12);
});

test('ensurePriorityFee: a limit-only budget (islands/builders shape) gets the price; a priced tx, a signed tx, price 0 and lookup tables are left alone', () => {
    const payer = Keypair.generate().publicKey;
    const ix = SystemProgram.transfer({fromPubkey: payer, toPubkey: Keypair.generate().publicKey, lamports: 1});
    const mk = (ixs, alts = []) => new VersionedTransaction(new TransactionMessage({payerKey: payer, recentBlockhash: randomKey(), instructions: ixs}).compileToV0Message(alts)).serialize();
    const limitOnly = mk([ComputeBudgetProgram.setComputeUnitLimit({units: 40000}), ix]);
    const out = ensurePriorityFee(limitOnly, 777);
    const t = VersionedTransaction.deserialize(out);
    assert.equal(t.message.staticAccountKeys.length, VersionedTransaction.deserialize(limitOnly).message.staticAccountKeys.length, 'ComputeBudget key reused');
    assert.equal(out.length, limitOnly.length + 12);
    const keys = t.message.staticAccountKeys.map((k) => k.toBase58());
    assert.deepEqual(t.message.compiledInstructions.map((x) => keys[x.programIdIndex]), [COMPUTE_BUDGET_PROGRAM, SystemProgram.programId.toBase58(), COMPUTE_BUDGET_PROGRAM]);
    assert.equal(priorityFeeOf(out), 777n);

    const priced = mk([ix, ComputeBudgetProgram.setComputeUnitPrice({microLamports: 5})]);
    assert.equal(ensurePriorityFee(priced, 10000), priced, 'a price we (or the page) set is never replaced');
    assert.equal(ensurePriorityFee(limitOnly, 0), limitOnly);
    const signed = Uint8Array.from(limitOnly);
    signed[1] = 9;
    assert.equal(ensurePriorityFee(signed, 10000), signed, 'signed bytes are never modified');
    const alt = new AddressLookupTableAccount({key: Keypair.generate().publicKey, state: {deactivationSlot: BigInt('18446744073709551615'), lastExtendedSlot: 0, lastExtendedSlotStartIndex: 0, authority: undefined, addresses: [Keypair.generate().publicKey]}});
    const withAlt = mk([SystemProgram.transfer({fromPubkey: payer, toPubkey: alt.state.addresses[0], lamports: 1})], [alt]);
    assert.equal(ensurePriorityFee(withAlt, 10000), withAlt, 'lookup tables: indexes would shift, left alone');
});

test('ensurePriorityFee: legacy messages too; never over 1232 bytes', () => {
    const payer = Keypair.generate().publicKey;
    const legacy = new Transaction({feePayer: payer, recentBlockhash: randomKey()}).add(SystemProgram.transfer({fromPubkey: payer, toPubkey: Keypair.generate().publicKey, lamports: 1}));
    const wire = Uint8Array.from(legacy.serialize({requireAllSignatures: false, verifySignatures: false}));
    const out = ensurePriorityFee(wire, 10000);
    const t = Transaction.from(Buffer.from(out));
    assert.deepEqual(t.instructions.map((x) => x.programId.toBase58()), [SystemProgram.programId.toBase58(), COMPUTE_BUDGET_PROGRAM]);
    assert.deepEqual([...t.instructions[1].data], [...ComputeBudgetProgram.setComputeUnitPrice({microLamports: 10000}).data]);
    const keysFor = [];
    let big = null;
    for (;;) {
        keysFor.push({pubkey: Keypair.generate().publicKey, isSigner: false, isWritable: false});
        const ix = {programId: Keypair.generate().publicKey, keys: keysFor, data: Buffer.alloc(0)};
        const next = new VersionedTransaction(new TransactionMessage({payerKey: payer, recentBlockhash: randomKey(), instructions: [ix]}).compileToV0Message([])).serialize();
        if (next.length + 44 > 1232) { big = next; break; }
    }
    assert.ok(big.length <= 1232 && big.length + 44 > 1232);
    assert.equal(ensurePriorityFee(big, 10000), big, 'too big with the price: sent without (the wallet may add its own)');
});

// ------------------------------------------------------------------------------------------------ the flow

test('instant wallet: one ask, one broadcast, confirmed; the wallet is given our compute-unit price', async () => {
    const kp = keypair();
    const chain = fakeChain();
    const w = slowWallet(kp, chain, [500]);
    const {p, stages} = run(chain, w, kp);
    const out = await p;
    assert.equal(w.seen.length, 1);
    assert.deepEqual(chain.st.broadcasts, [out.signature]);
    assert.equal(out.status.confirmationStatus, 'confirmed');
    assert.deepEqual(stages.map((s) => s[0]), ['sign', 'send', 'confirm']);
    assert.equal(priorityFeeOf(w.given[0]), BigInt(PRIORITY_FEE_MICROLAMPORTS));
    const none = fakeChain();
    const w0 = slowWallet(kp, none, [0]);
    await run(none, w0, kp, {priorityFee: 0}).p;
    assert.equal(priorityFeeOf(w0.given[0]), null, 'priorityFee: 0 leaves the transaction alone');
});

test('slow wallet that returns after expiry: ONE ask only, nothing sent, one clear message naming the wallet, nothing charged', async () => {
    const kp = keypair();
    const chain = fakeChain();
    const w = slowWallet(kp, chain, [90000, 1000]); // 90 s = 225 blocks > 150
    const {p, stages} = run(chain, w, kp, {walletName: 'Phantom'});
    await assert.rejects(p, (e) => e instanceof TxExpiredError && e.slow === true && e.charged === false && e.message === slowWalletText('Phantom'));
    assert.equal(w.seen.length, 1, 'the wallet is never asked again (owner: one request only)');
    assert.deepEqual(chain.st.broadcasts, [], 'the expired signature was never broadcast');
    assert.ok(!stages.some(([s]) => s === 'resign'));
    assert.match(slowWalletText('Phantom'), /^Phantom took longer than the network allows \(a Solana transaction is only valid for under a minute\).*Nothing was charged/);
    assert.match(slowWalletText(''), /^Your wallet took longer/);
});

test('slow wallet whose transaction DID land (wallet broadcast it): that signature is the result', async () => {
    const kp = keypair();
    const chain = fakeChain();
    const w = slowWallet(kp, chain, [59500], {selfSend: true}); // returns with ~1 block left; already landed
    const out = await run(chain, w, kp).p;
    assert.equal(w.seen.length, 1);
    assert.equal(chain.st.txs.size, 1);
    assert.ok(chain.st.txs.has(out.signature));
});

test('returns just before expiry (inside the margin): waits until provably expired, then the slow-wallet message (no re-ask)', async () => {
    const kp = keypair();
    const chain = fakeChain();
    const w = slowWallet(kp, chain, [58000, 0]); // 145 blocks: 5 left < margin 10
    await assert.rejects(run(chain, w, kp).p, (e) => e.expired === true && e.slow === true);
    assert.equal(w.seen.length, 1);
    assert.deepEqual(chain.st.broadcasts, []);
    assert.ok(chain.st.calls.includes('getSignatureStatuses'), 'checked whether it landed before reporting');
});

test('expiry after send: re-broadcasts the same bytes, then "expired, nothing charged"', async () => {
    const kp = keypair();
    const chain = fakeChain({dropAll: true});
    const w = slowWallet(kp, chain, [0]);
    const {p} = run(chain, w, kp);
    await assert.rejects(p, (e) => e instanceof TxExpiredError && e.expired === true && e.charged === false && !e.slow && /Nothing was charged/.test(e.message));
    assert.equal(w.seen.length, 1, 'a broadcast transaction is never replaced');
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

test('failed on chain: chainError; refused by the relay: thrown at once', async () => {
    const kp = keypair();
    const bad = fakeChain({failOnChain: true});
    await assert.rejects(run(bad, slowWallet(kp, bad, [0]), kp).p, (e) => !!(e.chainError && e.chainError.InstructionError && e.signature));
    const refused = fakeChain({refuse: true});
    const w = slowWallet(kp, refused, [0]);
    await assert.rejects(run(refused, w, kp).p, (e) => e.refused === true);
    assert.equal(refused.st.broadcasts.length, 1);
    assert.equal(refused.st.calls.filter((c) => c === 'getSignatureStatuses').length, 0);
});

test('check() refuses what the wallet signed: nothing is broadcast; it sees the priced bytes the wallet was given', async () => {
    const kp = keypair();
    const chain = fakeChain();
    const w = slowWallet(kp, chain, [0]);
    await assert.rejects(run(chain, w, kp, {check: () => { throw new Error('Not sending: the wallet changed the transaction'); }}).p, /changed/);
    assert.deepEqual(chain.st.broadcasts, []);
    let seen = null;
    const ok = fakeChain();
    const w2 = slowWallet(kp, ok, [0]);
    await run(ok, w2, kp, {check: (signed, unsigned) => { seen = unsigned; }}).p;
    assert.deepEqual([...seen], [...w2.given[0]]);
});

test('prebuilt transaction: its stale blockhash is replaced right before the wallet, the price added, asked once', async () => {
    const kp = keypair();
    const chain = fakeChain();
    const stale = randomKey();
    const tx = makeTx({payer: kp.address, blockhash: stale, v0: false});
    const w = slowWallet(kp, chain, [1000]);
    const out = await signSendConfirm({rpc: chain.rpc, broadcast: chain.broadcast, sign: w.sign, tx, sleep: chain.sleep, now: chain.now});
    assert.equal(w.seen.length, 1);
    assert.ok(!w.seen.includes(stale));
    assert.equal(priorityFeeOf(w.given[0]), BigInt(PRIORITY_FEE_MICROLAMPORTS));
    assert.ok(chain.st.txs.has(out.signature));
});

test('already-signed transaction (another signer): blockhash and bytes kept, expiry judged with isBlockhashValid', async () => {
    const kp = keypair();
    const chain = fakeChain();
    const {value} = await chain.rpc.call('getLatestBlockhash', [{}]);
    const pre = signWire(keypair(), makeTx({payer: kp.address, blockhash: value.blockhash})); // co-signed slot filled
    const w = {sign: async (wire) => { assert.deepEqual([...wire], [...pre]); await chain.sleep(90000); return pre; }};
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
