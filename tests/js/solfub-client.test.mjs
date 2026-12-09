// node --test tests/js/solfub-client.test.mjs — the Solana FUB client (resources/js/solfub) against the program's own
// cross-language vectors (fixtures/solfub-vectors.json = the program repo's docs/fub-test-vectors.json, Rust-generated).
import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import crypto from 'node:crypto';
import {PublicKey, Keypair} from '@solana/web3.js';
import {Buffer} from 'buffer';
import {sha256, hex} from '../../resources/js/solfub/sha256.mjs';
import * as C from '../../resources/js/solfub/client.mjs';

const V = JSON.parse(fs.readFileSync(new URL('./fixtures/solfub-vectors.json', import.meta.url), 'utf8'));
const P = new PublicKey(V.program);
const ISLAND = new PublicKey(V.island);
const CREATOR = new PublicKey(V.creator);
const FUB = new PublicKey(V.fub);
const h = (s) => Buffer.from(s, 'hex');

test('sha256 equals node:crypto for edge lengths', () => {
    for (const n of [0, 1, 55, 56, 63, 64, 65, 119, 120, 1000, 70000]) {
        const b = crypto.randomBytes(n);
        assert.equal(hex(sha256(b)), crypto.createHash('sha256').update(b).digest('hex'), 'len ' + n);
    }
});

test('PDAs match the program vectors', () => {
    assert.equal(C.configPda(P).toBase58(), V.pdas.config);
    assert.equal(C.authorityPda(P).toBase58(), V.pdas.authority);
    assert.equal(C.fubPda(ISLAND, P).toBase58(), V.fub);
    assert.equal(C.chunkPda(FUB, 0, P).toBase58(), V.pdas.chunk0);
    assert.equal(C.collectionPda(FUB, P).toBase58(), V.pdas.collection);
    assert.equal(C.funPda(FUB, 1, P).toBase58(), V.pdas.fun1);
    assert.equal(C.comboPda(FUB, [0, 1, 5], P).toBase58(), V.pdas.combo_0_1_5);
    assert.equal(C.comboHash([0, 1, 5]).toString('hex'), V.combo_hash_0_1_5);
});

test('manifest chain: genesis and every op recompute, describeOp decodes every op', () => {
    assert.equal(C.genesis(FUB, V.id, CREATOR).toString('hex'), V.genesis);
    const m = new C.ManifestChain(FUB, V.id, CREATOR);
    for (const o of V.ops) {
        assert.equal(m.feed({op: o.op, pending: o.pending, payload: h(o.payload), hash: h(o.hash)}).toString('hex'), o.hash);
        const d = C.describeOp(o.op, h(o.payload));
        assert.equal(d.op, C.OP_NAME[o.op]);
    }
    assert.equal(m.manifest.toString('hex'), V.manifest);
    // a tampered payload is caught
    const bad = new C.ManifestChain(FUB, V.id, CREATOR);
    assert.throws(() => bad.feed({op: 1, pending: false, payload: h(V.ops[0].payload.replace(/.$/, '0')), hash: h(V.ops[0].hash)}), /does not recompute/);
    // payload builders reproduce the vector payloads
    assert.equal(C.opPayload.commit(2, [1, 1, 0], 150, 3000, 'Space Snacks').toString('hex'), V.ops[0].payload);
    assert.deepEqual(C.describeOp(1, h(V.ops[0].payload)), {op: 'commit', vouchers: 2, counts: [1, 1, 0], slots: 150, mintCap: 3000, name: 'Space Snacks'});
    assert.equal(C.describeOp(2, h(V.ops[1].payload)).island, V.island);
    assert.equal(C.describeOp(4, h(V.ops[2].payload)).name, 'Vector FUB \u00b7 \u00fc');
    assert.equal(C.opPayload.island(ISLAND).toString('hex'), V.ops[1].payload);
    const layers = C.describeOp(5, h(V.ops[3].payload));
    assert.deepEqual(layers.layers.map((l) => l.key), ['bg', 'body', 'hat']);
    assert.equal(C.opPayload.layers(layers.layers, h(layers.namesHash)).toString('hex'), V.ops[3].payload);
    const opts = C.describeOp(6, h(V.ops[9].payload));
    assert.deepEqual([opts.royaltyBps, opts.unique, opts.maxSupply, opts.license], [750, true, 1000, 'holder-commercial']);
    assert.equal(C.opPayload.options(750, true, 1000, 'holder-commercial').toString('hex'), V.ops[9].payload);
    const put = C.describeOp(7, h(V.ops[5].payload));
    assert.equal(put.item, 1);
    assert.equal(put.state, 'draft');
});

