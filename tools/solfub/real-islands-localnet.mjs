// LOOPBACK-ONLY fixture: the REAL FUB program + the REAL Asteroid Islands program on a throwaway solana-test-validator
// (docs/SOLFUB-CPI-TEST.md). Nothing is synthesized on the Islands side: islands::initialize -> create_collection ->
// create_template (incl. the disabled FUB buildings) -> set_settings(fub_authority = FUB authority PDA, fub_building)
// -> unpause -> a real islands::terraform burns a TerraKit deed and mints the Island. FUB is initialized with
// island_program = the real Islands id and set_sources(attach_cpi = true), so fub_commit must CPI islands::attach_fub.
//
// Disposable in-memory keypairs only, isolated temp ledger, 127.0.0.1 ports of its own (default 28650 + offsets),
// never a devnet/mainnet RPC, never a file keypair. Program binaries are read-only:
//   SOLFUB_PROGRAM_SO (default ~/work/fs-fub/target/deploy/fub.so, localnet id ATKC…)
//   SOLFUB_ISLANDS_SO (default ~/work/fs-fub/target/deploy/islands.so, localnet id AQ72…)
//   SOLFUB_MPL_CORE_SO, SOLFUB_TOKEN2022_SO, SOLFUB_ATA_SO (same defaults as tools/solfub/localnet.mjs)
import {spawn} from 'node:child_process';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import {Connection, Keypair, PublicKey, SystemProgram, TransactionInstruction, LAMPORTS_PER_SOL} from '@solana/web3.js';
import {Buffer} from 'buffer';
import * as C from '../../resources/js/solfub/client.mjs';
import {coreCreateCollectionIx, coreCreateIx, initMint2Ix, createAtaIx, mintToIx, initializeIx as fubInitializeIx, setOperatorIx, LOCAL_FUB_ID} from './localnet.mjs';

export const REAL_ISLANDS_ID = new PublicKey('AQ72AVGnvJt8amXD8CUnAdpmwP7ZmQkC4Re6SAnSgE5c'); // islands.so default (non-devnet) declare_id
const HOME = os.homedir();
const BIN = process.env.SOLANA_BIN || path.join(HOME, '.local/share/solana/install/active_release/bin');
const FUB_SO = process.env.SOLFUB_PROGRAM_SO || path.join(HOME, 'work/fs-fub/target/deploy/fub.so');
const ISLANDS_SO = process.env.SOLFUB_ISLANDS_SO || path.join(HOME, 'work/fs-fub/target/deploy/islands.so');
const CORE_SO = process.env.SOLFUB_MPL_CORE_SO || path.join(HOME, 'work/fs-fub/tests/fixtures/mpl_core.so');
const SPL_DIR = process.env.SOLFUB_SPL_DIR || path.join(HOME, '.cargo/registry/src/index.crates.io-1949cf8c6b5b557f/litesvm-0.15.0/src/programs/elf');
const TOKEN22_SO = process.env.SOLFUB_TOKEN2022_SO || path.join(SPL_DIR, 'spl_token_2022-11.0.0.so');
const ATA_SO = process.env.SOLFUB_ATA_SO || path.join(SPL_DIR, 'spl_associated_token_account-1.1.1.so');

// Islands ids used by the program's own LiteSVM suite (tests-islands/src/lib.rs)
export const ISL = {L_SKY: 0, L_BASE: 1, L_STRUCTURE: 2, L_FUB: 3, L_DISPLAY: 6, T_SKY: 1, T_BASE_C: 2, T_DISPLAY: 7, T_FUB_LOT_C: 9, T_FUB_BLD_C: 12, T_FUB_BLD_E: 13, T_FUB_BLD_L: 14, DEED_C: 592n};
const ANY = 3;
const TEMPLATES = [ // id, layer, rarity, size, enabled
    [ISL.T_SKY, ISL.L_SKY, ANY, 10000, true], [ISL.T_BASE_C, ISL.L_BASE, 0, 50000, true], [ISL.T_DISPLAY, ISL.L_DISPLAY, ANY, 20000, true],
    [ISL.T_FUB_LOT_C, ISL.L_FUB, 0, 5000, true], [ISL.T_FUB_BLD_C, ISL.L_FUB, 0, 30000, false], [ISL.T_FUB_BLD_E, ISL.L_FUB, 1, 30000, false], [ISL.T_FUB_BLD_L, ISL.L_FUB, 2, 30000, false],
];
export const FUB_VOUCHER_TEMPLATES = [589n, 590n, 591n];

