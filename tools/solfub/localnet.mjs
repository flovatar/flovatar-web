// Local validator fixture for the Solana FUB web (docs/SOLANA-FUB.md §Tests). LOCAL ONLY: a throwaway
// solana-test-validator with the FUB program (localnet build) + Metaplex Core, throwaway keys generated in memory, a
// test ĐUST mint, a Flobits collection with voucher assets, an islands config + island state accounts (synthesized,
// as the program's own LiteSVM tests do). Never touches devnet/mainnet keys or the shared deployer.
//
// Program binaries (read-only): SOLFUB_PROGRAM_SO (default ~/work/fs-fub/target/deploy/fub.so, localnet id ATKC…),
// SOLFUB_MPL_CORE_SO (default ~/work/fs-fub/tests/fixtures/mpl_core.so).
import {spawn} from 'node:child_process';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import {Connection, Keypair, PublicKey, SystemProgram, TransactionInstruction, LAMPORTS_PER_SOL} from '@solana/web3.js';
import {Buffer} from 'buffer';
import * as C from '../../resources/js/solfub/client.mjs';

export const LOCAL_FUB_ID = new PublicKey('ATKC933YC3dVxsjoakurUjz6DcUyb1hjiNqkGVoudePy');
export const FAKE_ISLANDS_ID = new PublicKey('FH1QbyfWsJkmamkuTx9iYRyAKaWn6qnYhRDEvZwcvJv6'); // only an owner id for synthesized accounts
const BIN = process.env.SOLANA_BIN || path.join(os.homedir(), '.local/share/solana/install/active_release/bin');
const SO = process.env.SOLFUB_PROGRAM_SO || path.join(os.homedir(), 'work/fs-fub/target/deploy/fub.so');
const CORE_SO = process.env.SOLFUB_MPL_CORE_SO || path.join(os.homedir(), 'work/fs-fub/tests/fixtures/mpl_core.so');
// Agave 4 test validators no longer ship the SPL programs: load Token-2022 + ATA from LiteSVM's bundled binaries
const SPL_DIR = process.env.SOLFUB_SPL_DIR || path.join(os.homedir(), '.cargo/registry/src/index.crates.io-1949cf8c6b5b557f/litesvm-0.15.0/src/programs/elf');
const TOKEN22_SO = process.env.SOLFUB_TOKEN2022_SO || path.join(SPL_DIR, 'spl_token_2022-11.0.0.so');
const ATA_SO = process.env.SOLFUB_ATA_SO || path.join(SPL_DIR, 'spl_associated_token_account-1.1.1.so');

const u32 = (x) => { const b = Buffer.alloc(4); b.writeUInt32LE(x); return b; };
const u64 = (x) => { const b = Buffer.alloc(8); b.writeBigUInt64LE(BigInt(x)); return b; };
const str = (s) => { const b = Buffer.from(s, 'utf8'); return Buffer.concat([u32(b.length), b]); };
const w = (k, s = false) => ({pubkey: k, isSigner: s, isWritable: true});
const r = (k, s = false) => ({pubkey: k, isSigner: s, isWritable: false});

// ---- mpl-core CreateCollectionV1 (1) / CreateV1 (0), Attributes plugin (6)
const attributesPlugin = (attrs) => Buffer.concat([Buffer.from([1]), u32(1), Buffer.from([6]), u32(Object.keys(attrs).length),
    ...Object.entries(attrs).map(([k, v]) => Buffer.concat([str(k), str(String(v))])), Buffer.from([0])]);
export const coreCreateCollectionIx = (collection, updateAuthority, payer, name) => new TransactionInstruction({programId: C.MPL_CORE_ID,
    keys: [w(collection, true), r(updateAuthority), w(payer, true), r(SystemProgram.programId)], data: Buffer.concat([Buffer.from([1]), str(name), str('https://example.invalid/c.json'), Buffer.from([0])])});
export const coreCreateIx = ({asset, collection, authority, payer, owner, name, attrs}) => new TransactionInstruction({programId: C.MPL_CORE_ID,
    keys: [w(asset, true), collection ? w(collection) : r(C.MPL_CORE_ID), authority ? r(authority, true) : r(C.MPL_CORE_ID), w(payer, true), r(owner), r(C.MPL_CORE_ID), r(SystemProgram.programId), r(C.MPL_CORE_ID)],
    data: Buffer.concat([Buffer.from([0, 0]), str(name), str('https://example.invalid/a.json'), attrs ? attributesPlugin(attrs) : Buffer.from([0])])});

// ---- Token-2022 + ATA
export const initMint2Ix = (mint, authority, decimals) => new TransactionInstruction({programId: C.TOKEN_2022_ID, keys: [w(mint)], data: Buffer.concat([Buffer.from([20, decimals]), authority.toBuffer(), Buffer.from([0])])});
export const createAtaIx = (payer, owner, mint) => new TransactionInstruction({programId: C.ATA_PROGRAM_ID,
    keys: [w(payer, true), w(C.ata(owner, mint)), r(owner), r(mint), r(SystemProgram.programId), r(C.TOKEN_2022_ID)], data: Buffer.from([1])});
