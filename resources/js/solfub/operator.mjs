// Operator sync (node only): writes a committed draft to the FUB program with a REGISTERED operator key, one op per
// transaction, re-reading the chain between ops (resumable, idempotent). Used by bin/solfub-operator.mjs and the
// localnet harness. The key never leaves this process; nothing here prints it.
import {PublicKey, VersionedTransaction} from '@solana/web3.js';
import {Buffer} from 'buffer';
import * as C from './client.mjs';
import {nextOp, applyOp, afterOp, planAll, opLabel, inputOf} from './plan.mjs';

const BPF_UPGRADEABLE = new PublicKey('BPFLoaderUpgradeab1e11111111111111111111111');

/** Upgrade authority of the program (null if immutable / not upgradeable). */
export async function upgradeAuthorityOf(conn, program) {
    const p = await conn.getAccountInfo(new PublicKey(program));
    if (!p || !p.owner.equals(BPF_UPGRADEABLE) || p.data.length < 36) { return null; }
    const pd = await conn.getAccountInfo(new PublicKey(p.data.subarray(4, 36)));
    if (!pd || pd.data.length < 45 || pd.data[12] !== 1) { return null; }
    return new PublicKey(pd.data.subarray(13, 45));
}

/**
 * Refuses keys that must never act as the operator: the program's admin, its upgrade authority (= the shared deployer)
 * and anything not registered in config.operators (unless dry run). Returns the config.
 */
export async function checkOperator(chain, operator, {requireRegistered = true} = {}) {
    const cfg = await chain.config(true);
    const op = new PublicKey(operator);
    if (op.equals(cfg.admin)) { throw new Error('Refusing: this key is the FUB admin, not an operator key'); }
    const ua = await upgradeAuthorityOf(chain.conn, chain.program);
    if (ua && op.equals(ua)) { throw new Error('Refusing: this key is the program upgrade authority (deployer); use a dedicated operator key'); }
    const registered = cfg.operators.some((k) => k.equals(op));
    if (!registered && requireRegistered) { throw new Error('This key is not a registered operator of the FUB program (config.operators)'); }
    return {cfg, registered};
}

/** Instructions for one op (the chunk init is its own op). */
export function opInstructions(txCfg, operator, fub, op) {
    switch (op.kind) {
    case 'init_chunk': return [C.initItemChunkIx(txCfg, operator, fub, op.chunk)];
    case 'set_info': return [C.setInfoIx(txCfg, operator, fub, op.name, Buffer.from(op.infoHash, 'hex'))];
    case 'set_layers': return [C.setLayersIx(txCfg, operator, fub, op.layers, Buffer.from(op.namesHash, 'hex'))];
    case 'set_options': return [C.setOptionsIx(txCfg, operator, fub, op.royaltyBps, op.unique, op.maxSupply, op.license)];
    case 'remove': return [C.removeItemIx(txCfg, operator, fub, op.item)];
    default: return null; // put / replace need the layer slot: see itemInstruction
    }
}
function itemInstruction(txCfg, operator, state, op) {
    const layer = state.f.layers.find((l) => l.key === op.input.layer);
    if (!layer) { throw new Error('Layer ' + op.input.layer + ' is not on chain yet'); }
    const input = inputOf(op.input, layer.slot);
    const meta = Buffer.from(op.metaHash, 'hex');
    return [op.kind === 'put' ? C.putItemIx(txCfg, operator, state.fub, op.item, input, meta) : C.replaceItemIx(txCfg, operator, state.fub, op.item, input, meta)];
}

/** sanity of the site document against the chain */
export function checkDoc(doc, state, program) {
    if (!doc || !doc.fub || doc.fub !== state.fub) { throw new Error('The draft document is for another FUB account'); }
    if (doc.programId && doc.programId !== new PublicKey(program).toBase58()) { throw new Error('The draft document is for another FUB program'); }
    if (doc.creator && doc.creator !== state.f.creator.toBase58()) { throw new Error('The FUB creator on chain is not the draft owner'); }
    for (const it of doc.items) {
        if (!/^[0-9a-f]{64}$/.test(it.sha256) || !/^[0-9a-f]{64}$/.test(it.metaHash)) { throw new Error('Bad hash in the draft document'); }
    }
}

/**
 * Run the sync. opts = {chain, signer: {publicKey, sign(tx)}, doc, send: bool, maxOps, report(entry), log(text)}
 * Returns {ops: [{op, signature?}], inSync: bool, plan?}
 */
export async function runOperator({chain, signer, doc, send = false, maxOps = 50, report = async () => {}, log = () => {}}) {
    await chain.assert();
    const {cfg, registered} = await checkOperator(chain, signer.publicKey, {requireRegistered: send});
    if (!registered) { log('note: this key is not registered as an operator yet; dry run only'); }
    const txCfg = chain.txCfg(cfg);
    let state = await chain.fub(doc.fub);
    if (!state) { throw new Error('FUB account not found on chain: ' + doc.fub); }
    checkDoc(doc, state, chain.program);
    if (!send) {
        const plan = planAll(doc, state);
        plan.ops.forEach((op, i) => log(String(i + 1).padStart(3) + '. ' + opLabel(op)));
        log(plan.ops.length ? 'manifest after sync: ' + plan.manifest : 'already in sync');
        let simulated = null;
        if (plan.ops.length) {
            const op = plan.ops[0];
            const ixs = opInstructions(txCfg, signer.publicKey, state.fub, op) || itemInstruction(txCfg, signer.publicKey, state, op);
            const tx = C.buildV0NoAlt(signer.publicKey, await chain.blockhash(), ixs);
            C.assertFits(tx);
            simulated = await chain.simulate(tx);
            const e = simulated.err ? (C.programError(simulated.logs) || {text: JSON.stringify(simulated.err)}).text : 'ok';
            log('simulation of op 1 (read-only): ' + e);
        }
        return {ops: plan.ops.map((op) => ({op})), inSync: !plan.ops.length, plan, simulated};
    }
    const done = [];
    for (let i = 0; i < maxOps; i++) {
        const op = nextOp(doc, state);
        if (!op) { return {ops: done, inSync: true, doc}; }
        const ixs = opInstructions(txCfg, signer.publicKey, state.fub, op) || itemInstruction(txCfg, signer.publicKey, state, op);
        const tx = C.buildV0NoAlt(signer.publicKey, await chain.blockhash(), ixs);
        C.assertFits(tx);
        const preflight = await chain.simulate(tx);
        if (preflight.err) { throw new Error('Unsigned operator simulation failed at ' + opLabel(op) + '; nothing signed for this operation'); }
        signer.sign(tx);
        let signature;
        try {
            signature = await chain.sendSigned(tx.serialize());
        } catch (e) {
            const pe = C.programError(e.logs || e.err || e.message);
            const msg = pe ? pe.text + ' (' + pe.name + ')' : e.message;
            await report({op, ok: false, error: msg});
            throw new Error('op "' + opLabel(op) + '" failed: ' + msg);
        }
        log('ok  ' + opLabel(op) + '  ' + signature);
        const entry = {op, ok: true, signature};
        done.push(entry);
        await report(entry);
        doc = afterOp(doc, op);
        state = await chain.fub(doc.fub);
    }
    return {ops: done, inSync: !nextOp(doc, state), doc};
}

export {applyOp};
/** Keypair-backed signer (the CLI loads the file; this never exposes the secret). */
export const keypairSigner = (kp) => ({publicKey: kp.publicKey, sign: (tx) => { if (tx instanceof VersionedTransaction) { tx.sign([kp]); } else { tx.partialSign(kp); } }});
