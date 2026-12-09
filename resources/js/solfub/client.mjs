// Solana FUB program client for the browser and node (docs/SOLANA-FUB.md). A port of the program repo's
// scripts/fub/client.ts (hand-written Borsh, no Anchor runtime), checked byte for byte against the program's
// cross-language vectors in tests/js/solfub-client.test.mjs. Every function takes the program id explicitly: the page
// gets it from the site configuration (window.SOLFUB.programId), never from a default baked in here.
//
// Wallet rule: every creator/buyer transaction is a plain v0 transaction WITHOUT an address lookup table, <= 1,232 B
// (buildV0NoAlt + assertFits).
import {PublicKey, SystemProgram, TransactionInstruction, TransactionMessage, VersionedTransaction, ComputeBudgetProgram} from '@solana/web3.js';
import {Buffer} from 'buffer';
import {sha256 as sha256raw, hex} from './sha256.mjs';

export const MPL_CORE_ID = new PublicKey('CoREENxT6tW1HoK8ypY1SxRMZTcVPm7R94rH4PZNhX7d');
export const TOKEN_2022_ID = new PublicKey('TokenzQdBNbLqP5VEhdkAS6EPFLC1PHnBqCXEpPxuEb');
export const ATA_PROGRAM_ID = new PublicKey('ATokenGPvbdGVxr1b2hvZbsiqW5xWH25efTNsLJA8knL');
export const DEVNET_GENESIS = 'EtWTRABZaYq6iMfeYKouRu166VU2xqa1wcaWoxPkrZBG';
export const MAINNET_GENESIS = '5eykt4UsFv8P8NJdTREpY1vzqKqZKvdpKuc147dw2N9d';
export const TX_LIMIT = 1232;

export const OP = {COMMIT: 1, ISLAND: 2, ABSORB: 3, INFO: 4, LAYERS: 5, OPTIONS: 6, PUT: 7, REPLACE: 8, REMOVE: 9, ROYALTY: 10};
export const OP_NAME = {1: 'commit', 2: 'island', 3: 'absorb', 4: 'info', 5: 'layers', 6: 'options', 7: 'put', 8: 'replace', 9: 'remove', 10: 'royalty'};
export const STATUS = ['building', 'open', 'paused', 'closed'];
export const TIER = ['common', 'epic', 'legendary'];
export const ITEM_STATE = ['draft', 'live', 'staged', 'removed'];
export const ITEMS_PER_CHUNK = 128;
export const ITEMS_HEADER_LEN = 44;
export const ITEM_RECORD_LEN = 68;
export const PAUSE = {COMMIT: 1, UPLOAD: 2, PUBLISH: 4, MINT: 8, TANK: 16};
/** Program constants (state.rs) the page shows before anything is on chain. */
export const LIMITS = {
    slotsPerVoucher: [25, 125, 625], mintsPerVoucher: [500, 2500, 12500], maxLayers: [8, 12, 16], largeItems: [3, 10, 30],
    composedCap: [120000, 200000, 300000], itemMin: 8, itemMax: 32768, largeItemMax: 65536, wrapperBase: 97, wrapperPerLayer: 48,
    maxVouchers: 30, maxRoyaltyBps: 1000, maxCurveBps: 1000, minPriceDust: 1, maxPriceDust: 10000000, maxCeilingDust: 100000000,
    maxPicks: 16, nameMax: 40, licenseMax: 40, keyMax: 16, commitVouchersPerTx: 15, absorbVouchersPerTx: 25,
};

// ---------------------------------------------------------------- bytes
export const sha256 = (...parts) => Buffer.from(sha256raw(Buffer.concat(parts.map((p) => Buffer.from(p)))));
const u8 = (x) => Buffer.from([x]);
const u16 = (x) => { const b = Buffer.alloc(2); b.writeUInt16LE(x); return b; };
const u32 = (x) => { const b = Buffer.alloc(4); b.writeUInt32LE(x); return b; };
const u64 = (x) => { const b = Buffer.alloc(8); b.writeBigUInt64LE(BigInt(x)); return b; };
const bool = (x) => u8(x ? 1 : 0);
const borshStr = (s) => { const b = Buffer.from(s, 'utf8'); return Buffer.concat([u32(b.length), b]); };
const shortStr = (s) => { const b = Buffer.from(s, 'utf8'); return Buffer.concat([u8(b.length), b]); };
const disc = (ns, name) => sha256(Buffer.from(`${ns}:${name}`)).subarray(0, 8);
export const ixDisc = (name) => disc('global', name);
export const accountDisc = (name) => disc('account', name);
export const eventDisc = (name) => disc('event', name);
export const toHex = (b) => hex(b);
export const pk = (x) => (x instanceof PublicKey ? x : new PublicKey(x));