test('item record codec round-trips the vector record', () => {
    const rec = C.decodeRecord(h(V.record1));
    assert.equal(C.encodeRecord(rec).toString('hex'), V.record1);
    assert.equal(rec.size, 40000);
    assert.equal(rec.curveBps > 0, true);
});

test('instruction data equals the program vectors', () => {
    const cfg = {program: P, flobitCollection: Keypair.generate().publicKey, dustMint: Keypair.generate().publicKey, treasury: Keypair.generate().publicKey};
    const publish = C.fubPublishIx(cfg, CREATOR, FUB, h(V.manifest), Buffer.alloc(32, 0x70));
    assert.equal(publish.data.toString('hex'), V.ix.fub_publish);
    const vx = h(V.ix.put_item);
    // ItemInput after disc(8) + item u32: layer u8 | size u32 | sha256 | price u64 | ceiling u64 | curve u16 | cap u32 | large | ai
    const b = vx.subarray(12);
    const input = {layer: b[0], size: b.readUInt32LE(1), sha256: b.subarray(5, 37), price: b.readBigUInt64LE(37), ceiling: b.readBigUInt64LE(45),
        curveBps: b.readUInt16LE(53), cap: b.readUInt32LE(55), large: b[59] === 1, aiAssisted: b[60] === 1};
    const put = C.putItemIx(cfg, CREATOR, FUB, 1, input, vx.subarray(vx.length - 32));
    assert.equal(put.data.toString('hex'), V.ix.put_item);
    const commit = C.fubCommitIx(cfg, CREATOR, ISLAND, Keypair.generate().publicKey, [Keypair.generate().publicKey], 'Space Snacks');
    assert.equal(commit.data.toString('hex'), V.ix.fub_commit);
    assert.equal(commit.keys.length, 16);
    assert.equal(commit.keys[0].isSigner, true);
    assert.equal(commit.keys[4].pubkey.toBase58(), V.fub);
    const mint = C.funMintIx(cfg, CREATOR, FUB, {minted: 0, payout: CREATOR, unique: true}, [0, 1, 5], 12300000000n);
    assert.equal(mint.data.toString('hex'), V.ix.fun_mint);
    assert.equal(mint.keys[5].pubkey.toBase58(), V.pdas.fun1);
    assert.equal(mint.keys[7].pubkey.toBase58(), V.pdas.combo_0_1_5);
    const notUnique = C.funMintIx(cfg, CREATOR, FUB, {minted: 0, payout: CREATOR, unique: false}, [0, 1, 5], 1n);
    assert.equal(notUnique.keys[7].pubkey.toBase58(), P.toBase58());
});

test('transactions are plain v0 without lookup tables and the size limit is enforced', () => {
    const cfg = {program: P, flobitCollection: Keypair.generate().publicKey, dustMint: Keypair.generate().publicKey, treasury: Keypair.generate().publicKey};
    const bh = Keypair.generate().publicKey.toBase58();
    const one = C.buildV0NoAlt(CREATOR, bh, [C.fubCommitIx(cfg, CREATOR, ISLAND, Keypair.generate().publicKey, [Keypair.generate().publicKey], 'x'.repeat(40))], C.CU.commit(1));
    assert.equal(one.message.version, 0);
    assert.equal(one.message.addressTableLookups.length, 0);
    assert.ok(C.assertFits(one) < 800);
    const vouchers = (n) => [...Array(n)].map(() => Keypair.generate().publicKey);
    const fifteen = C.buildV0NoAlt(CREATOR, bh, [C.fubCommitIx(cfg, CREATOR, ISLAND, Keypair.generate().publicKey, vouchers(15), 'x'.repeat(40))], C.CU.commit(15));
    assert.ok(C.assertFits(fifteen) <= C.TX_LIMIT);
    const thirty = C.buildV0NoAlt(CREATOR, bh, [C.fubCommitIx(cfg, CREATOR, ISLAND, Keypair.generate().publicKey, vouchers(30), 'x')], C.CU.commit(30));
    assert.throws(() => C.assertFits(thirty), /over the 1232-byte limit/);
});

