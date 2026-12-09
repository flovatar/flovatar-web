/**
 * Asteroid Islands on Solana: the `islands` program from the browser (docs/SOLANA-ISLANDS.md).
 * Port of flovatar-solana clients/islands (PDAs + owner instruction builders, byte-identical; tests/js/sol-islands.test.mjs
 * checks the bytes against that client's vectors). Every owner transaction is a PLAIN v0 message without an address
 * lookup table (Phantom social-login / embedded accounts can't sign ALT transactions) with a compute-unit limit, and must
 * fit 1,232 bytes. The holder is fee payer and rent payer (no relayer).
 */
import {ComputeBudgetProgram, PublicKey, SystemProgram, TransactionInstruction, TransactionMessage, VersionedTransaction} from '@solana/web3.js';

export const MPL_CORE = new PublicKey('CoREENxT6tW1HoK8ypY1SxRMZTcVPm7R94rH4PZNhX7d');
export const TX_LIMIT = 1232;
export const RARITIES = ['common', 'epic', 'legendary'];
export const LAYERS = ['sky', 'base', 'structure', 'fub', 'foreground', 'fx', 'display', 'reserved'];
export const SLOT = {P: 0, S: 1, caretaker: 2};
export const ASSET_KIND = {core: 0, spl: 1};

/** Anchor discriminators (target/idl/islands.json). */
const DISC = {
    terraform: [219, 207, 221, 127, 107, 200, 217, 55],
    set_layer: [192, 244, 96, 74, 205, 148, 76, 52],
    set_residents: [55, 202, 110, 134, 166, 163, 176, 111],
    clear_residents: [112, 194, 85, 83, 171, 29, 168, 240],
    move_resident: [20, 59, 225, 107, 188, 57, 190, 181],
    set_name: [78, 194, 111, 229, 198, 169, 162, 106],
};

/** Program errors (6000 + n) → what the page says. */
export const PROGRAM_ERRORS = {
    6004: 'Asteroid Islands are paused right now. Try again later.',
    6005: 'Terraforming needs 1 TerraKit, or 5 of the same rarity to fuse into the next tier.',
    6006: 'One of the picked items is not an Asteroid TerraKit.',
    6007: 'This wallet doesn\u2019t hold one of the picked TerraKits any more (unequip or delist it first).',
    6008: 'All TerraKits must have the same rarity.',
    6009: 'The same TerraKit was picked twice.',
    6010: 'Legendary TerraKits can\u2019t be fused.',
    6014: 'A required part is missing.',
    6015: 'One part isn\u2019t available for this rarity.',
    6017: 'One part belongs to another rarity.',
    6018: 'One part is not available any more.',
    6019: 'This combination can\u2019t be terraformed. Try a different part.',
    6020: 'Tint is only for epic and legendary islands.',
    6025: 'Only the owner of the island can do this.',
    6026: 'This part is fixed since terraforming.',
    6027: 'This part is required and can\u2019t be removed.',
    6028: 'Nothing changed.',
    6032: 'That slot doesn\u2019t exist on this island.',
    6033: 'That slot is empty.',
    6034: 'The island is full.',
    6035: 'An island can\u2019t live on itself.',
    6036: 'The big slots in the scene are for Flovatars only.',
    6037: 'This NFT can\u2019t live here.',
    6038: 'You don\u2019t hold this NFT any more.',
    6039: 'This NFT already lives on this island.',
    6043: 'Names are 1 to 32 characters, without < or >.',
};

const pid = (p) => (p instanceof PublicKey ? p : new PublicKey(p));
const u32le = (n) => { const b = new Uint8Array(4); new DataView(b.buffer).setUint32(0, n, true); return b; };
const enc = new TextEncoder();
export const pda = (seeds, program) => PublicKey.findProgramAddressSync(seeds, pid(program))[0];
export const configPda = (p) => pda([enc.encode('config')], p);
export const authorityPda = (p) => pda([enc.encode('authority')], p);
export const collectionPda = (p) => pda([enc.encode('collection')], p);
export const templatePda = (id, p) => pda([enc.encode('template'), u32le(id)], p);
export const islandPda = (firstVoucher, p) => pda([enc.encode('island'), pid(firstVoucher).toBytes()], p);
export const istatePda = (island, p) => pda([enc.encode('istate'), pid(island).toBytes()], p);

/** CU limits (docs/measurements/islands-tx-cu.txt + ~25 %). */
export const CU = {
    // Measured on the rehearsal (mainnet-equivalent) build, devnet 8 Dec: 1 TerraKit + 7 layers = 102,807 CU, which the old
    // 100k limit refused ("Solana would refuse this transaction"). The CU limit is free (no priority fee), so keep ≥ 40% headroom.
    terraform: (n) => (n === 5 ? 300000 : 160000),
    setResidents: (n, existing = 0) => 30000 + 4000 * n + 400 * existing,
    clearResidents: 80000,
    setLayer: 90000,
    setName: 50000,
};

