// Operator sync plan for the Solana FUB (docs/SOLANA-FUB.md §Operator). Pure functions shared by the operator CLI
// (bin/solfub-operator.mjs), the publish check on the page and the ?mock=1 demo chain:
//
//   nextOp(doc, state)    the next operator instruction that brings the chain closer to the draft (null = in sync)
//   applyOp(state, op)    the same state change the program makes (incl. the manifest chain), for dry runs and the demo
//   planAll(doc, state)   every op until in sync (dry run)
//   verifyPublish(...)    the creator's check before signing: chain == draft, manifest recomputed from events
//
// `doc` = the operator draft document served by the site (GET /api/solfub/operator/drafts/{id}, see
// App\Services\SolFub\OperatorDoc): exact JSON strings + their sha256 for the off-chain texts the manifest signs.
// `state` = {fub: FubState address, f: decodeFub(...), records: [ItemRecord...] (id = index), chunks: initialized chunk count}.
import {Buffer} from 'buffer';
import {PublicKey} from '@solana/web3.js';
import * as C from './client.mjs';

const hx = (b) => Buffer.from(b).toString('hex');
const sameRecord = (a, b) => C.encodeRecord(a).equals(C.encodeRecord(b));

/** Desired 68-byte record of a draft item in `state` (layer slot from the chain's layers). null if the layer is not on chain yet. */
export function desiredRecord(it, f, recState) {
    const layer = f.layers.find((l) => l.key === it.layer);
    if (!layer) { return null; }
    return C.recordFromInput(inputOf(it, layer.slot), recState);
}
export function inputOf(it, slot) {
    return {layer: slot, size: it.size, sha256: Buffer.from(it.sha256, 'hex'), price: BigInt(it.price), ceiling: BigInt(it.ceiling || it.price),
        curveBps: it.curveBps || 0, cap: it.cap || 0, large: !!it.large, aiAssisted: !!it.aiAssisted};
}

function layerTarget(doc, f) {
    const want = doc.layers.map((l) => ({key: l.key, required: !!l.required}));
    // a layer the draft dropped but that still holds items on chain stays (at the back of the list) until they move/go
    for (const l of f.layers) {
        if (l.count > 0 && !want.some((x) => x.key === l.key)) { want.push({key: l.key, required: false}); }
    }
    return want;
}
const layersEqual = (a, b) => a.length === b.length && a.every((x, i) => x.key === b[i].key && !!x.required === !!b[i].required);

/** The next operator op, or null when the chain matches the draft. Throws for drafts the chain can never take. */
export function nextOp(doc, state) {
    const {f, records} = state;
    if (f.statusCode === 3) { return null; }
    const published = f.statusCode !== 0;
    const byChainId = new Map(doc.items.filter((i) => i.chainItemId !== null && i.chainItemId !== undefined).map((i) => [Number(i.chainItemId), i]));
    // 1. removals (draft deleted the item) — never live items
    for (let id = 0; id < records.length; id++) {
        const r = records[id];
        if (r.state === 3 || C.isLive(f, r) || byChainId.has(id)) { continue; }
        return {kind: 'remove', item: id};
    }
    if (!published) {
        if (f.name !== doc.info.name || hx(f.infoHash) !== doc.info.hash) { return {kind: 'set_info', name: doc.info.name, infoHash: doc.info.hash}; }
        const target = layerTarget(doc, f);
        const chainLayers = f.layers.map((l) => ({key: l.key, required: l.required}));
        if (!layersEqual(target, chainLayers) || (doc.namesHash !== (doc.synced || {}).namesHash && layersEqual(target, doc.layers))) {
            return {kind: 'set_layers', layers: target, namesHash: layersEqual(target, doc.layers) ? doc.namesHash : (doc.synced || {}).namesHash || doc.namesHash};
        }
        const o = doc.options;
        const maxSupply = Math.min(o.maxSupply || f.mintCap, f.mintCap);
        if (f.royaltyBps !== o.royaltyBps || f.unique !== !!o.unique || f.maxSupply !== maxSupply || f.license !== o.license) {
            return {kind: 'set_options', royaltyBps: o.royaltyBps, unique: !!o.unique, maxSupply, license: o.license};
        }
    }
    // 2. changed items (draft before publish, staged after)
    for (const [id, it] of byChainId) {
        const r = records[id];
        if (!r || r.state === 3) { continue; } // handled as new below
        const want = desiredRecord(it, f, r.state);
        if (!want) { continue; } // its layer arrives with a later set_layers
        want.minted = r.minted;
        if (sameRecord(want, r) && it.metaHash === it.syncedMetaHash) { continue; }
        if (C.isLive(f, r)) { continue; } // live items never change (reported by verifyPublish/driftOf)
        return {kind: 'replace', item: id, draftItemId: it.draftId, input: it, metaHash: it.metaHash};
    }
    // 3. new items
    for (const it of doc.items) {
        const known = it.chainItemId !== null && it.chainItemId !== undefined && records[Number(it.chainItemId)] && records[Number(it.chainItemId)].state !== 3;
        if (known) { continue; }
        if (!f.layers.some((l) => l.key === it.layer)) { continue; }
        if (f.items >= f.slots) { throw new Error('No free item slots left on chain for "' + it.name + '"'); }
        const tomb = records.findIndex((r) => r.state === 3);
        const id = tomb >= 0 ? tomb : f.nextItem;
        const chunk = Math.floor(id / C.ITEMS_PER_CHUNK);
        if (chunk >= (state.chunks || 0)) { return {kind: 'init_chunk', chunk}; }
        return {kind: 'put', item: id, draftItemId: it.draftId, input: it, metaHash: it.metaHash};
    }
    return null;
}