// ---------------------------------------------------------------- PDAs
const pda = (seeds, program) => PublicKey.findProgramAddressSync(seeds, pk(program))[0];
export const configPda = (p) => pda([Buffer.from('fub_config')], p);
export const authorityPda = (p) => pda([Buffer.from('fub_authority')], p);
/** FUB account = ["fub", island asset]: one FUB per island, derivable from the island. */
export const fubPda = (island, p) => pda([Buffer.from('fub'), pk(island).toBuffer()], p);
export const chunkPda = (fub, chunk, p) => pda([Buffer.from('fubitems'), pk(fub).toBuffer(), u16(chunk)], p);
export const collectionPda = (fub, p) => pda([Buffer.from('funcoll'), pk(fub).toBuffer()], p);
export const funPda = (fub, serial, p) => pda([Buffer.from('fun'), pk(fub).toBuffer(), u32(serial)], p);
export const comboHash = (picks) => sha256(Buffer.concat(picks.map(u32)));
export const comboPda = (fub, picks, p) => pda([Buffer.from('combo'), pk(fub).toBuffer(), comboHash(picks)], p);
export const ata = (owner, mint) => PublicKey.findProgramAddressSync([pk(owner).toBuffer(), TOKEN_2022_ID.toBuffer(), pk(mint).toBuffer()], ATA_PROGRAM_ID)[0];
/** islands program: ["istate", island asset] */
export const islandStatePda = (island, islandsProgram) => pda([Buffer.from('istate'), pk(island).toBuffer()], islandsProgram);
export const islandsConfigPda = (islandsProgram) => pda([Buffer.from('config')], islandsProgram);

// ---------------------------------------------------------------- item records (68 B)
export const encodeItemInput = (i) =>
    Buffer.concat([u8(i.layer), u32(i.size), Buffer.from(i.sha256), u64(i.price), u64(i.ceiling), u16(i.curveBps), u32(i.cap), bool(i.large), bool(i.aiAssisted)]);
export const recordFromInput = (i, state) => ({
    layer: i.layer, state, flags: (i.large ? 1 : 0) | (i.aiAssisted ? 2 : 0), size: i.size, sha256: Buffer.from(i.sha256), price: BigInt(i.price),
    ceiling: i.curveBps > 0 ? BigInt(i.ceiling) : BigInt(i.price), curveBps: i.curveBps, cap: i.cap, minted: 0,
});
export const encodeRecord = (r) =>
    Buffer.concat([u8(r.layer), u8(r.state), u8(r.flags), u8(0), u32(r.size), Buffer.from(r.sha256), u64(r.price), u64(r.ceiling), u16(r.curveBps), u16(0), u32(r.cap), u32(r.minted)]);
export function decodeRecord(b, o = 0) {
    return {
        layer: b[o], state: b[o + 1], flags: b[o + 2], size: b.readUInt32LE(o + 4), sha256: Buffer.from(b.subarray(o + 8, o + 40)),
        price: b.readBigUInt64LE(o + 40), ceiling: b.readBigUInt64LE(o + 48), curveBps: b.readUInt16LE(o + 56), cap: b.readUInt32LE(o + 60), minted: b.readUInt32LE(o + 64),
    };
}

// ---------------------------------------------------------------- manifest chain
export const genesis = (fub, id, creator) => sha256(Buffer.from('FUBSOL1'), pk(fub).toBuffer(), u64(id), pk(creator).toBuffer());
export const chain = (prev, op, payload) => sha256(prev, u8(op), payload);
export const opPayload = {
    commit: (n, counts, slots, mintCap, name) => Buffer.concat([u8(n), Buffer.from(counts), u32(slots), u32(mintCap), shortStr(name)]),
    island: (island) => pk(island).toBuffer(),
    absorb: (added, counts, slots, mintCap) => Buffer.concat([u8(added), Buffer.from(counts), u32(slots), u32(mintCap)]),
    info: (name, infoHash) => Buffer.concat([shortStr(name), Buffer.from(infoHash)]),
    /** layers in z order with the slot id the program assigned */
    layers: (layers, namesHash) => Buffer.concat([u8(layers.length), ...layers.map((l) => Buffer.concat([shortStr(l.key), u8(l.required ? 1 : 2), u8(l.slot)])), Buffer.from(namesHash)]),
    options: (royaltyBps, unique, maxSupply, license) => Buffer.concat([u16(royaltyBps), bool(unique), u32(maxSupply), shortStr(license)]),
    item: (item, rec, metaHash) => Buffer.concat([u32(item), encodeRecord(rec), Buffer.from(metaHash)]),
    remove: (item) => u32(item),
    royalty: (bps) => u16(bps),
};

