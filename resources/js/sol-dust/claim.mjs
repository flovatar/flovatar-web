/**
 * claim_drip of the builders program (P1 spec v1.1, flovatar-solana feat/builders docs/BUILDERS.md): permissionless
 * crank that pays the CURRENT owner of a Flovatar its FlovatarInbox drip. Plain v0 transaction, no lookup table:
 *   [SetComputeUnitLimit 200k, CreateIdempotent owner ĐUST ATA (Token-2022), claim_drip(flovatar_id)].
 * Accounts (IDL order): payer (s,w), owner, config ["config"], builders (w) ["builders"], authority ["authority"],
 * flovatar_asset (w) ["asset", 1, id u64 LE], flovatar_collection (w) ["collection", 1], drip_start_chunk
 * ["dripstart", u16 LE id / 2500] (v1.1 registry chunk, passed even when never written), drip_vault_authority
 * ["dripvault"], drip_vault (w) = ATA(dripvault, ĐUST), owner_ata (w), dust_mint (= config.dust_mint, bytes 104..136 of
 * the Config account), token_program (Token-2022), mpl_core, system.
 * `web3` is @solana/web3.js (injected so the unit test and the page share this file).
 */
export const CLAIM_DRIP_DISCRIMINATOR = [240, 164, 69, 215, 125, 91, 165, 233];
export const TOKEN_2022 = 'TokenzQdBNbLqP5VEhdkAS6EPFLC1PHnBqCXEpPxuEb';
export const ATA_PROGRAM = 'ATokenGPvbdGVxr1b2hvZbsiqW5xWH25efTNsLJA8knL';
export const MPL_CORE = 'CoREENxT6tW1HoK8ypY1SxRMZTcVPm7R94rH4PZNhX7d';
export const SYSTEM = '11111111111111111111111111111111';
export const CONFIG_DUST_MINT_OFFSET = 8 + 32 * 3; // discriminator, admin, claim_authority, treasury
export const CU_LIMIT = 200000;
export const DRIP_START_PER_CHUNK = 2500;

const enc = (s) => new TextEncoder().encode(s);

export function u64le(n) {
    let v = BigInt(n);
    const out = new Uint8Array(8);
    for (let i = 0; i < 8; i++) { out[i] = Number(v & 0xffn); v >>= 8n; }
    return out;
}

export function u16le(n) {
    const v = Number(n);
    if (!Number.isInteger(v) || v < 0 || v > 0xffff) { throw new Error('u16 out of range'); }
    return Uint8Array.of(v & 255, v >>> 8);
}

export function claimDripData(flovatarId) {
    const d = new Uint8Array(16);
    d.set(CLAIM_DRIP_DISCRIMINATOR, 0);
    d.set(u64le(flovatarId), 8);
    return d;
}

/** Every address the claim needs, from the program id, the Flovatar id, the owner and the ĐUST mint. */
export function claimAccounts(web3, {program, flovatarId, owner, dustMint}) {
    const {PublicKey} = web3;
    const pid = new PublicKey(program);
    const pda = (seeds) => PublicKey.findProgramAddressSync(seeds, pid)[0];
    const mint = new PublicKey(dustMint);
    const token = new PublicKey(TOKEN_2022);
    const ata = (w) => PublicKey.findProgramAddressSync([w.toBuffer(), token.toBuffer(), mint.toBuffer()], new PublicKey(ATA_PROGRAM))[0];
    const ownerKey = new PublicKey(owner);
    const dripAuth = pda([enc('dripvault')]);
    return {
        program: pid,
        owner: ownerKey,
        config: pda([enc('config')]),
        builders: pda([enc('builders')]),
        authority: pda([enc('authority')]),
        asset: pda([enc('asset'), Uint8Array.of(1), u64le(flovatarId)]),
        collection: pda([enc('collection'), Uint8Array.of(1)]),
        dripStartChunk: pda([enc('dripstart'), u16le(Math.floor(Number(flovatarId) / DRIP_START_PER_CHUNK))]),
        dripAuth,
        dripVault: ata(dripAuth),
        ownerAta: ata(ownerKey),
        mint,
        token,
    };
}

/** ĐUST mint stored in the program's Config account (raw account bytes). */
export function dustMintFromConfig(web3, bytes) {
    if (!bytes || bytes.length < CONFIG_DUST_MINT_OFFSET + 32) { throw new Error('The builders program is not set up on this cluster.'); }
    return new web3.PublicKey(bytes.slice(CONFIG_DUST_MINT_OFFSET, CONFIG_DUST_MINT_OFFSET + 32)).toBase58();
}

/** The v0 transaction (unsigned). `payer` signs and pays (the connected wallet). */
export function buildClaimTx(web3, {program, flovatarId, owner, payer, dustMint, blockhash}) {
    const {PublicKey, TransactionInstruction, TransactionMessage, VersionedTransaction, ComputeBudgetProgram, SystemProgram} = web3;
    const a = claimAccounts(web3, {program, flovatarId, owner, dustMint});
    const payerKey = new PublicKey(payer);
    const createAta = new TransactionInstruction({
        programId: new PublicKey(ATA_PROGRAM),
        keys: [
            {pubkey: payerKey, isSigner: true, isWritable: true},
            {pubkey: a.ownerAta, isSigner: false, isWritable: true},
            {pubkey: a.owner, isSigner: false, isWritable: false},
            {pubkey: a.mint, isSigner: false, isWritable: false},
            {pubkey: SystemProgram.programId, isSigner: false, isWritable: false},
            {pubkey: a.token, isSigner: false, isWritable: false},
        ],
        data: Uint8Array.of(1), // CreateIdempotent
    });
    const claim = new TransactionInstruction({
        programId: a.program,
        keys: [
            {pubkey: payerKey, isSigner: true, isWritable: true},
            {pubkey: a.owner, isSigner: false, isWritable: false},
            {pubkey: a.config, isSigner: false, isWritable: false},
            {pubkey: a.builders, isSigner: false, isWritable: true},
            {pubkey: a.authority, isSigner: false, isWritable: false},
            {pubkey: a.asset, isSigner: false, isWritable: true},
            {pubkey: a.collection, isSigner: false, isWritable: true},
            {pubkey: a.dripStartChunk, isSigner: false, isWritable: false},
            {pubkey: a.dripAuth, isSigner: false, isWritable: false},
            {pubkey: a.dripVault, isSigner: false, isWritable: true},
            {pubkey: a.ownerAta, isSigner: false, isWritable: true},
            {pubkey: a.mint, isSigner: false, isWritable: false},
            {pubkey: a.token, isSigner: false, isWritable: false},
            {pubkey: new PublicKey(MPL_CORE), isSigner: false, isWritable: false},
            {pubkey: new PublicKey(SYSTEM), isSigner: false, isWritable: false},
        ],
        data: claimDripData(flovatarId),
    });
    const msg = new TransactionMessage({
        payerKey,
        recentBlockhash: blockhash,
        instructions: [ComputeBudgetProgram.setComputeUnitLimit({units: CU_LIMIT}), createAta, claim],
    }).compileToV0Message();
    return new VersionedTransaction(msg);
}