/** The program's state change for `op` (lib.rs), including the manifest chain. Returns a new state. */
export function applyOp(state, op) {
    const s = {fub: state.fub, chunks: state.chunks || 0, records: state.records.map((r) => ({...r, sha256: Buffer.from(r.sha256)})),
        f: {...state.f, layers: state.f.layers.map((l) => ({...l})), manifest: Buffer.from(state.f.manifest), pending: Buffer.from(state.f.pending)}};
    const f = s.f;
    const published = f.statusCode !== 0;
    const extend = (pending, code, payload) => {
        const prev = pending && !f.pending.equals(Buffer.alloc(32)) ? f.pending : f.manifest;
        const h = C.chain(prev, code, payload);
        if (pending) { f.pending = h; } else { f.manifest = h; }
        f.seq += 1;
    };
    const bySlot = (slot) => f.layers.find((l) => l.slot === slot);
    switch (op.kind) {
    case 'init_chunk': s.chunks = Math.max(s.chunks, op.chunk + 1); return s;
    case 'set_info':
        f.name = op.name; f.infoHash = Buffer.from(op.infoHash, 'hex');
        extend(false, C.OP.INFO, C.opPayload.info(op.name, f.infoHash));
        return s;
    case 'set_layers': {
        const old = f.layers;
        const used = new Set();
        const next = [];
        const payloadLayers = [];
        op.layers.forEach((spec, z) => {
            let l = old.find((x) => x.key === spec.key);
            const kind = spec.required ? 1 : 2;
            if (!l) {
                const taken = new Set([...old.filter((x) => op.layers.some((y) => y.key === x.key)).map((x) => x.slot), ...used]);
                let slot = 0;
                while (taken.has(slot)) { slot++; }
                l = {slot, key: spec.key, kind, required: spec.required, z, count: 0, maxSize: 0};
            }
            used.add(l.slot);
            next.push({...l, kind, required: !!spec.required, z});
            payloadLayers.push({key: spec.key, required: !!spec.required, slot: l.slot});
        });
        for (const l of old) { if (!op.layers.some((x) => x.key === l.key) && l.count > 0) { throw new Error('LayerHasItems'); } }
        f.layers = next.sort((a, b) => a.z - b.z);
        f.layerCount = next.length;
        extend(false, C.OP.LAYERS, C.opPayload.layers(payloadLayers, Buffer.from(op.namesHash, 'hex')));
        return s;
    }
    case 'set_options':
        Object.assign(f, {royaltyBps: op.royaltyBps, unique: op.unique, maxSupply: op.maxSupply, license: op.license});
        extend(false, C.OP.OPTIONS, C.opPayload.options(op.royaltyBps, op.unique, op.maxSupply, op.license));
        return s;
    case 'put': case 'replace': {
        const layer = f.layers.find((l) => l.key === op.input.layer);
        const rec = C.recordFromInput(inputOf(op.input, layer.slot), op.kind === 'put' ? (published ? 2 : 0) : s.records[op.item].state);
        if (op.kind === 'replace') {
            const old = s.records[op.item];
            const ol = bySlot(old.layer); if (ol) { ol.count -= 1; }
            if (old.flags & 1) { f.largeItems -= 1; }
            rec.minted = old.minted;
        } else if (op.item === f.nextItem) {
            f.nextItem += 1;
        } else {
            f.tombstones -= 1;
        }
        s.records[op.item] = rec;
        layer.count += 1;
        layer.maxSize = Math.max(layer.maxSize, rec.size);
        if (rec.flags & 1) { f.largeItems += 1; }
        if (op.kind === 'put') { f.items += 1; if (published) { f.staged += 1; } }
        extend(rec.state === 2, op.kind === 'put' ? C.OP.PUT : C.OP.REPLACE, C.opPayload.item(op.item, rec, Buffer.from(op.metaHash, 'hex')));
        return s;
    }
    case 'remove': {
        const r = s.records[op.item];
        const l = bySlot(r.layer); if (l) { l.count -= 1; }
        if (r.flags & 1) { f.largeItems -= 1; }
        const staged = r.state === 2;
        r.state = 3;
        f.items -= 1; f.tombstones += 1;
        if (staged) { f.staged -= 1; }
        extend(staged, C.OP.REMOVE, C.opPayload.remove(op.item));
        return s;
    }
    default: throw new Error('unknown op ' + op.kind);
    }
}