export const mintToIx = (mint, dest, authority, amount) => new TransactionInstruction({programId: C.TOKEN_2022_ID, keys: [w(mint), w(dest), r(authority, true)], data: Buffer.concat([Buffer.from([7]), u64(amount)])});

// ---- FUB initialize / set_operator (admin)
const BPF_UPGRADEABLE = new PublicKey('BPFLoaderUpgradeab1e11111111111111111111111');
export function initializeIx(program, payer, upgradeAuthority, dustMint, a) {
    const programData = PublicKey.findProgramAddressSync([program.toBuffer()], BPF_UPGRADEABLE)[0];
    return new TransactionInstruction({programId: program, keys: [w(payer, true), r(upgradeAuthority, true), r(program), r(programData), w(C.configPda(program)), r(dustMint), r(C.TOKEN_2022_ID), r(SystemProgram.programId)],
        data: Buffer.concat([C.ixDisc('initialize'), a.admin.toBuffer(), a.treasury.toBuffer(), a.flobitCollection.toBuffer(), ...a.voucherTemplates.map(u64), a.islandProgram.toBuffer(), str(a.uriBase)])});
}
export const setOperatorIx = (program, admin, index, operator) => new TransactionInstruction({programId: program, keys: [r(admin, true), w(C.configPda(program))],
    data: Buffer.concat([C.ixDisc('set_operator'), Buffer.from([index]), operator.toBuffer()])});

const accountJson = (pubkey, owner, data) => ({pubkey: pubkey.toBase58(), account: {lamports: 10 * LAMPORTS_PER_SOL, data: [Buffer.from(data).toString('base64'), 'base64'], owner: owner.toBase58(), executable: false, rentEpoch: 0, space: data.length}});

/**
 * Start a validator and set the world up. Returns {rpc, conn, keys, ids, stop()}.
 * ports: rpcPort (default 18899).
 */