class W {
    constructor() { this.parts = []; }
    u8(n) { this.parts.push(Uint8Array.of(n & 0xff)); return this; }
    u32(n) { this.parts.push(u32le(n)); return this; }
    bytes(b) { this.parts.push(Uint8Array.from(b)); return this; }
    str(s) { const b = enc.encode(s); this.u32(b.length); this.parts.push(b); return this; }
    done(name) {
        const all = [Uint8Array.from(DISC[name]), ...this.parts];
        const out = new Uint8Array(all.reduce((n, p) => n + p.length, 0));
        let o = 0;
        for (const p of all) { out.set(p, o); o += p.length; }
        return out;
    }
}
const meta = (pubkey, isSigner, isWritable) => ({pubkey: pid(pubkey), isSigner, isWritable});
const ix = (program, keys, data) => new TransactionInstruction({programId: pid(program), keys, data: typeof Buffer !== 'undefined' ? Buffer.from(data) : data});

/** layers: {sky: id, base: id, ...} → [u32 × 8] in program order (0 = none) */
export function layerArray(layers) {
    return LAYERS.map((l) => Number((layers || {})[l]) || 0);
}

export function hexToRgb(hex) {
    const m = /^#?([0-9a-f]{6})$/i.exec(String(hex || ''));
    if (!m) { return null; }
    const n = parseInt(m[1], 16);
    return [(n >> 16) & 255, (n >> 8) & 255, n & 255];
}

/** terraform: owner burns 1 or 5 TerraKits; the first one seeds the island address. */
export function terraformIx({program, owner, payer, vouchers, layers, tint, voucherCollection}) {
    const p = pid(program);
    const pay = payer || owner;
    const arr = Array.isArray(layers) ? layers : layerArray(layers);
    if (arr.length !== 8) { throw new Error('layers must have 8 entries'); }
    if (![1, 5].includes(vouchers.length)) { throw new Error('1 or 5 TerraKits'); }
    const island = islandPda(vouchers[0], p);
    const keys = [
        meta(owner, true, false), meta(pay, true, true), meta(configPda(p), false, true), meta(authorityPda(p), false, false),
        meta(collectionPda(p), false, true), meta(voucherCollection, false, true), meta(vouchers[0], false, true),
        meta(island, false, true), meta(istatePda(island, p), false, true), meta(MPL_CORE, false, false), meta(SystemProgram.programId, false, false),
        ...vouchers.slice(1).map((v) => meta(v, false, true)),
        ...arr.filter((t) => t !== 0).map((t) => meta(templatePda(t, p), false, true)),
    ];
    const w = new W().u8(vouchers.length);
    arr.forEach((t) => w.u32(t));
    const rgb = tint ? (Array.isArray(tint) ? tint : hexToRgb(tint)) : null;
    if (rgb) { w.u8(1).bytes(rgb); } else { w.u8(0); }
    return ix(p, keys, w.done('terraform'));
}

const islandAccounts = (p, owner, payer, island, withCollection) => (withCollection
    ? [meta(owner, true, false), meta(payer || owner, true, true), meta(configPda(p), false, false), meta(authorityPda(p), false, false),
        meta(collectionPda(p), false, true), meta(island, false, true), meta(istatePda(island, p), false, true)]
    : [meta(owner, true, false), meta(payer || owner, true, true), meta(configPda(p), false, false), meta(island, false, false),
        meta(istatePda(island, p), false, true), meta(SystemProgram.programId, false, false)]);

/** Owner changes a mutable layer (sky / fx); templateId 0 removes an optional layer. */
export function setLayerIx({program, owner, payer, island, layer, templateId, oldTemplate}) {
    const p = pid(program);
    const li = typeof layer === 'number' ? layer : LAYERS.indexOf(layer);
    const opt = (id) => (id ? meta(templatePda(id, p), false, true) : meta(p, false, false));
    const keys = [...islandAccounts(p, owner, payer, island, true), opt(templateId), opt(oldTemplate), meta(MPL_CORE, false, false), meta(SystemProgram.programId, false, false)];
    return ix(p, keys, new W().u8(li).u32(templateId || 0).done('set_layer'));
}

/** entries: [{slot: 'P1' | 'S3' | 'caretaker', asset}] (Core assets) */
export function parseSlot(slot) {
    if (slot === 'caretaker') { return {kind: SLOT.caretaker, index: 1}; }
    const m = /^([PS])(\d{1,3})$/.exec(String(slot));
    if (!m) { throw new Error('bad slot ' + slot); }
    return {kind: SLOT[m[1]], index: Number(m[2])};
}