/** Every op until the chain matches the draft (bounded). Returns {ops, state, manifest}. */
export function planAll(doc, state, max = 2000) {
    let s = state;
    let d = JSON.parse(JSON.stringify(doc));
    const ops = [];
    for (let i = 0; i < max; i++) {
        const op = nextOp(d, s);
        if (!op) { return {ops, state: s, manifest: hx(s.f.manifest), pending: hx(s.f.pending)}; }
        ops.push(op);
        s = applyOp(s, op);
        d = afterOp(d, op);
    }
    throw new Error('plan did not converge');
}

/** What the site records after an op landed (the operator CLI reports the same): chain ids + synced hashes. */
export function afterOp(doc, op) {
    const d = {...doc, items: doc.items.map((i) => ({...i})), synced: {...(doc.synced || {})}};
    if (op.kind === 'put' || op.kind === 'replace') {
        const it = d.items.find((i) => i.draftId === op.draftItemId);
        if (it) { it.chainItemId = op.item; it.syncedMetaHash = op.metaHash; }
    }
    if (op.kind === 'set_layers' && op.namesHash === doc.namesHash) { d.synced.namesHash = op.namesHash; }
    return d;
}

/** Human summary of an op (operator CLI output, studio sync log). */
export function opLabel(op) {
    switch (op.kind) {
    case 'init_chunk': return 'prepare item chunk ' + op.chunk;
    case 'set_info': return 'name + description';
    case 'set_layers': return 'layers: ' + op.layers.map((l) => l.key).join(', ');
    case 'set_options': return 'options (royalty ' + (op.royaltyBps / 100) + ' %, ' + (op.unique ? 'unique' : 'repeatable') + ', max ' + op.maxSupply + ')';
    case 'put': return 'add item #' + op.item + ' (' + op.input.name + ')';
    case 'replace': return 'update item #' + op.item + ' (' + op.input.name + ')';
    case 'remove': return 'remove item #' + op.item;
    default: return op.kind;
    }
}

/**
 * The creator's check before signing publish (or the additions):
 *  - the manifest recomputed from the program's ManifestOp events (genesis -> ...) equals the account's manifest/pending,
 *  - the chain state matches the draft (no op left),
 *  - the latest off-chain hashes the chain signed (item meta, layer names, info) are the draft's.
 * events = ManifestOp events of this FUB in chain order (decodeManifestOp output).
 * Returns {ok, problems: [text], manifest, pending, ops: [{seq, label}]}
 */
export function verifyPublish(doc, state, events) {
    const {f} = state;
    const problems = [];
    const m = new C.ManifestChain(new PublicKey(state.fub), f.id, f.creator);
    const lastMeta = new Map();
    let lastNames = null;
    let lastInfo = null;
    const ops = [];
    try {
        for (const e of events) {
            m.feed(e);
            const d = C.describeOp(e.op, e.payload);
            if (d.op === 'put' || d.op === 'replace') { lastMeta.set(d.item, d.metaHash); }
            if (d.op === 'remove') { lastMeta.delete(d.item); }
            if (d.op === 'layers') { lastNames = d.namesHash; }
            if (d.op === 'info') { lastInfo = d.infoHash; }
            ops.push({seq: e.seq, pending: e.pending, ...d});
        }
    } catch (e) {
        problems.push('The manifest events do not recompute: ' + e.message);
    }
    if (!m.manifest.equals(Buffer.from(f.manifest))) { problems.push('The manifest on chain does not match the one rebuilt from its events.'); }
    if (!Buffer.from(f.pending).equals(Buffer.alloc(32)) && !m.pending.equals(Buffer.from(f.pending))) { problems.push('The pending additions hash does not match its events.'); }
    let next = null;
    try { next = nextOp(doc, state); } catch (e) { problems.push(e.message); }
    if (next) { problems.push('The chain is not in sync with your draft yet (' + opLabel(next) + ').'); }
    for (const it of doc.items) {
        if (it.chainItemId === null || it.chainItemId === undefined) { continue; }
        if (lastMeta.get(Number(it.chainItemId)) !== it.metaHash) { problems.push('Item "' + it.name + '": the signed name/description on chain differ from your draft.'); }
    }
    if (f.statusCode === 0) {
        if (lastNames !== null && lastNames !== doc.namesHash) { problems.push('The layer names on chain differ from your draft.'); }
        if (lastInfo !== null && lastInfo !== doc.info.hash) { problems.push('The description on chain differs from your draft.'); }
    }
    return {ok: problems.length === 0, problems, manifest: hx(m.manifest), pending: hx(m.pending), ops};
}

/** Publish blockers the program would raise (EmptyFub, RequiredLayerEmpty, ComposedTooLarge, Suspended, status). */
export function publishBlockers(f) {
    const out = [];
    if (f.statusCode !== 0) { out.push('This FUB is already published.'); }
    if (f.suspended) { out.push('This FUB is suspended.'); }
    if (!f.layerCount || !f.items) { out.push('A FUB needs at least one layer and one item on chain.'); }
    for (const l of f.layers) { if (l.required && l.count === 0) { out.push('Layer "' + l.key + '" is required but has no items on chain.'); } }
    if (C.heaviest(f) > C.composedCap(f)) { out.push('The heaviest F.U.N. is over the size budget of this tier.'); }
    return out;
}
