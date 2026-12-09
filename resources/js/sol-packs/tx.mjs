/**
 * Pack transactions of the Solana /pack page (docs/SOLANA-SITE.md §Packs). Plain v0, no lookup table (Phantom social
 * logins can't sign ALT transactions); the connected wallet signs and pays. `web3` = @solana/web3.js (injected, so the
 * node test and the page share this file).
 *
 * open_pack(pack_id u64, items Vec<{flow_id u64, template_id u64}>, salt [u8;32]) — flovatar program (FLVSNAP3,
 *   flovatar-solana claim-service/src/claim-v3.ts openPackInstruction): owner (s), payer (s,w), config, authority,
 *   pack asset (w) ["asset",5,id], pack collection (w) ["collection",5], Flobit collection (w) ["collection",2],
 *   mpl-core, system; remaining = the Flobit asset PDAs ["asset",2,flow_id] (w) in item order.
 *   CU limit = ceil1000(1.2 × (32,000 + 28,000 × n)) + 1,800 × PDA bump retries (measured: 3 items 114,785).
 * buy_pack(sale_id u32, pack_id u64, max_price u64, expiry i64) — builders program (P1 spec v1, BUILDERS.md):
 *   buyer (s,w), config, builders, sale (w) ["psale", id u32 LE], pack asset (w), pack collection (w), treasury (w)
 *   = config.treasury, dust mint (w), buyer ĐUST ATA (w; ĐUST sales only, else the program id = None), instructions
 *   sysvar, Token-2022, mpl-core, system. The program refuses when the price is above max_price (the page sends the
 *   price it showed, so a raised price never charges more than what the buyer saw). Reserved sales (sale.signer set):
 *   an Ed25519 verify ix by that key over the reservation message goes first (packReservationMessage).
 */
export const OPEN_PACK_DISCRIMINATOR = [75, 203, 144, 65, 63, 253, 103, 85];
export const BUY_PACK_DISCRIMINATOR = [151, 46, 141, 93, 174, 5, 49, 173];
export const MPL_CORE = 'CoREENxT6tW1HoK8ypY1SxRMZTcVPm7R94rH4PZNhX7d';
export const TOKEN_2022 = 'TokenzQdBNbLqP5VEhdkAS6EPFLC1PHnBqCXEpPxuEb';
export const ATA_PROGRAM = 'ATokenGPvbdGVxr1b2hvZbsiqW5xWH25efTNsLJA8knL';
export const SYSVAR_INSTRUCTIONS = 'Sysvar1nstructions1111111111111111111111111';
export const SYSTEM = '11111111111111111111111111111111';
export const MAX_PACK_ITEMS = 10;
export const CU_PER_PDA_RETRY = 1800;
export const BUY_CU_LIMIT = 200000;

const enc = (s) => new TextEncoder().encode(s);

export function u64le(n) {
    let v = BigInt(n);
    if (v < 0n || v > 0xffffffffffffffffn) { throw new Error('u64 out of range'); }
    const out = new Uint8Array(8);
    for (let i = 0; i < 8; i++) { out[i] = Number(v & 0xffn); v >>= 8n; }
    return out;
}

export function u32le(n) {
    const v = Number(n);
    if (!Number.isInteger(v) || v < 0 || v > 0xffffffff) { throw new Error('u32 out of range'); }
    return Uint8Array.of(v & 255, (v >>> 8) & 255, (v >>> 16) & 255, (v >>> 24) & 255);
}

export function i64le(n) {
    let v = BigInt(n);
    if (v < 0n) { v += 1n << 64n; }
    return u64le(v);
}

export function hexBytes(hex) {
    if (!/^[0-9a-fA-F]*$/.test(hex) || hex.length % 2) { throw new Error('bad hex'); }
    const out = new Uint8Array(hex.length / 2);
    for (let i = 0; i < out.length; i++) { out[i] = parseInt(hex.substr(i * 2, 2), 16); }
    return out;
}

function concat(parts) {
    const len = parts.reduce((a, p) => a + p.length, 0);
    const out = new Uint8Array(len);
    let o = 0;
    for (const p of parts) { out.set(p, o); o += p.length; }
    return out;
}

/** The bytes hashed into a pack's `contents` attribute: salt · n · (flow_id, template_id)×n (sha256 of this). */
export function packCommitmentPreimage(salt, items) {
    return concat([salt, Uint8Array.of(items.length), ...items.flatMap((i) => [u64le(i.flow_id), u64le(i.template_id)])]);
}

export function openPackData(packId, items, salt) {
    return concat([Uint8Array.from(OPEN_PACK_DISCRIMINATOR), u64le(packId), u32le(items.length), ...items.flatMap((i) => [u64le(i.flow_id), u64le(i.template_id)]), salt]);
}