/** Recompute the draft + pending chains from ManifestOp events (what the public audit does). */
export class ManifestChain {
    constructor(fub, id, creator) { this.manifest = genesis(fub, id, creator); this.pending = Buffer.alloc(32); }
    feed(e) {
        const prev = e.pending && !this.pending.equals(Buffer.alloc(32)) ? this.pending : this.manifest;
        const h = chain(prev, e.op, e.payload);
        if (e.hash && !h.equals(Buffer.from(e.hash))) { throw new Error(`manifest op ${e.op} does not recompute`); }
        if (e.pending) { this.pending = h; } else { this.manifest = h; }
        return h;
    }
    additionsCommitted() { this.pending = Buffer.alloc(32); }
}

/** A ManifestOp payload in words (what the creator is about to sign). */
export function describeOp(op, payload) {
    const p = Buffer.from(payload);
    const str = (o) => { const n = p[o]; return [p.subarray(o + 1, o + 1 + n).toString('utf8'), o + 1 + n]; };
    switch (op) {
    case OP.COMMIT: { const [name] = str(12); return {op: 'commit', vouchers: p[0], counts: [p[1], p[2], p[3]], slots: p.readUInt32LE(4), mintCap: p.readUInt32LE(8), name}; }
    case OP.ISLAND: return {op: 'island', island: new PublicKey(p.subarray(0, 32)).toBase58()};
    case OP.ABSORB: return {op: 'absorb', added: p[0], counts: [p[1], p[2], p[3]], slots: p.readUInt32LE(4), mintCap: p.readUInt32LE(8)};
    case OP.INFO: { const [name, o] = str(0); return {op: 'info', name, infoHash: hex(p.subarray(o, o + 32))}; }
    case OP.LAYERS: {
        const n = p[0]; let o = 1; const layers = [];
        for (let i = 0; i < n; i++) { const [key, o2] = str(o); layers.push({key, required: p[o2] === 1, slot: p[o2 + 1]}); o = o2 + 2; }
        return {op: 'layers', layers, namesHash: hex(p.subarray(o, o + 32))};
    }
    case OP.OPTIONS: { const [license] = str(7); return {op: 'options', royaltyBps: p.readUInt16LE(0), unique: p[2] === 1, maxSupply: p.readUInt32LE(3), license}; }
    case OP.PUT: case OP.REPLACE: {
        const r = decodeRecord(p, 4);
        return {op: OP_NAME[op], item: p.readUInt32LE(0), layer: r.layer, state: ITEM_STATE[r.state], size: r.size, sha256: hex(r.sha256), price: r.price, ceiling: r.ceiling,
            curveBps: r.curveBps, cap: r.cap, large: !!(r.flags & 1), aiAssisted: !!(r.flags & 2), metaHash: hex(p.subarray(72, 104))};
    }
    case OP.REMOVE: return {op: 'remove', item: p.readUInt32LE(0)};
    case OP.ROYALTY: return {op: 'royalty', royaltyBps: p.readUInt16LE(0)};
    default: return {op: 'unknown', code: op};
    }
}

// ---------------------------------------------------------------- events
export function decodeManifestOp(data) {
    const d = Buffer.from(data);
    if (d.length < 8 || !d.subarray(0, 8).equals(eventDisc('ManifestOp'))) { return null; }
    let o = 8;
    const fub = new PublicKey(d.subarray(o, o + 32)); o += 32;
    const id = d.readBigUInt64LE(o); o += 8;
    const seq = d.readUInt32LE(o); o += 4;
    const pending = d[o] === 1; o += 1;
    const op = d[o]; o += 1;
    const n = d.readUInt32LE(o); o += 4;
    const payload = Buffer.from(d.subarray(o, o + n)); o += n;
    const hash = Buffer.from(d.subarray(o, o + 32));
    return {fub, id, seq, pending, op, payload, hash};
}
/** "Program data: <base64>" lines of a confirmed tx -> ManifestOp events. Only lines emitted inside `program` count. */
export function manifestOpsFromLogs(logs, program) {
    return programDataLines(logs, program).map((b) => decodeManifestOp(b)).filter(Boolean);
}
/** base64 "Program data:" payloads emitted while `program` is the innermost running program (invoke depth tracking). */
export function programDataLines(logs, program) {
    const want = program ? pk(program).toBase58() : null;
    const stack = [];
    const out = [];
    for (const l of logs || []) {
        let m;
        if ((m = /^Program (\w+) invoke \[\d+\]$/.exec(l))) { stack.push(m[1]); continue; }
        if ((m = /^Program (\w+) (success|failed)/.exec(l))) { stack.pop(); continue; }
        if (l.startsWith('Program data: ') && (!want || stack[stack.length - 1] === want)) { out.push(Buffer.from(l.slice(14), 'base64')); }
    }
    return out;
}

