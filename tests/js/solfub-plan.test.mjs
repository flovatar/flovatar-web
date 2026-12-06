// node --test tests/js/solfub-plan.test.mjs — operator sync plan + publish check (resources/js/solfub/plan.mjs).
import test from 'node:test';
import assert from 'node:assert/strict';
import crypto from 'node:crypto';
import {Keypair} from '@solana/web3.js';
import {Buffer} from 'buffer';
import * as C from '../../resources/js/solfub/client.mjs';
import {nextOp, applyOp, planAll, afterOp, verifyPublish, publishBlockers, opLabel} from '../../resources/js/solfub/plan.mjs';
import {committedState} from '../../resources/js/solfub/mock.mjs';

const sha = (s) => crypto.createHash('sha256').update(s).digest('hex');
const svgHash = (n) => sha('svg-' + n);
const item = (draftId, layer, extra = {}) => ({draftId, layer, name: 'Item ' + draftId, size: 1000 + draftId, sha256: svgHash(draftId), price: String(5n * 10n ** 8n),
    ceiling: String(5n * 10n ** 8n), curveBps: 0, cap: 0, large: false, aiAssisted: false, metaJson: '{"n":' + draftId + '}', metaHash: sha('{"n":' + draftId + '}'),
    chainItemId: null, syncedMetaHash: null, ...extra});
const doc = (items, extra = {}) => ({
    draftId: 1, info: {name: 'Orbit Pets', json: '{"d":"x"}', hash: sha('{"d":"x"}')},
    layers: [{key: 'bg', required: true}, {key: 'body', required: true}, {key: 'hat', required: false}],
    namesJson: '{"l":1}', namesHash: sha('{"l":1}'), options: {royaltyBps: 500, unique: true, maxSupply: 300, license: 'holder-commercial'},
    items, synced: {}, ...extra,
});
const creator = Keypair.generate().publicKey;
const island = Keypair.generate().publicKey;
const program = Keypair.generate().publicKey;

/** run the plan the way the CLI does: one op, then re-plan from the new state */
function sync(d, s) {
    const events = [];
    let guard = 0;
    for (let op = nextOp(d, s); op; op = nextOp(d, s)) {
        const before = s.f.seq;
        s = applyOp(s, op);
        if (s.f.seq !== before) { events.push(lastEvent(op, s)); }
        d = afterOp(d, op);
        assert.ok(guard++ < 200, 'converges');
    }
    return {d, s, events};
}
// the ManifestOp event the program would emit: rebuild the payload exactly like applyOp
function lastEvent(op, s) {
    const f = s.f;
    let code, payload, pending = false;
    if (op.kind === 'set_info') { code = C.OP.INFO; payload = C.opPayload.info(op.name, Buffer.from(op.infoHash, 'hex')); }
    if (op.kind === 'set_layers') { code = C.OP.LAYERS; payload = C.opPayload.layers(op.layers.map((l) => ({...l, slot: f.layers.find((x) => x.key === l.key).slot})), Buffer.from(op.namesHash, 'hex')); }
    if (op.kind === 'set_options') { code = C.OP.OPTIONS; payload = C.opPayload.options(op.royaltyBps, op.unique, op.maxSupply, op.license); }
    if (op.kind === 'put' || op.kind === 'replace') { const r = s.records[op.item]; pending = r.state === 2; code = op.kind === 'put' ? C.OP.PUT : C.OP.REPLACE; payload = C.opPayload.item(op.item, r, Buffer.from(op.metaHash, 'hex')); }
    if (op.kind === 'remove') { code = C.OP.REMOVE; payload = C.opPayload.remove(op.item); pending = f.statusCode !== 0; }
    return {op: code, pending, payload, seq: f.seq};
}

test('fresh commit -> full plan: info, layers, options, chunk, puts; then in sync; manifest recomputes', () => {
    const s0 = committedState({program, island, creator, id: 7, vouchers: [1, 0, 0], name: 'Orbit Pets'});
    const d0 = doc([item(1, 'bg'), item(2, 'body'), item(3, 'hat'), item(4, 'body')]);
    const plan = planAll(d0, s0.state);
    // the description hash is zero after commit: set_info always comes first
    assert.deepEqual(plan.ops.map((o) => o.kind), ['set_info', 'set_layers', 'set_options', 'init_chunk', 'put', 'put', 'put', 'put']);
    const s1 = committedState({program, island, creator, id: 7, vouchers: [1, 0, 0], name: 'Other'});
    assert.equal(nextOp(d0, s1.state).kind, 'set_info');
    const {d, s, events} = sync(d0, s1.state);
    assert.equal(nextOp(d, s), null);
    assert.deepEqual(d.items.map((i) => i.chainItemId), [0, 1, 2, 3]);
    const v = verifyPublish(d, s, [...s1.events, ...events]);
    assert.deepEqual(v.problems, []);
    assert.equal(v.manifest, s.f.manifest.toString('hex'));
    assert.deepEqual(publishBlockers(s.f), []);
    assert.ok(opLabel(plan.ops[1]).startsWith('layers'));
});