export function buyPackData(saleId, packId, maxPrice, expiry = 0) {
    return concat([Uint8Array.from(BUY_PACK_DISCRIMINATOR), u32le(saleId), u64le(packId), u64le(maxPrice), i64le(expiry)]);
}

export const PACK_DOMAIN = 'FLVPACK1';
export const ED25519_PROGRAM = 'Ed25519SigVerify111111111111111111111111111';

/**
 * Pack reservation message (BUILDERS.md `buy_pack`; review L-5): "FLVPACK1" ‖ program ‖ sale_id u32 LE ‖ pack_id u64 LE
 * ‖ buyer ‖ expiry i64 LE (92 B, spec v1/v1.1) ‖ sale epoch u32 LE (96 B, spec v1.2: bumped by every set_pack_sale /
 * withdraw, so a reservation dies when the sale changes). `epoch` null = the v1 layout (sale account without epoch).
 */
export function packReservationMessage(web3, {program, saleId, packId, buyer, expiry, epoch = null}) {
    const parts = [enc(PACK_DOMAIN), new web3.PublicKey(program).toBytes(), u32le(saleId), u64le(packId), new web3.PublicKey(buyer).toBytes(), i64le(expiry)];
    if (epoch !== null && epoch !== undefined) { parts.push(u32le(epoch)); }
    return concat(parts);
}

/**
 * Native Ed25519 verify instruction with everything inline (offsets' instruction indexes = 0xFFFF, the only form the
 * program accepts: leaf.rs verify_ed25519_ix). Layout: count 1, pad, 7×u16 offsets, pubkey @16, signature @48, msg @112.
 */
export function ed25519Instruction(web3, {publicKey, signature, message}) {
    const pk = new web3.PublicKey(publicKey).toBytes();
    if (signature.length !== 64) { throw new Error('An ed25519 signature is 64 bytes.'); }
    const head = new Uint8Array(16);
    const dv = new DataView(head.buffer);
    head[0] = 1;
    [48, 0xffff, 16, 0xffff, 112, message.length, 0xffff].forEach((v, i) => dv.setUint16(2 + i * 2, v, true));
    return new web3.TransactionInstruction({programId: new web3.PublicKey(ED25519_PROGRAM), keys: [], data: concat([head, pk, signature, message])});
}

function pdaFn(web3, program) {
    const pid = new web3.PublicKey(program);
    return (...seeds) => web3.PublicKey.findProgramAddressSync(seeds, pid);
}

export function openPackComputeUnitLimit(web3, program, packId, items) {
    const pda = pdaFn(web3, program);
    const retries = (seeds) => 255 - pda(...seeds)[1];
    const r = retries([enc('asset'), Uint8Array.of(5), u64le(packId)]) + retries([enc('collection'), Uint8Array.of(5)])
        + items.reduce((a, i) => a + retries([enc('asset'), Uint8Array.of(2), u64le(i.flow_id)]), 0);
    const base = 32000 + 28000 * items.length;
    return Math.ceil((base * 1.2) / 1000) * 1000 + CU_PER_PDA_RETRY * r;
}

export function openPackAccounts(web3, {program, packId, items}) {
    const pda = pdaFn(web3, program);
    return {
        config: pda(enc('config'))[0],
        authority: pda(enc('authority'))[0],
        pack: pda(enc('asset'), Uint8Array.of(5), u64le(packId))[0],
        packCollection: pda(enc('collection'), Uint8Array.of(5))[0],
        flobitCollection: pda(enc('collection'), Uint8Array.of(2))[0],
        flobits: items.map((i) => pda(enc('asset'), Uint8Array.of(2), u64le(i.flow_id))[0]),
    };
}

/** Unsigned open_pack transaction. `salt` = 64 hex chars, `items` = [{flow_id, template_id}] in pack order. */
export function buildOpenPackTx(web3, {program, owner, packId, items, salt, blockhash}) {
    const {PublicKey, TransactionInstruction, TransactionMessage, VersionedTransaction, ComputeBudgetProgram} = web3;
    if (!items.length || items.length > MAX_PACK_ITEMS) { throw new Error('A pack holds 1 to 10 items.'); }
    const saltBytes = typeof salt === 'string' ? hexBytes(salt) : salt;
    if (saltBytes.length !== 32) { throw new Error('The pack salt must be 32 bytes.'); }
    const a = openPackAccounts(web3, {program, packId, items});
    const ownerKey = new PublicKey(owner);
    const ix = new TransactionInstruction({
        programId: new PublicKey(program),
        keys: [
            {pubkey: ownerKey, isSigner: true, isWritable: false},
            {pubkey: ownerKey, isSigner: true, isWritable: true}, // payer = owner (merged into one key)
            {pubkey: a.config, isSigner: false, isWritable: false},
            {pubkey: a.authority, isSigner: false, isWritable: false},
            {pubkey: a.pack, isSigner: false, isWritable: true},
            {pubkey: a.packCollection, isSigner: false, isWritable: true},
            {pubkey: a.flobitCollection, isSigner: false, isWritable: true},
            {pubkey: new PublicKey(MPL_CORE), isSigner: false, isWritable: false},
            {pubkey: new PublicKey(SYSTEM), isSigner: false, isWritable: false},
            ...a.flobits.map((k) => ({pubkey: k, isSigner: false, isWritable: true})),
        ],
        data: openPackData(packId, items, saltBytes),
    });
    const msg = new TransactionMessage({
        payerKey: ownerKey,
        recentBlockhash: blockhash,
        instructions: [ComputeBudgetProgram.setComputeUnitLimit({units: openPackComputeUnitLimit(web3, program, packId, items)}), ix],
    }).compileToV0Message([]);
    const tx = new VersionedTransaction(msg);
    if (tx.serialize().length > 1232) { throw new Error('This pack is too big for one transaction.'); }
    return tx;
}