// ---------------------------------------------------------------- accounts
/** FubState Borsh layout. Fixed header offsets: version @8, status @11, id @16, island @24, creator @56, payout @88. */
export function decodeFub(data) {
    const d = Buffer.from(data);
    if (!d.subarray(0, 8).equals(accountDisc('FubState'))) { throw new Error('not a FubState account'); }
    let o = 8;
    const r8 = () => d[o++];
    const r16 = () => { const v = d.readUInt16LE(o); o += 2; return v; };
    const r32 = () => { const v = d.readUInt32LE(o); o += 4; return v; };
    const r64 = () => { const v = d.readBigUInt64LE(o); o += 8; return v; };
    const ri64 = () => { const v = d.readBigInt64LE(o); o += 8; return v; };
    const rk = () => { const v = new PublicKey(d.subarray(o, o + 32)); o += 32; return v; };
    const rb = (n) => { const v = Buffer.from(d.subarray(o, o + n)); o += n; return v; };
    const rs = () => { const n = r32(); return rb(n).toString('utf8'); };
    const version = r8(); r8(); r8();
    const statusCode = r8(); const status = STATUS[statusCode]; const suspended = r8() === 1; const tierCode = r8(); const tier = TIER[tierCode]; const unique = r8() === 1; const layerCount = r8();
    const id = r64(); const island = rk(); const creator = rk(); const payout = rk();
    const slots = r32(), mintCap = r32(), maxSupply = r32(), minted = r32();
    const vouchers = r8(); const voucherCounts = [r8(), r8(), r8()];
    const royaltyBps = r16(), largeItems = r16();
    const items = r32(), nextItem = r32(), tombstones = r32(); const staged = r16(); const seq = r32();
    const manifest = rb(32), pending = rb(32), tosHash = rb(32), infoHash = rb(32);
    const createdAt = ri64(), publishedAt = ri64();
    const layers = [];
    for (let slot = 0; slot < 16; slot++) {
        const key = rb(16); const keyLen = r8(); const kind = r8(); const z = r8(); const count = r16(); const maxSize = r32();
        if (kind !== 0) { layers.push({slot, key: key.subarray(0, keyLen).toString('utf8'), kind, required: kind === 1, z, count, maxSize}); }
    }
    layers.sort((a, b) => a.z - b.z);
    const name = rs(); const license = rs();
    return {version, status, statusCode, suspended, tier, tierCode, unique, layerCount, id, island, creator, payout, slots, mintCap, maxSupply, minted, vouchers, voucherCounts,
        royaltyBps, largeItems, items, nextItem, tombstones, staged, seq, manifest, pending, tosHash, infoHash, createdAt, publishedAt, layers, name, license};
}
/** Heaviest composition the program allows = sum of per-layer max item bytes + wrapper (check_composed). */
export const heaviest = (f) => f.layers.reduce((s, l) => s + l.maxSize, 0) + LIMITS.wrapperBase + LIMITS.wrapperPerLayer * f.layerCount;
export const composedCap = (f) => LIMITS.composedCap[f.tierCode ?? TIER.indexOf(f.tier)];
export const isLive = (f, r) => r.state === 1 || (r.state === 0 && f.statusCode !== 0);

/** Items of one chunk account. */
export function decodeChunk(data) {
    const d = Buffer.from(data);
    const len = d.readUInt16LE(42);
    const out = [];
    for (let s = 0; s < len; s++) { out.push(decodeRecord(d, ITEMS_HEADER_LEN + s * ITEM_RECORD_LEN)); }
    return out;
}

export function decodeConfig(data) {
    const d = Buffer.from(data);
    if (!d.subarray(0, 8).equals(accountDisc('FubConfig'))) { throw new Error('not a FubConfig account'); }
    let o = 8;
    const version = d[o]; const paused = d[o + 3]; const dustDecimals = d[o + 4]; o += 5;
    const k = () => { const v = new PublicKey(d.subarray(o, o + 32)); o += 32; return v; };
    const q = () => { const v = d.readBigUInt64LE(o); o += 8; return v; };
    const admin = k(), treasury = k(), dustMint = k(), flobitCollection = k();
    const voucherTemplates = [q(), q(), q()];
    const islandProgram = k();
    const islandDisc = Buffer.from(d.subarray(o, o + 8)); o += 8;
    const versionOffset = d.readUInt16LE(o); o += 2; const minVersion = d[o++]; const assetOffset = d.readUInt16LE(o); o += 2; const attachCpi = d[o++] === 1;
    const operators = [k(), k(), k(), k()].filter((x) => !x.equals(PublicKey.default));
    const tankMin = q(), tankMax = q(), fubCount = q();
    const n = d.readUInt32LE(o); o += 4;
    const uriBase = d.subarray(o, o + n).toString('utf8');
    return {version, paused, dustDecimals, admin, treasury, dustMint, flobitCollection, voucherTemplates, islandProgram,
        islandLayout: {disc: islandDisc, versionOffset, minVersion, assetOffset, attachCpi}, operators, tankMin, tankMax, fubCount, uriBase};
}