test('edits after sync: changed price -> replace, deleted -> remove + tombstone reuse, renamed layer names -> set_layers', () => {
    const s1 = committedState({program, island, creator, id: 7, vouchers: [1, 0, 0], name: 'Orbit Pets'});
    let {d, s, events} = sync(doc([item(1, 'bg'), item(2, 'body'), item(3, 'hat')]), s1.state);
    d.items[1].price = String(9n * 10n ** 8n);
    d.items = d.items.filter((i) => i.draftId !== 3);
    d.items.push(item(4, 'hat'));
    d.namesHash = sha('{"l":2}');
    const ops = planAll(d, s).ops.map((o) => o.kind + (o.item !== undefined ? ':' + o.item : ''));
    assert.deepEqual(ops, ['remove:2', 'set_layers', 'replace:1', 'put:2']);
    const r = sync(d, s);
    assert.equal(r.s.records[1].price, 9n * 10n ** 8n);
    assert.equal(r.d.items.find((i) => i.draftId === 4).chainItemId, 2);
    assert.deepEqual(verifyPublish(r.d, r.s, [...s1.events, ...events, ...r.events]).problems, []);
});

test('a dropped layer that still has items is kept until its items move, then dropped', () => {
    const s1 = committedState({program, island, creator, id: 7, vouchers: [1, 0, 0], name: 'Orbit Pets'});
    let {d, s} = sync(doc([item(1, 'bg'), item(2, 'body'), item(3, 'hat')]), s1.state);
    d.layers = [{key: 'bg', required: true}, {key: 'body', required: true}, {key: 'cap', required: false}];
    d.items[2].layer = 'cap';
    const kinds = planAll(d, s).ops.map((o) => o.kind);
    assert.deepEqual(kinds, ['set_layers', 'replace', 'set_layers']);
    const r = sync(d, s);
    assert.deepEqual(r.s.f.layers.map((l) => l.key), ['bg', 'body', 'cap']);
});

test('verifyPublish catches a chain that differs from the draft and a forged event', () => {
    const s1 = committedState({program, island, creator, id: 7, vouchers: [1, 0, 0], name: 'Orbit Pets'});
    const {d, s, events} = sync(doc([item(1, 'bg'), item(2, 'body')]), s1.state);
    const tampered = {...d, items: d.items.map((i, k) => (k === 0 ? {...i, sha256: svgHash(99)} : i))};
    assert.match(verifyPublish(tampered, s, [...s1.events, ...events]).problems.join(' '), /not in sync/);
    const meta = {...d, items: d.items.map((i, k) => (k === 1 ? {...i, metaHash: sha('other')} : i))};
    assert.match(verifyPublish(meta, s, [...s1.events, ...events]).problems.join(' '), /signed name\/description/);
    const forged = [...s1.events, ...events];
    forged[3] = {...forged[3], payload: Buffer.concat([forged[3].payload.subarray(0, 4), Buffer.alloc(forged[3].payload.length - 4)])};
    assert.match(verifyPublish(d, s, forged).problems.join(' '), /does not match/);
});

test('after publish: only staged additions, live items never change', () => {
    const s1 = committedState({program, island, creator, id: 7, vouchers: [1, 0, 0], name: 'Orbit Pets'});
    let {d, s} = sync(doc([item(1, 'bg'), item(2, 'body')]), s1.state);
    s = {...s, f: {...s.f, statusCode: 1, status: 'open'}};
    d.items[0].price = String(1n * 10n ** 8n); // a live item: ignored (cannot change)
    d.items.push(item(5, 'body'));
    d.info = {name: 'Renamed', json: '{}', hash: sha('{}')}; // structure is frozen after publish
    const ops = planAll(d, s).ops;
    assert.deepEqual(ops.map((o) => o.kind), ['put']);
    const after = applyOp(s, ops[0]);
    assert.equal(after.records[2].state, 2);
    assert.equal(after.f.staged, 1);
    assert.notEqual(after.f.pending.toString('hex'), '0'.repeat(64));
});

test('blockers: empty FUB and an empty required layer', () => {
    const s1 = committedState({program, island, creator, id: 7, vouchers: [1, 0, 0], name: 'Orbit Pets'});
    assert.match(publishBlockers(s1.state.f).join(' '), /at least one layer/);
    const {s} = sync(doc([item(1, 'bg')]), s1.state);
    assert.match(publishBlockers(s.f).join(' '), /"body" is required/);
});

test('no free slots is reported instead of looping', () => {
    const s1 = committedState({program, island, creator, id: 7, vouchers: [1, 0, 0], name: 'Orbit Pets'});
    const many = [...Array(26).keys()].map((k) => item(k + 1, 'bg'));
    assert.throws(() => planAll(doc(many), s1.state), /No free item slots/);
});