export function buyPackAccounts(web3, {program, saleId, packId, buyer, dustMint}) {
    const {PublicKey} = web3;
    const pda = pdaFn(web3, program);
    const mint = new PublicKey(dustMint);
    const ata = PublicKey.findProgramAddressSync([new PublicKey(buyer).toBuffer(), new PublicKey(TOKEN_2022).toBuffer(), mint.toBuffer()], new PublicKey(ATA_PROGRAM))[0];
    return {
        config: pda(enc('config'))[0],
        builders: pda(enc('builders'))[0],
        sale: pda(enc('psale'), u32le(saleId))[0],
        pack: pda(enc('asset'), Uint8Array.of(5), u64le(packId))[0],
        packCollection: pda(enc('collection'), Uint8Array.of(5))[0],
        buyerAta: ata,
        mint,
    };
}

/**
 * Unsigned buy_pack transaction. `price` = what the page showed (lamports for a SOL sale, ĐUST base units for a ĐUST
 * sale) and is sent as max_price; `dust` = true for a ĐUST sale (adds the buyer's ĐUST account). Reserved sales:
 * `reservation` = {signer, signature (64 B), epoch} from the site's /sol/api/pack-reserve and `expiry` = its expiry; the
 * message is rebuilt HERE from the transaction's own fields (never taken from the server), and the Ed25519 verify
 * instruction goes before buy_pack.
 */
export function buildBuyPackTx(web3, {program, buyer, saleId, packId, price, dust, treasury, dustMint, blockhash, expiry = 0, reservation = null}) {
    const {PublicKey, TransactionInstruction, TransactionMessage, VersionedTransaction, ComputeBudgetProgram} = web3;
    if (BigInt(price) <= 0n) { throw new Error('This sale has no price.'); }
    const a = buyPackAccounts(web3, {program, saleId, packId, buyer, dustMint});
    const buyerKey = new PublicKey(buyer);
    const pid = new PublicKey(program);
    const ix = new TransactionInstruction({
        programId: pid,
        keys: [
            {pubkey: buyerKey, isSigner: true, isWritable: true},
            {pubkey: a.config, isSigner: false, isWritable: false},
            {pubkey: a.builders, isSigner: false, isWritable: false},
            {pubkey: a.sale, isSigner: false, isWritable: true},
            {pubkey: a.pack, isSigner: false, isWritable: true},
            {pubkey: a.packCollection, isSigner: false, isWritable: true},
            {pubkey: new PublicKey(treasury), isSigner: false, isWritable: true},
            {pubkey: a.mint, isSigner: false, isWritable: true},
            dust ? {pubkey: a.buyerAta, isSigner: false, isWritable: true} : {pubkey: pid, isSigner: false, isWritable: false}, // Option<…>: None = program id
            {pubkey: new PublicKey(SYSVAR_INSTRUCTIONS), isSigner: false, isWritable: false},
            {pubkey: new PublicKey(TOKEN_2022), isSigner: false, isWritable: false},
            {pubkey: new PublicKey(MPL_CORE), isSigner: false, isWritable: false},
            {pubkey: new PublicKey(SYSTEM), isSigner: false, isWritable: false},
        ],
        data: buyPackData(saleId, packId, price, expiry),
    });
    const ixs = [ComputeBudgetProgram.setComputeUnitLimit({units: BUY_CU_LIMIT})];
    if (reservation) {
        const message = packReservationMessage(web3, {program, saleId, packId, buyer, expiry, epoch: reservation.epoch});
        ixs.push(ed25519Instruction(web3, {publicKey: reservation.signer, signature: reservation.signature, message}));
    }
    ixs.push(ix);
    const msg = new TransactionMessage({
        payerKey: buyerKey,
        recentBlockhash: blockhash,
        instructions: ixs,
    }).compileToV0Message([]);
    return new VersionedTransaction(msg);
}