/** Islands program config: only the fields the FUB page needs (island collection, FUB authority, building templates). */
export function decodeIslandsConfig(data) {
    const d = Buffer.from(data);
    if (!d.subarray(0, 8).equals(accountDisc('IslandConfig'))) { throw new Error('not an IslandConfig account'); }
    const key = (o) => new PublicKey(d.subarray(o, o + 32));
    // 8 disc | version + 3 bumps | admin 32 | paused u16 | vouchers_locked u8 | voucher_collection 32 | flovatar_program 32 | deed_templates 3 x u64
    return {islandCollection: key(135), fubAuthority: key(167), fubBuilding: [d.readUInt32LE(199), d.readUInt32LE(203), d.readUInt32LE(207)]};
}

/**
 * Metaplex Core asset (BaseAssetV1 + Attributes plugin), zero-copy like the program's core_view.rs.
 * Returns null for anything that is not an AssetV1.
 */
export function decodeCoreAsset(data) {
    const d = Buffer.from(data);
    if (d.length < 34 || d[0] !== 1) { return null; }
    const owner = new PublicKey(d.subarray(1, 33));
    const uaKind = d[33];
    let o;
    let ua = null;
    if (uaKind === 0) { o = 34; } else if (uaKind === 1 || uaKind === 2) { if (d.length < 66) { return null; } ua = new PublicKey(d.subarray(34, 66)); o = 66; } else { return null; }
    const str = () => { if (o + 4 > d.length) { throw new Error('short'); } const n = d.readUInt32LE(o); const s = d.subarray(o + 4, o + 4 + n).toString('utf8'); o += 4 + n; return s; };
    let name, uri;
    try { name = str(); uri = str(); } catch (e) { return null; }
    if (d[o] === 0) { o += 1; } else if (d[o] === 1) { o += 9; } else { return null; }
    const attributes = {};
    if (d[o] === 3 && o + 9 <= d.length) {
        const reg = Number(d.readBigUInt64LE(o + 1));
        if (d[reg] === 4) {
            const n = d.readUInt32LE(reg + 1);
            let r = reg + 5;
            let at = null;
            for (let i = 0; i < n && r + 2 <= d.length; i++) {
                const ptype = d[r]; const auth = d[r + 1];
                r += 2 + (auth === 3 ? 32 : 0);
                const off = Number(d.readBigUInt64LE(r)); r += 8;
                if (ptype === 6) { at = off; break; }
            }
            if (at !== null && d[at] === 6) {
                const m = d.readUInt32LE(at + 1);
                let a = at + 5;
                for (let i = 0; i < m && a + 4 <= d.length; i++) {
                    const kl = d.readUInt32LE(a); const k = d.subarray(a + 4, a + 4 + kl).toString('utf8'); a += 4 + kl;
                    const vl = d.readUInt32LE(a); const v = d.subarray(a + 4, a + 4 + vl).toString('utf8'); a += 4 + vl;
                    attributes[k] = v;
                }
            }
        }
    }
    return {owner, uaKind, collection: uaKind === 2 ? ua : null, updateAuthority: uaKind === 1 ? ua : null, name, uri, attributes};
}
/** Same rule as the program: template_id is a pure decimal attribute (<= 20 digits). */
export const templateIdOf = (asset) => (asset && /^[0-9]{1,20}$/.test(asset.attributes.template_id || '') ? BigInt(asset.attributes.template_id) : null);

// ---------------------------------------------------------------- instruction builders
const w = (k) => ({pubkey: pk(k), isSigner: false, isWritable: true});
const r = (k) => ({pubkey: pk(k), isSigner: false, isWritable: false});
const ws = (k) => ({pubkey: pk(k), isSigner: true, isWritable: true});
const rsg = (k) => ({pubkey: pk(k), isSigner: true, isWritable: false});
const ix = (name, keys, data, program) => new TransactionInstruction({programId: pk(program), keys, data: Buffer.concat([ixDisc(name), data || Buffer.alloc(0)])});
/** Anchor optional account: None = the program id. */
const opt = (k, writable, program) => (k ? (writable ? w(k) : r(k)) : r(program));

/**
 * cfg = {program, flobitCollection, dustMint, treasury} (PublicKey | base58).
 * islands = {program, config, authority, collection, fubTemplate, oldTemplate?} only when config.attachCpi is true.
 */