export async function startLocalnet({rpcPort = 18899, log = () => {}} = {}) {
    for (const f of [SO, CORE_SO, TOKEN22_SO, ATA_SO]) { if (!fs.existsSync(f)) { throw new Error('missing program binary ' + f); } }
    const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'solfub-localnet-'));
    const keys = Object.fromEntries(['upgrade', 'admin', 'operator', 'creator', 'buyer', 'treasury', 'mintAuth', 'collAuth', 'dust', 'flobits', 'islandColl', 'island', 'island2'].map((k) => [k, Keypair.generate()]));
    // synthesized islands config + island states (owner = the configured islands program id)
    const islandsCfg = Buffer.alloc(420);
    C.accountDisc('IslandConfig').copy(islandsCfg, 0);
    islandsCfg[8] = 1;
    keys.islandColl.publicKey.toBuffer().copy(islandsCfg, 135);
    const istate = (asset) => { const d = Buffer.alloc(8 + 1 + 32 + 1 + 64 + 120); C.accountDisc('IslandState').copy(d, 0); d[8] = 1; asset.toBuffer().copy(d, 9); return d; };
    const accounts = [
        accountJson(C.islandsConfigPda(FAKE_ISLANDS_ID), FAKE_ISLANDS_ID, islandsCfg),
        accountJson(C.islandStatePda(keys.island.publicKey, FAKE_ISLANDS_ID), FAKE_ISLANDS_ID, istate(keys.island.publicKey)),
        accountJson(C.islandStatePda(keys.island2.publicKey, FAKE_ISLANDS_ID), FAKE_ISLANDS_ID, istate(keys.island2.publicKey)),
    ];
    const args = ['--reset', '--quiet', '--ledger', path.join(dir, 'ledger'), '--rpc-port', String(rpcPort), '--faucet-port', String(rpcPort + 1001),
        '--gossip-port', String(rpcPort + 2001), '--dynamic-port-range', `${rpcPort + 3000}-${rpcPort + 3100}`,
        '--upgradeable-program', LOCAL_FUB_ID.toBase58(), SO, keys.upgrade.publicKey.toBase58(), '--bpf-program', C.MPL_CORE_ID.toBase58(), CORE_SO,
        '--bpf-program', C.TOKEN_2022_ID.toBase58(), TOKEN22_SO, '--bpf-program', C.ATA_PROGRAM_ID.toBase58(), ATA_SO];
    accounts.forEach((a, i) => { const f = path.join(dir, `acc${i}.json`); fs.writeFileSync(f, JSON.stringify(a)); args.push('--account', a.pubkey, f); });
    const proc = spawn(path.join(BIN, 'solana-test-validator'), args, {stdio: ['ignore', 'ignore', 'pipe'], cwd: dir});
    let stderr = '';
    proc.stderr.on('data', (d) => { stderr += d; });
    const rpc = `http://127.0.0.1:${rpcPort}`;
    const conn = new Connection(rpc, 'confirmed');
    const t0 = Date.now();
    for (;;) {
        try { await conn.getSlot(); break; } catch (e) { /* not up yet */ }
        if (proc.exitCode !== null) { throw new Error('validator exited: ' + stderr.slice(-500)); }
        if (Date.now() - t0 > 90000) { proc.kill('SIGKILL'); throw new Error('validator did not start'); }
        await new Promise((res) => setTimeout(res, 500));
    }
    log('validator up at ' + rpc);
    const stop = async () => { proc.kill('SIGTERM'); await new Promise((res) => setTimeout(res, 800)); fs.rmSync(dir, {recursive: true, force: true}); };

    const confirm = async (sig) => {
        for (let i = 0; i < 600; i++) {
            const st = (await conn.getSignatureStatuses([sig])).value[0];
            if (st && st.err) { throw new Error('setup tx failed: ' + JSON.stringify(st.err)); }
            if (st && (st.confirmationStatus === 'confirmed' || st.confirmationStatus === 'finalized')) { return sig; }
            await new Promise((res) => setTimeout(res, 250));
        }
        throw new Error('setup tx not confirmed');
    };
    // programs loaded at genesis become callable after the first slots
    while ((await conn.getSlot()) < 3) { await new Promise((res) => setTimeout(res, 300)); }
    const send = async (ixs, signers) => {
        const tx = C.buildV0NoAlt(signers[0].publicKey, (await conn.getLatestBlockhash()).blockhash, ixs);
        tx.sign(signers);
        return confirm(await conn.sendRawTransaction(tx.serialize()));
    };
    try {
        for (const k of ['upgrade', 'admin', 'operator', 'creator', 'buyer', 'treasury', 'mintAuth', 'collAuth']) {
            await confirm(await conn.requestAirdrop(keys[k].publicKey, 20 * LAMPORTS_PER_SOL));
        }
        const rent82 = await conn.getMinimumBalanceForRentExemption(82);
        await send([SystemProgram.createAccount({fromPubkey: keys.mintAuth.publicKey, newAccountPubkey: keys.dust.publicKey, lamports: rent82, space: 82, programId: C.TOKEN_2022_ID}),
            initMint2Ix(keys.dust.publicKey, keys.mintAuth.publicKey, 8)], [keys.mintAuth, keys.dust]);
        await send([coreCreateCollectionIx(keys.flobits.publicKey, keys.collAuth.publicKey, keys.collAuth.publicKey, 'Flobits (localnet)'),
            coreCreateCollectionIx(keys.islandColl.publicKey, keys.collAuth.publicKey, keys.collAuth.publicKey, 'Asteroid Islands (localnet)')], [keys.collAuth, keys.flobits, keys.islandColl]);
        await send([coreCreateIx({asset: keys.island.publicKey, collection: keys.islandColl.publicKey, authority: keys.collAuth.publicKey, payer: keys.collAuth.publicKey, owner: keys.creator.publicKey, name: 'Asteroid K313/0001'}),
            coreCreateIx({asset: keys.island2.publicKey, collection: keys.islandColl.publicKey, authority: keys.collAuth.publicKey, payer: keys.collAuth.publicKey, owner: keys.creator.publicKey, name: 'Asteroid K313/0002'})],
        [keys.collAuth, keys.island, keys.island2]);
        await send([initializeIx(LOCAL_FUB_ID, keys.upgrade.publicKey, keys.upgrade.publicKey, keys.dust.publicKey, {
            admin: keys.admin.publicKey, treasury: keys.treasury.publicKey, flobitCollection: keys.flobits.publicKey, voucherTemplates: [72n, 73n, 74n],
            islandProgram: FAKE_ISLANDS_ID, uriBase: 'https://localnet.invalid/sol/'})], [keys.upgrade]);
        await send([setOperatorIx(LOCAL_FUB_ID, keys.admin.publicKey, 0, keys.operator.publicKey)], [keys.admin]);
        for (const o of [keys.treasury, keys.creator, keys.buyer]) { await send([createAtaIx(keys.mintAuth.publicKey, o.publicKey, keys.dust.publicKey)], [keys.mintAuth]); }
        await send([mintToIx(keys.dust.publicKey, C.ata(keys.buyer.publicKey, keys.dust.publicKey), keys.mintAuth.publicKey, 100000n * 10n ** 8n)], [keys.mintAuth]);
    } catch (e) {
        await stop();
        throw e;
    }
    const mintVoucher = async (owner, template, flowId) => {
        const a = Keypair.generate();
        await send([coreCreateIx({asset: a.publicKey, collection: keys.flobits.publicKey, authority: keys.collAuth.publicKey, payer: keys.collAuth.publicKey, owner,
            name: 'FUB Voucher', attrs: {flow_id: flowId, template_id: template}})], [keys.collAuth, a]);
        return a.publicKey;
    };
    return {rpc, conn, keys, program: LOCAL_FUB_ID, islandsProgram: FAKE_ISLANDS_ID, send, mintVoucher, stop};
}