export function setResidentsIx({program, owner, payer, island, entries}) {
    const p = pid(program);
    const w = new W().u32(entries.length);
    entries.forEach((e) => { const s = parseSlot(e.slot); w.u8(s.kind).u8(s.index).u8(ASSET_KIND.core); });
    return ix(p, [...islandAccounts(p, owner, payer, island, false), ...entries.map((e) => meta(e.asset, false, false))], w.done('set_residents'));
}

/** slots: ['P1', 'S2'] ([] = all) */
export function clearResidentsIx({program, owner, payer, island, slots}) {
    const p = pid(program);
    const w = new W().u32(slots.length);
    slots.forEach((slot) => { const s = parseSlot(slot); w.u8(s.kind).u8(s.index); });
    return ix(p, islandAccounts(p, owner, payer, island, false), w.done('clear_residents'));
}

export function setNameIx({program, owner, payer, island, name}) {
    const p = pid(program);
    return ix(p, [...islandAccounts(p, owner, payer, island, true), meta(MPL_CORE, false, false), meta(SystemProgram.programId, false, false)], new W().str(name).done('set_name'));
}

/** Wire size of a v0 transaction (shortvec signature count + 64 B per signature + message). */
export function txSize(tx) {
    return 1 + tx.message.header.numRequiredSignatures * 64 + tx.message.serialize().length;
}

/** Plain v0 owner transaction, no lookup table, CU limit first. Throws over 1,232 bytes. */
export function ownerTx({payer, blockhash, ixs, cuLimit}) {
    const all = cuLimit ? [ComputeBudgetProgram.setComputeUnitLimit({units: cuLimit}), ...ixs] : ixs;
    const message = new TransactionMessage({payerKey: pid(payer), recentBlockhash: blockhash, instructions: all}).compileToV0Message([]);
    const tx = new VersionedTransaction(message);
    let size;
    try { size = txSize(tx); } catch (e) { size = Infinity; }
    if (size > TX_LIMIT) { const err = new Error('This change is too big for one transaction. Save fewer changes at a time.'); err.tooBig = true; throw err; }
    return {tx, size};
}

/**
 * Resident changes → transactions: clears first (frees capacity), then sets, packed into as few plain v0 transactions
 * as fit 1,232 bytes (≈ 24 sets per transaction).
 */
export function residentTxs({program, owner, island, clears, sets, blockhash, existing = 0}) {
    const txs = [];
    let pendingClears = clears.slice();
    let queue = sets.slice();
    while (pendingClears.length || queue.length) {
        let take = queue.length;
        for (;;) {
            const ixs = [];
            if (pendingClears.length) { ixs.push(clearResidentsIx({program, owner, island, slots: pendingClears})); }
            if (take > 0) { ixs.push(setResidentsIx({program, owner, island, entries: queue.slice(0, take)})); }
            try {
                const built = ownerTx({payer: owner, blockhash, ixs, cuLimit: (pendingClears.length ? CU.clearResidents : 0) + (take ? CU.setResidents(take, existing) : 0)});
                txs.push({...built, clears: pendingClears.length, sets: take});
                break;
            } catch (e) {
                if (!e.tooBig || take === 0) { throw e; }
                take = Math.floor(take / 2);
            }
        }
        pendingClears = [];
        queue = queue.slice(take);
    }
    return txs;
}

/** "custom program error: 0x1786" / {InstructionError:[i,{Custom:6022}]} / logs → page message */
export function programErrorMessage(err, logs) {
    const text = (typeof err === 'string' ? err : JSON.stringify(err || '')) + ' ' + (logs || []).join(' ');
    let code = null;
    let m = /"Custom":\s*(\d+)/.exec(text) || /custom program error: 0x([0-9a-f]+)/i.exec(text);
    if (m) { code = m[0].includes('0x') ? parseInt(m[1], 16) : Number(m[1]); }
    m = /Error Number: (\d+)/.exec(text);
    if (m) { code = Number(m[1]); }
    if (code && PROGRAM_ERRORS[code]) { return PROGRAM_ERRORS[code]; }
    if (/insufficient (funds|lamports)|0x1\b|debit an account but found no record/i.test(text)) { return 'Not enough SOL in this account to pay the network fee and the storage.'; }
    if (/blockhash not found|block height exceeded/i.test(text)) { return 'The transaction expired before it was confirmed. Try again.'; }
    if (/User rejected|rejected the request|cancell?ed/i.test(text)) { return 'You cancelled in your wallet.'; }
    return null;
}