export function fubCommitIx(cfg, creator, island, islandState, vouchers, name, islands) {
    const p = cfg.program;
    return ix('fub_commit', [
        ws(creator), w(configPda(p)), w(island), w(islandState), w(fubPda(island, p)), w(cfg.flobitCollection), r(MPL_CORE_ID), r(SystemProgram.programId),
        opt(islands ? authorityPda(p) : undefined, false, p), opt(islands?.program, false, p), opt(islands?.config, false, p), opt(islands?.authority, false, p),
        opt(islands?.collection, true, p), opt(islands?.fubTemplate, true, p), opt(islands?.oldTemplate, true, p),
        ...vouchers.map(w),
    ], borshStr(name), p);
}
export const fubAbsorbIx = (cfg, creator, fub, vouchers) =>
    ix('fub_absorb', [ws(creator), r(configPda(cfg.program)), w(fub), w(cfg.flobitCollection), r(MPL_CORE_ID), r(SystemProgram.programId), ...vouchers.map(w)], Buffer.alloc(0), cfg.program);
export const fubPublishIx = (cfg, creator, fub, expectedManifest, tosHash) =>
    ix('fub_publish', [ws(creator), r(configPda(cfg.program)), w(fub), w(collectionPda(fub, cfg.program)), r(authorityPda(cfg.program)), r(MPL_CORE_ID), r(SystemProgram.programId)],
        Buffer.concat([Buffer.from(expectedManifest), Buffer.from(tosHash)]), cfg.program);
const creatorIx = (name, cfg, creator, fub, data = Buffer.alloc(0), extra = []) => ix(name, [rsg(creator), r(configPda(cfg.program)), w(fub), ...extra], data, cfg.program);
export const fubPauseIx = (cfg, creator, fub) => creatorIx('fub_pause', cfg, creator, fub);
export const fubResumeIx = (cfg, creator, fub) => creatorIx('fub_resume', cfg, creator, fub);
export const fubCloseIx = (cfg, creator, fub) => creatorIx('fub_close', cfg, creator, fub);
export const fubCommitAdditionsIx = (cfg, creator, fub, expectedPending, chunks) =>
    creatorIx('fub_commit_additions', cfg, creator, fub, Buffer.from(expectedPending), chunks.map((c) => w(chunkPda(fub, c, cfg.program))));

/** Anyone: mint a F.U.N. `picks` = item ids in layer z order. f = {minted, payout, unique} of the FUB. */
export function funMintIx(cfg, buyer, fub, f, picks, maxPrice, recipient = buyer) {
    const p = cfg.program;
    const chunks = [...new Set(picks.map((x) => Math.floor(x / ITEMS_PER_CHUNK)))].sort((a, b) => a - b);
    return ix('fun_mint', [
        ws(buyer), r(recipient), r(configPda(p)), w(fub), w(collectionPda(fub, p)), w(funPda(fub, f.minted + 1, p)), r(authorityPda(p)),
        f.unique ? w(comboPda(fub, picks, p)) : r(p),
        w(cfg.dustMint), w(ata(buyer, cfg.dustMint)), w(ata(f.payout, cfg.dustMint)), w(ata(cfg.treasury, cfg.dustMint)),
        r(TOKEN_2022_ID), r(MPL_CORE_ID), r(SystemProgram.programId),
        ...chunks.map((c) => w(chunkPda(fub, c, p))),
    ], Buffer.concat([u32(picks.length), ...picks.map(u32), u64(maxPrice)]), p);
}

// operator (server key; the CLI in bin/solfub-operator.mjs)
const opIx = (name, cfg, op, fub, data, extra = []) => ix(name, [rsg(op), r(configPda(cfg.program)), w(fub), ...extra], data, cfg.program);
export const initItemChunkIx = (cfg, op, fub, chunk) =>
    ix('init_item_chunk', [ws(op), r(configPda(cfg.program)), r(fub), w(chunkPda(fub, chunk, cfg.program)), r(SystemProgram.programId)], u16(chunk), cfg.program);
export const setInfoIx = (cfg, op, fub, name, infoHash) => opIx('set_info', cfg, op, fub, Buffer.concat([borshStr(name), Buffer.from(infoHash)]));
export const setLayersIx = (cfg, op, fub, layers, namesHash) =>
    opIx('set_layers', cfg, op, fub, Buffer.concat([u32(layers.length), ...layers.map((l) => Buffer.concat([borshStr(l.key), bool(l.required)])), Buffer.from(namesHash)]));
export const setOptionsIx = (cfg, op, fub, royaltyBps, unique, maxSupply, license) =>
    opIx('set_options', cfg, op, fub, Buffer.concat([u16(royaltyBps), bool(unique), u32(maxSupply), borshStr(license)]));
const itemAccounts = (cfg, op, fub, item) =>
    [ws(op), r(configPda(cfg.program)), w(fub), w(chunkPda(fub, Math.floor(item / ITEMS_PER_CHUNK), cfg.program)), r(SystemProgram.programId)];