test('Core asset decoder reads owner, collection and the template_id attribute', () => {
    const owner = Keypair.generate().publicKey, coll = Keypair.generate().publicKey;
    const s = (x) => { const b = Buffer.from(x); const l = Buffer.alloc(4); l.writeUInt32LE(b.length); return Buffer.concat([l, b]); };
    const base = Buffer.concat([Buffer.from([1]), owner.toBuffer(), Buffer.from([2]), coll.toBuffer(), s('FUB voucher'), s('https://x/1.json'), Buffer.from([0])]);
    const attrs = Buffer.concat([Buffer.from([6]), Buffer.from([2, 0, 0, 0]), s('flow_id'), s('197'), s('template_id'), s('73')]);
    const header = Buffer.alloc(9); header[0] = 3;
    const attrAt = base.length + 9;
    const regAt = attrAt + attrs.length;
    header.writeBigUInt64LE(BigInt(regAt), 1);
    const reg = Buffer.alloc(1 + 4 + 2 + 8); reg[0] = 4; reg.writeUInt32LE(1, 1); reg[5] = 6; reg[6] = 1; reg.writeBigUInt64LE(BigInt(attrAt), 7);
    const a = C.decodeCoreAsset(Buffer.concat([base, header, attrs, reg]));
    assert.equal(a.owner.toBase58(), owner.toBase58());
    assert.equal(a.collection.toBase58(), coll.toBase58());
    assert.equal(a.name, 'FUB voucher');
    assert.equal(C.templateIdOf(a), 73n);
    assert.equal(C.templateIdOf(C.decodeCoreAsset(base)), null);
    assert.equal(C.decodeCoreAsset(Buffer.from([0, 1, 2])), null);
});

test('program errors map to plain text', () => {
    assert.equal(C.programError('Program x failed: custom program error: 0x17ab').name, 'ComboTaken');
    assert.equal(C.programError({logs: ['Program log: AnchorError ... Error Number: 6018.']}).name, 'ManifestMismatch');
    assert.match(C.programError({err: {InstructionError: [0, {Custom: 6057}]}}).text, /price went up/);
    assert.equal(C.programError('Blockhash not found'), null);
    assert.equal(C.ERRORS.length, 66);
    assert.equal(C.programError('Program x failed: custom program error: 0x7f8').name, 'ConstraintDuplicateMutableAccount');
    assert.equal(C.programError({err: {InstructionError: [1, {Custom: 2015}]}}).name, 'ConstraintTokenOwner');
});

test('creator self-mint: same ĐUST account as buyer and payout, pays only the 5% fee', () => {
    const cfg = {program: P, flobitCollection: Keypair.generate().publicKey, dustMint: Keypair.generate().publicKey, treasury: Keypair.generate().publicKey};
    const self = C.funMintIx(cfg, CREATOR, FUB, {minted: 4, payout: CREATOR, unique: false}, [0, 2], 40n);
    assert.equal(self.keys[9].pubkey.toBase58(), self.keys[10].pubkey.toBase58(), 'buyer_token = payout_ata');
    assert.ok(self.keys[9].isWritable && self.keys[10].isWritable && !self.keys[10].isSigner);
    const tx = C.buildV0NoAlt(CREATOR, Keypair.generate().publicKey.toBase58(), [self], C.CU.mint(2));
    assert.ok(C.assertFits(tx) < 700);
    const other = Keypair.generate().publicKey;
    const normal = C.funMintIx(cfg, other, FUB, {minted: 4, payout: CREATOR, unique: false}, [0, 2], 40n);
    assert.notEqual(normal.keys[9].pubkey.toBase58(), normal.keys[10].pubkey.toBase58());
    // program rounding: treasury and burn round down, the creator gets the remainder
    assert.deepEqual(C.mintSplit(4000000000n), {price: 4000000000n, treasury: 100000000n, burned: 100000000n, fee: 200000000n, creator: 3800000000n});
    const odd = C.mintSplit(100000037n);
    assert.equal(odd.treasury, 2500000n);
    assert.equal(odd.creator, 100000037n - 5000000n);
});

test('program data lines are taken only from the FUB program frame', () => {
    const ev = Buffer.concat([C.eventDisc('ManifestOp'), FUB.toBuffer(), Buffer.alloc(8), Buffer.alloc(4), Buffer.from([0, 4]), Buffer.from([1, 0, 0, 0, 9]), Buffer.alloc(32, 7)]);
    const logs = [`Program ${P.toBase58()} invoke [1]`, `Program data: ${ev.toString('base64')}`, 'Program Other111111111111111111111111111111111 invoke [2]',
        `Program data: ${ev.toString('base64')}`, 'Program Other111111111111111111111111111111111 success', `Program ${P.toBase58()} success`];
    const ops = C.manifestOpsFromLogs(logs, P);
    assert.equal(ops.length, 1);
    assert.equal(ops[0].op, 4);
    assert.deepEqual([...ops[0].payload], [9]);
});