const u8 = (x) => Buffer.from([x]);
const u16 = (x) => { const b = Buffer.alloc(2); b.writeUInt16LE(x); return b; };
const u32 = (x) => { const b = Buffer.alloc(4); b.writeUInt32LE(x); return b; };
const u64 = (x) => { const b = Buffer.alloc(8); b.writeBigUInt64LE(BigInt(x)); return b; };
const str = (s) => { const b = Buffer.from(s, 'utf8'); return Buffer.concat([u32(b.length), b]); };
const w = (k, s = false) => ({pubkey: k, isSigner: s, isWritable: true});
const r = (k, s = false) => ({pubkey: k, isSigner: s, isWritable: false});
const pda = (seeds, program) => PublicKey.findProgramAddressSync(seeds, program)[0];
const BPF_UPGRADEABLE = new PublicKey('BPFLoaderUpgradeab1e11111111111111111111111');

// ---- islands instruction builders (Anchor discriminators = sha256("global:<name>")[..8], same as C.ixDisc)
export const islandsPda = {
    config: (p = REAL_ISLANDS_ID) => pda([Buffer.from('config')], p),
    authority: (p = REAL_ISLANDS_ID) => pda([Buffer.from('authority')], p),
    collection: (p = REAL_ISLANDS_ID) => pda([Buffer.from('collection')], p),
    template: (id, p = REAL_ISLANDS_ID) => pda([Buffer.from('template'), u32(id)], p),
    island: (firstVoucher, p = REAL_ISLANDS_ID) => pda([Buffer.from('island'), firstVoucher.toBuffer()], p),
    istate: (island, p = REAL_ISLANDS_ID) => pda([Buffer.from('istate'), island.toBuffer()], p),
};
const iix = (name, keys, data, p = REAL_ISLANDS_ID) => new TransactionInstruction({programId: p, keys, data: Buffer.concat([C.ixDisc(name), data])});
const adminKeys = (admin, p = REAL_ISLANDS_ID) => [r(admin, true), w(islandsPda.config(p))];
export const islandsInitializeIx = (payer, upgradeAuthority, a, p = REAL_ISLANDS_ID) => iix('initialize', [w(payer, true), r(upgradeAuthority, true), r(p), r(pda([p.toBuffer()], BPF_UPGRADEABLE)), w(islandsPda.config(p)), r(SystemProgram.programId)],
    Buffer.concat([a.admin.toBuffer(), a.voucherCollection.toBuffer(), a.flovatarProgram.toBuffer(), ...a.deedTemplates.map(u64), str(a.uriBase)]), p);
export const islandsCreateCollectionIx = (admin, payer, p = REAL_ISLANDS_ID) => iix('create_collection',
    [r(admin, true), w(payer, true), w(islandsPda.config(p)), r(islandsPda.authority(p)), w(islandsPda.collection(p)), r(C.MPL_CORE_ID), r(SystemProgram.programId)],
    Buffer.concat([str('Asteroid Islands (loopback)'), str('https://loopback.invalid/island/collection.json')]), p);
export const islandsCreateTemplateIx = (admin, payer, [id, layer, rarity, size, enabled], p = REAL_ISLANDS_ID) => {
    const sha = Buffer.alloc(32); sha.writeUInt32LE(id);
    return iix('create_template', [r(admin, true), w(payer, true), w(islandsPda.config(p)), w(islandsPda.template(id, p)), r(SystemProgram.programId)],
        Buffer.concat([u32(id), u8(layer), u8(rarity), u32(size), sha, Buffer.alloc(32, 7), u8(enabled ? 1 : 0)]), p);
};
export const islandsSetPausedIx = (admin, paused, p = REAL_ISLANDS_ID) => iix('set_paused', adminKeys(admin, p), u16(paused), p);
/** Full SettingsArgs (Borsh): the current settings with fub_authority / fub_building replaced. */
export const islandsSetSettingsIx = (admin, s, p = REAL_ISLANDS_ID) => iix('set_settings', adminKeys(admin, p), Buffer.concat([
    Buffer.from(s.premiumSlots), Buffer.from(s.policies), Buffer.from(s.layerRequired), Buffer.from(s.layerAllowed), u8(s.sharedLayers), u8(s.mutableLayers), u8(s.tintRarities),
    ...s.sceneBudget.map(u32), u8(s.nameMax), u16(s.descriptionMax), str(s.designationPrefix), str(s.uriBase), s.fubAuthority.toBuffer(), ...s.fubBuilding.map(u32)]), p);