export const putItemIx = (cfg, op, fub, item, input, metaHash) =>
    ix('put_item', itemAccounts(cfg, op, fub, item), Buffer.concat([u32(item), encodeItemInput(input), Buffer.from(metaHash)]), cfg.program);
export const replaceItemIx = (cfg, op, fub, item, input, metaHash) =>
    ix('replace_item', itemAccounts(cfg, op, fub, item), Buffer.concat([u32(item), encodeItemInput(input), Buffer.from(metaHash)]), cfg.program);
export const removeItemIx = (cfg, op, fub, item) => ix('remove_item', itemAccounts(cfg, op, fub, item), u32(item), cfg.program);
export const recomputeLayerMaxIx = (cfg, op, fub, layer, chunks) =>
    opIx('recompute_layer_max', cfg, op, fub, u8(layer), [...Array(chunks).keys()].map((c) => w(chunkPda(fub, c, cfg.program))));

// ---------------------------------------------------------------- tx building (wallet rule)
/** Plain v0, no lookup table; CU limit first when given; `cuPrice` (micro-lamports/CU) appended LAST when given (the
 *  wallet then skips its own fee estimate: ../sol-wallet/send.mjs, notes on Phantom). */
export function buildV0NoAlt(payer, blockhash, ixs, cuLimit, {cuPrice = 0} = {}) {
    const all = cuLimit ? [ComputeBudgetProgram.setComputeUnitLimit({units: cuLimit}), ...ixs] : [...ixs];
    if (cuPrice) { all.push(ComputeBudgetProgram.setComputeUnitPrice({microLamports: cuPrice})); }
    return new VersionedTransaction(new TransactionMessage({payerKey: pk(payer), recentBlockhash: blockhash, instructions: all}).compileToV0Message([]));
}
/** Wire size of a v0 tx (signatures included), measured from the message so oversize txs can still be measured. */
export function v0Size(tx) {
    try {
        return 1 + tx.message.header.numRequiredSignatures * 64 + tx.message.serialize().length;
    } catch (e) {
        return Infinity; // web3.js cannot even serialize it: far over the packet limit
    }
}
export function assertFits(tx) {
    const n = v0Size(tx);
    if (n > TX_LIMIT) { throw new Error(`The transaction is ${Number.isFinite(n) ? n + ' bytes' : 'too large'}, over the ${TX_LIMIT}-byte limit: pick fewer vouchers (commit up to 15, then absorb the rest)`); }
    if (tx.message.addressTableLookups && tx.message.addressTableLookups.length) { throw new Error('Address lookup tables are not allowed for wallet transactions'); }
    return n;
}
/** fun_mint settlement of `price` (base units, BigInt), exactly as the program: treasury 2.5% and burn 2.5% rounded down,
 *  the creator (payout wallet) gets the rest. On a creator self-mint (buyer = payout wallet) the creator share never
 *  leaves the wallet, so the buyer pays only `fee`. */
export function mintSplit(price) {
    const q = BigInt(price);
    const treasury = (q * 250n) / 10000n;
    const burned = (q * 250n) / 10000n;
    return {price: q, treasury, burned, fee: treasury + burned, creator: q - treasury - burned};
}

/** Compute-unit limits (1.2 x the program's measurements, rounded up). */
// Headroom ×1.5: the rehearsal (mainnet-equivalent) build measured 119,866 CU for a 1-voucher commit with the island
// link on devnet (8 Dec), only 7 % under the old ×1.2 limit. The CU limit is free (no priority fee).
export const CU = {
    commit: (n) => Math.ceil((120000 + 12000 * Math.max(0, n - 1)) * 1.5 / 1000) * 1000,
    absorb: (n) => Math.ceil((40000 + 11000 * n) * 1.5 / 1000) * 1000,
    // mint: devnet rehearsal build (8 Dec, after the creator self-mint upgrade), Luca's unique FUB, 1 pick: normal
    // 95,495 CU, creator self-mint 90,428 CU (one transfer fewer); LiteSVM worst case 16 picks unique + curves ≈ 124k.
    // Old limit (80k + 2.4k/pick) × 1.5 = 124k left only 30 % over the 1-pick mint; now ≥ 1.6× at 1 pick, ≈ 1.8× at 16.
    publish: 70000, mint: (picks) => Math.ceil((100000 + 3000 * picks) * 1.5 / 1000) * 1000,
};

// ---------------------------------------------------------------- errors
export const ERRORS = [
    'Unauthorized', 'NotUpgradeAuthority', 'BadArgument', 'Paused', 'Overflow', 'VoucherCount', 'NotAVoucher', 'NotVoucherOwner', 'DuplicateVoucher',
    'WrongCollection', 'NotAnIsland', 'IslandLayoutVersion', 'NotIslandOwner', 'NotCreator', 'NotOperator', 'AlreadyPublished', 'BadStatus', 'Suspended',
    'ManifestMismatch', 'PendingMismatch', 'NothingToAdd', 'EmptyFub', 'RequiredLayerEmpty', 'ComposedTooLarge', 'RoyaltyNotLower', 'RoyaltyTooHigh',
    'TextTooLong', 'TextEmpty', 'BadText', 'BadKey', 'BadRef', 'TooManyLayers', 'DuplicateLayer', 'LayerHasItems', 'UnknownLayer', 'BadSupply', 'ItemSize',
    'PriceTooLow', 'PriceTooHigh', 'CurveTooSteep', 'BadCeiling', 'NoFreeSlots', 'LargeCapReached', 'TooManyPending', 'BadChunk', 'ReuseTombstone',
    'SlotInUse', 'UnknownItem', 'ItemLive', 'MissingChunks', 'NotOpen', 'SoldOut', 'BadPicks', 'ItemNotLive', 'ItemSuspended', 'ItemSoldOut',
    'MissingRequiredLayer', 'PriceAboveMax', 'ComboAccountMissing', 'ComboTaken', 'WrongMint', 'PayoutAtaMissing', 'CollectionAccountsMissing',
    'ProofRequired', 'TankRange', 'IslandAccountsMissing',
];
const ERROR_TEXT = {
    Paused: 'This step is paused on chain right now. Try again later.',
    VoucherCount: 'A FUB takes 1 to 30 vouchers in total.',
    NotAVoucher: 'One of the picked assets is not a FUB voucher.',
    NotVoucherOwner: 'One of the vouchers is no longer in this wallet.',
    DuplicateVoucher: 'The same voucher was picked twice.',
    NotAnIsland: 'That is not an Asteroid Island this program accepts.',
    NotIslandOwner: 'The island is no longer in this wallet.',
    NotCreator: 'Only the wallet that committed this FUB can do this.',
    ManifestMismatch: 'The draft on chain changed after your review. Review the manifest again and sign the new one.',
    PendingMismatch: 'The new items changed after your review. Review them again.',
    EmptyFub: 'A FUB needs at least one layer and one item on chain.',
    RequiredLayerEmpty: 'A required layer has no items on chain yet.',
    ComposedTooLarge: 'The heaviest F.U.N. is over the size budget of this tier.',
    NotOpen: 'This FUB is not open for minting.',
    SoldOut: 'Sold out.',
    BadPicks: 'Pick at most one item per layer.',
    ItemNotLive: 'One of the picked items is not live.',
    ItemSuspended: 'One of the picked items is suspended.',
    ItemSoldOut: 'One of the picked items is sold out.',
    MissingRequiredLayer: 'Pick an item in every required layer.',
    PriceAboveMax: 'The price went up since you looked. Check the new price and mint again.',
    ComboTaken: 'Someone already minted this exact combination. Change one item.',
    PayoutAtaMissing: 'The creator’s payout wallet has no ĐUST account yet, so mints are not possible right now.',
    Suspended: 'This FUB is suspended.',
};
/** Anchor framework errors the FUB pages can meet (account checks), by code. */
export const ANCHOR_ERRORS = {
    2009: ['ConstraintAssociated', 'A ĐUST account in this transaction is not the expected one. Reload the page and try again.'],
    2015: ['ConstraintTokenOwner', 'A ĐUST account in this transaction belongs to another wallet. Reload the page and try again.'],
    2040: ['ConstraintDuplicateMutableAccount', 'The same ĐUST account was passed twice. The FUB program on this network is older than this page: reload, and if it persists mint from another wallet.'],
    3012: ['AccountNotInitialized', 'A ĐUST account this mint needs does not exist yet.'],
};
/** Anchor custom error -> {code, name, text}. Accepts an error object, a logs array or a message string. */
export function programError(e) {
    const s = typeof e === 'string' ? e : JSON.stringify(e && (e.logs || e.message || e.err || e)) || '';
    let m = /custom program error: 0x([0-9a-f]+)/i.exec(s) || /"Custom":(\d+)/.exec(s) || /Error Number: (\d+)/.exec(s);
    if (!m) { return null; }
    const code = m[0].includes('0x') ? parseInt(m[1], 16) : Number(m[1]);
    if (ANCHOR_ERRORS[code]) { return {code, name: ANCHOR_ERRORS[code][0], text: ANCHOR_ERRORS[code][1]}; }
    const name = ERRORS[code - 6000];
    if (!name) { return {code, name: null, text: 'The program refused the transaction (error ' + code + ').'}; }
    return {code, name, text: ERROR_TEXT[name] || name.replace(/([a-z])([A-Z])/g, '$1 $2') + '.'};
}