export function islandsTerraformIx(owner, voucherCollection, vouchers, layers, p = REAL_ISLANDS_ID) {
    const island = islandsPda.island(vouchers[0], p);
    const data = Buffer.concat([u8(vouchers.length), ...layers.map(u32), u8(0)]);
    return iix('terraform', [r(owner, true), w(owner, true), w(islandsPda.config(p)), r(islandsPda.authority(p)), w(islandsPda.collection(p)), w(voucherCollection), w(vouchers[0]),
        w(island), w(islandsPda.istate(island, p)), r(C.MPL_CORE_ID), r(SystemProgram.programId), ...vouchers.slice(1).map((v) => w(v)), ...layers.filter((t) => t).map((t) => w(islandsPda.template(t, p)))], data, p);
}
/** Islands IslandConfig, every settings field (mirrors ~/work/fs-fub/clients/islands decodeConfig). */
export function decodeIslandsSettings(data) {
    const d = Buffer.from(data); let o = 12;
    const pk = () => { const v = new PublicKey(d.subarray(o, o + 32)); o += 32; return v; };
    const n8 = () => d[o++], n16 = () => { const v = d.readUInt16LE(o); o += 2; return v; }, n32 = () => { const v = d.readUInt32LE(o); o += 4; return v; };
    const arr = (n, f) => [...Array(n)].map(f);
    const s = () => { const n = n32(); const v = d.subarray(o, o + n).toString('utf8'); o += n; return v; };
    const admin = pk(), paused = n16(), vouchersLocked = n8(), voucherCollection = pk(), flovatarProgram = pk(); o += 24;
    const islandCollection = pk(), fubAuthority = pk(), fubBuilding = arr(3, n32), totalSupply = n32(), minted = arr(3, n32);
    return {admin, paused, vouchersLocked, voucherCollection, flovatarProgram, islandCollection, fubAuthority, fubBuilding, totalSupply, minted,
        premiumSlots: arr(3, n8), policies: arr(3, n8), layerRequired: arr(8, n8), layerAllowed: arr(8, n8), sharedLayers: n8(), mutableLayers: n8(), tintRarities: n8(),
        sceneBudget: arr(3, n32), nameMax: n8(), descriptionMax: n16(), designationPrefix: s(), uriBase: s()};
}
/** Islands IslandState v1 at the ABI offsets attachment.mjs relies on: version @8, asset @9, rarity @46, layers 8 x u32 @86, fub @190. */
export function decodeIslandState(data) {
    const d = Buffer.from(data);
    const layers = [...Array(8)].map((_, i) => d.readUInt32LE(86 + 4 * i));
    return {version: d[8], asset: new PublicKey(d.subarray(9, 41)), rarity: d[46], layers, fubLayer: layers[ISL.L_FUB], fub: new PublicKey(d.subarray(190, 222))};
}

// ---- FUB set_sources (admin): same sources, island_program = real Islands, layout with attach_cpi = true
export const fubSetSourcesIx = (program, admin, cfg, islandProgram, attachCpi) => new TransactionInstruction({programId: program, keys: [r(admin, true), w(C.configPda(program))],
    data: Buffer.concat([C.ixDisc('set_sources'), cfg.flobitCollection.toBuffer(), ...cfg.voucherTemplates.map(u64), islandProgram.toBuffer(),
        cfg.islandLayout.disc, u16(cfg.islandLayout.versionOffset), u8(cfg.islandLayout.minVersion), u16(cfg.islandLayout.assetOffset), u8(attachCpi ? 1 : 0)])});

const accountExists = (f) => { if (!fs.existsSync(f)) { throw new Error('missing program binary ' + f); } };

/**
 * Start the loopback validator and build the real two-program world.
 * Returns {rpc, conn, keys, program, islandsProgram, send, mintFlobit, terraform, stop, evidence}.
 */
export async function startRealIslands({rpcPort = 28650, log = () => {}} = {}) {
    [FUB_SO, ISLANDS_SO, CORE_SO, TOKEN22_SO, ATA_SO].forEach(accountExists);
    const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'solfub-real-islands-'));
    const keys = Object.fromEntries(['fubUpgrade', 'islUpgrade', 'fubAdmin', 'islAdmin', 'operator', 'creator', 'buyer', 'treasury', 'mintAuth', 'collAuth', 'dust', 'flobits']
        .map((k) => [k, Keypair.generate()]));
    const ports = {rpc: rpcPort, faucet: rpcPort + 1001, gossip: rpcPort + 2001, dynamic: `${rpcPort + 3000}-${rpcPort + 3100}`};
    const args = ['--reset', '--quiet', '--bind-address', '127.0.0.1', '--ledger', path.join(dir, 'ledger'), '--rpc-port', String(ports.rpc), '--faucet-port', String(ports.faucet),
        '--gossip-port', String(ports.gossip), '--dynamic-port-range', ports.dynamic,
        '--upgradeable-program', LOCAL_FUB_ID.toBase58(), FUB_SO, keys.fubUpgrade.publicKey.toBase58(),
        '--upgradeable-program', REAL_ISLANDS_ID.toBase58(), ISLANDS_SO, keys.islUpgrade.publicKey.toBase58(),
        '--bpf-program', C.MPL_CORE_ID.toBase58(), CORE_SO, '--bpf-program', C.TOKEN_2022_ID.toBase58(), TOKEN22_SO, '--bpf-program', C.ATA_PROGRAM_ID.toBase58(), ATA_SO];
    const proc = spawn(path.join(BIN, 'solana-test-validator'), args, {stdio: ['ignore', 'ignore', 'pipe'], cwd: dir});
    let stderr = '';
    proc.stderr.on('data', (d) => { stderr += d; });
    const rpc = `http://127.0.0.1:${ports.rpc}`;
    const conn = new Connection(rpc, 'confirmed');
    let stopped = false;
    const stop = async () => {
        if (stopped) { return; }
        stopped = true;
        proc.kill('SIGTERM');
        await new Promise((res) => { if (proc.exitCode !== null) { res(); } else { proc.once('exit', res); setTimeout(() => { proc.kill('SIGKILL'); res(); }, 5000); } });
        fs.rmSync(dir, {recursive: true, force: true});
    };
    const t0 = Date.now();
    for (;;) {
        try { await conn.getSlot(); break; } catch (e) { /* not up yet */ }
        if (proc.exitCode !== null) { fs.rmSync(dir, {recursive: true, force: true}); throw new Error('validator exited: ' + stderr.slice(-800)); }
        if (Date.now() - t0 > 90000) { await stop(); throw new Error('validator did not start'); }
        await new Promise((res) => setTimeout(res, 500));
    }
    log('validator up at ' + rpc + ' (ledger ' + dir + ')');
    const evidence = {rpc, ports, ledgerDir: dir, programs: {fub: LOCAL_FUB_ID.toBase58(), islands: REAL_ISLANDS_ID.toBase58(), fubSo: FUB_SO, islandsSo: ISLANDS_SO}, setup: []};
    const confirm = async (sig) => {
        for (let i = 0; i < 600; i++) {
            const st = (await conn.getSignatureStatuses([sig])).value[0];
            if (st && st.err) {
                const tx = await conn.getTransaction(sig, {maxSupportedTransactionVersion: 0, commitment: 'confirmed'}).catch(() => null);
                const e = new Error('tx failed: ' + JSON.stringify(st.err) + '\n' + ((tx && tx.meta && tx.meta.logMessages) || []).join('\n'));
                e.err = st.err; e.logs = tx && tx.meta && tx.meta.logMessages;
                throw e;
            }
            if (st && (st.confirmationStatus === 'confirmed' || st.confirmationStatus === 'finalized')) { return sig; }
            await new Promise((res) => setTimeout(res, 250));
        }
        throw new Error('tx not confirmed');
    };
    while ((await conn.getSlot()) < 3) { await new Promise((res) => setTimeout(res, 300)); }
    const send = async (ixs, signers, label, cu) => {
        const tx = C.buildV0NoAlt(signers[0].publicKey, (await conn.getLatestBlockhash()).blockhash, ixs, cu);
        tx.sign(signers);
        const sig = await confirm(await conn.sendRawTransaction(tx.serialize(), {skipPreflight: true}));
        if (label) { evidence.setup.push({step: label, sig}); log(label + ': ' + sig); }
        return sig;
    };
    let flowId = 1000;
    const mintFlobit = async (owner, template) => {
        const a = Keypair.generate();
        await send([coreCreateIx({asset: a.publicKey, collection: keys.flobits.publicKey, authority: keys.collAuth.publicKey, payer: keys.collAuth.publicKey, owner,
            name: 'Flobit #' + (++flowId), attrs: {flow_id: flowId, template_id: String(template)}})], [keys.collAuth, a]);
        return a.publicKey;
    };
    const terraform = async (owner, deed, layers) => {
        await send([islandsTerraformIx(owner.publicKey, keys.flobits.publicKey, [deed], layers)], [owner], 'islands::terraform (real, burns deed ' + deed.toBase58() + ')', 400000);
        return islandsPda.island(deed);
    };
    try {
        for (const k of ['fubUpgrade', 'islUpgrade', 'fubAdmin', 'islAdmin', 'operator', 'creator', 'buyer', 'treasury', 'mintAuth', 'collAuth']) {
            await confirm(await conn.requestAirdrop(keys[k].publicKey, 20 * LAMPORTS_PER_SOL));
        }
        // shared voucher collection (TerraKit deeds + FUB vouchers both live in the Flobits collection, as on Flow)
        await send([coreCreateCollectionIx(keys.flobits.publicKey, keys.collAuth.publicKey, keys.collAuth.publicKey, 'Flobits (loopback)')], [keys.collAuth, keys.flobits], 'mpl-core: Flobits collection');
        // ĐUST mint (Token-2022, 8 decimals)
        const rent82 = await conn.getMinimumBalanceForRentExemption(82);
        await send([SystemProgram.createAccount({fromPubkey: keys.mintAuth.publicKey, newAccountPubkey: keys.dust.publicKey, lamports: rent82, space: 82, programId: C.TOKEN_2022_ID}),
            initMint2Ix(keys.dust.publicKey, keys.mintAuth.publicKey, 8)], [keys.mintAuth, keys.dust], 'token-2022: ĐUST mint');

        // ---- REAL Islands program
        const ia = keys.islAdmin;
        await send([islandsInitializeIx(ia.publicKey, keys.islUpgrade.publicKey, {admin: ia.publicKey, voucherCollection: keys.flobits.publicKey, flovatarProgram: PublicKey.default,
            deedTemplates: [ISL.DEED_C, 593n, 594n], uriBase: 'https://loopback.invalid/island/'})], [ia, keys.islUpgrade], 'islands::initialize');
        await send([islandsCreateCollectionIx(ia.publicKey, ia.publicKey)], [ia], 'islands::create_collection');
        await send(TEMPLATES.slice(0, 4).map((t) => islandsCreateTemplateIx(ia.publicKey, ia.publicKey, t)), [ia], 'islands::create_template x4');
        await send(TEMPLATES.slice(4).map((t) => islandsCreateTemplateIx(ia.publicKey, ia.publicKey, t)), [ia], 'islands::create_template x3 (FUB buildings, disabled)');
        const s0 = decodeIslandsSettings((await conn.getAccountInfo(islandsPda.config())).data);
        await send([islandsSetSettingsIx(ia.publicKey, {...s0, fubAuthority: C.authorityPda(LOCAL_FUB_ID), fubBuilding: [ISL.T_FUB_BLD_C, ISL.T_FUB_BLD_E, ISL.T_FUB_BLD_L]})], [ia],
            'islands::set_settings (trust FUB authority PDA, buildings 12/13/14)');
        await send([islandsSetPausedIx(ia.publicKey, 0)], [ia], 'islands::set_paused(0)');

        // ---- REAL FUB program: island_program = real Islands, then attach_cpi = true
        await send([fubInitializeIx(LOCAL_FUB_ID, keys.fubUpgrade.publicKey, keys.fubUpgrade.publicKey, keys.dust.publicKey, {
            admin: keys.fubAdmin.publicKey, treasury: keys.treasury.publicKey, flobitCollection: keys.flobits.publicKey, voucherTemplates: FUB_VOUCHER_TEMPLATES,
            islandProgram: REAL_ISLANDS_ID, uriBase: 'https://loopback.invalid/sol/'})], [keys.fubUpgrade], 'fub::initialize (island_program = real Islands)');
        const fcfg = C.decodeConfig((await conn.getAccountInfo(C.configPda(LOCAL_FUB_ID))).data);
        await send([fubSetSourcesIx(LOCAL_FUB_ID, keys.fubAdmin.publicKey, fcfg, REAL_ISLANDS_ID, true)], [keys.fubAdmin], 'fub::set_sources (attach_cpi = true)');
        await send([setOperatorIx(LOCAL_FUB_ID, keys.fubAdmin.publicKey, 0, keys.operator.publicKey)], [keys.fubAdmin], 'fub::set_operator(0)');
        for (const o of [keys.treasury, keys.creator, keys.buyer]) { await send([createAtaIx(keys.mintAuth.publicKey, o.publicKey, keys.dust.publicKey)], [keys.mintAuth]); }
        await send([mintToIx(keys.dust.publicKey, C.ata(keys.buyer.publicKey, keys.dust.publicKey), keys.mintAuth.publicKey, 100000n * 10n ** 8n)], [keys.mintAuth], 'token-2022: ĐUST to buyer');
    } catch (e) {
        await stop();
        throw e;
    }
    return {rpc, conn, keys, program: LOCAL_FUB_ID, islandsProgram: REAL_ISLANDS_ID, send, confirm, mintFlobit, terraform, stop, evidence};
}
