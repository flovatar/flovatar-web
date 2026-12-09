// SOLFUB_REAL_ISLANDS=1 node --test tests/js/solfub-real-islands.test.mjs
// The browser's permanent-link commit (attachment.mjs attachmentAccounts + client.mjs fubCommitIx, exactly as
// resources/js/solfub/index.js builds it) against the REAL FUB program and the REAL Asteroid Islands program on a
// loopback-only throwaway validator (tools/solfub/real-islands-localnet.mjs, docs/SOLFUB-CPI-TEST.md).
// Island is made by a real islands::terraform; the FUB is recorded by the real islands::attach_fub CPI.
// Writes evidence to tools/solfub/real-islands-evidence.json. Skipped without SOLFUB_REAL_ISLANDS=1.
import test from 'node:test';
import assert from 'node:assert/strict';
import crypto from 'node:crypto';
import fs from 'node:fs';
import {PublicKey} from '@solana/web3.js';
import {Buffer} from 'buffer';
import * as C from '../../resources/js/solfub/client.mjs';
import {createChain} from '../../resources/js/solfub/chain.mjs';
import {attachmentAccounts, readIslandLink} from '../../resources/js/solfub/attachment.mjs';
import {planAll, verifyPublish} from '../../resources/js/solfub/plan.mjs';
import {runOperator, keypairSigner} from '../../resources/js/solfub/operator.mjs';
import {startRealIslands, decodeIslandState, islandsPda, ISL, REAL_ISLANDS_ID} from '../../tools/solfub/real-islands-localnet.mjs';

const on = process.env.SOLFUB_REAL_ISLANDS === '1';
const EVIDENCE = new URL('../../tools/solfub/real-islands-evidence.json', import.meta.url);
const sha = (s) => crypto.createHash('sha256').update(s).digest('hex');
const D = 10n ** 8n;
// mpl-core burn leaves a 1-byte tombstone (key Uninitialized) instead of closing the account
const burned = (a) => a === null || (a.data.length <= 1 && a.data[0] === 0);
const errText = (e) => [e && e.message, ...((e && e.logs) || []), ...((e && e.transactionLogs) || [])].join('\n');

test('loopback: browser fubCommitIx + attachmentAccounts -> real islands::attach_fub CPI -> permanent FUB (1 voucher)', {skip: !on && 'set SOLFUB_REAL_ISLANDS=1', timeout: 900000}, async (t) => {
    const port = Number(process.env.SOLFUB_REAL_ISLANDS_PORT || 28650);
    const L = await startRealIslands({rpcPort: port, log: (m) => t.diagnostic(m)});
    const ev = {startedAt: new Date().toISOString(), ...L.evidence, commit: null, publishMint: null, notes: []};
    try {
        assert.match(L.rpc, /^http:\/\/127\.0\.0\.1:/, 'loopback only');
        const {keys, program, conn} = L;
        const creator = keys.creator;

        // a REAL island: TerraKit deed (template 592) burned by islands::terraform; one common FUB voucher (589)
        const deed = await L.mintFlobit(creator.publicKey, ISL.DEED_C);
        const island = await L.terraform(creator, deed, [ISL.T_SKY, ISL.T_BASE_C, 0, 0, 0, 0, ISL.T_DISPLAY, 0]);
        assert.ok(burned(await conn.getAccountInfo(deed)), 'terraform burned the deed');
        const voucher = await L.mintFlobit(creator.publicKey, 589n);

        // ---- exactly the browser path (index.js solfubStudio commit)
        const chain = createChain({connection: conn, programId: program, cluster: 'localnet'});
        await chain.assert();
        const cfg = await chain.config(true);
        assert.equal(cfg.islandLayout.attachCpi, true);
        assert.ok(cfg.islandProgram.equals(REAL_ISLANDS_ID));
        assert.ok(cfg.operators.some((k) => !k.equals(PublicKey.default)), 'an operator is registered');
        const assets = await chain.walletAssets(creator.publicKey);
        assert.deepEqual(assets.vouchers.map((v) => v.address), [voucher.toBase58()], 'wallet discovery: the FUB voucher (the deed is gone)');
        const isl = assets.islands.find((i) => i.address === island.toBase58());
        assert.ok(isl && isl.free, 'wallet discovery: the real island, free');
        assert.equal(isl.state, islandsPda.istate(island).toBase58());
        const txCfg = chain.txCfg(cfg);

        // the real FUB program refuses a commit without the CPI accounts (no voucher burned)
        const noCpi = C.buildV0NoAlt(creator.publicKey, await chain.blockhash(), [C.fubCommitIx(txCfg, creator.publicKey, isl.address, isl.state, [voucher], 'Orbit Pets')], C.CU.commit(1));
        noCpi.sign([creator]);
        await assert.rejects(chain.sendSigned(noCpi.serialize()), (e) => /IslandAccountsMissing/.test(errText(e)) || (C.programError(e.err || errText(e)) || {}).name === 'IslandAccountsMissing');
        assert.ok(!burned(await conn.getAccountInfo(voucher)), 'voucher intact after the refused commit');

        const stateKey = C.islandStatePda(isl.address, cfg.islandProgram);
        const [ic, stateBefore] = await Promise.all([chain.islandsConfig(true), conn.getAccountInfo(stateKey)]);
        const attach = attachmentAccounts(program, cfg, ic, isl.address, stateBefore);
        assert.ok(attach.fubTemplate.equals(islandsPda.template(ISL.T_FUB_BLD_C)), 'common island -> building 12');
        assert.equal(attach.oldTemplate, undefined, 'no lot on the fub layer');
        const before = decodeIslandState(stateBefore.data);
        const tx = C.buildV0NoAlt(creator.publicKey, await chain.blockhash(), [C.fubCommitIx(txCfg, creator.publicKey, isl.address, isl.state, [voucher], 'Orbit Pets', attach)], C.CU.commit(1));
        const size = C.assertFits(tx);
        assert.equal(tx.message.addressTableLookups.length, 0);
        tx.sign([creator]);
        const sig = await chain.sendSigned(tx.serialize());
        const fub = C.fubPda(isl.address, program).toBase58();

        // ---- readback (what index.js verifies, plus the full on-chain picture)
        const stateAfter = await conn.getAccountInfo(stateKey);
        const link = readIslandLink(cfg.islandProgram, isl.address, stateAfter);
        assert.equal(link.fub.toBase58(), fub, 'Islands program recorded the FUB account');
        const after = decodeIslandState(stateAfter.data);
        assert.equal(after.fubLayer, ISL.T_FUB_BLD_C, 'building on the fub layer');
        const asset = C.decodeCoreAsset((await conn.getAccountInfo(island)).data);
        assert.equal(asset.attributes.fub, String(ISL.T_FUB_BLD_C), 'island asset attribute fub');
        assert.ok(asset.owner.equals(creator.publicKey));
        assert.ok(burned(await conn.getAccountInfo(voucher)), 'voucher burned');
        const state = await chain.fub(fub);
        assert.equal(state.f.status, 'building');
        assert.equal(state.f.slots, 25);
        assert.ok(state.f.island.equals(island) && state.f.creator.equals(creator.publicKey));
        const txInfo = await conn.getTransaction(sig, {maxSupportedTransactionVersion: 0, commitment: 'confirmed'});
        const logs = txInfo.meta.logMessages;
        const cpiDepth = logs.find((l) => l.startsWith(`Program ${REAL_ISLANDS_ID.toBase58()} invoke [2]`));
        assert.ok(cpiDepth, 'Islands invoked at depth 2 (CPI from FUB)');
        assert.ok(logs.some((l) => /Instruction: AttachFub/.test(l)), 'attach_fub ran');
        assert.equal(txInfo.meta.err, null);
        const tmpl = await conn.getAccountInfo(islandsPda.template(ISL.T_FUB_BLD_C));
        const usage = tmpl.data.readUInt32LE(85);
        assert.equal(usage, 1, 'building template usage incremented');
        // permanent: the browser refuses a second link; a fresh voucher on the same island is refused by the program
        assert.throws(() => attachmentAccounts(program, cfg, ic, isl.address, stateAfter), /already has a permanent FUB/);
        assert.equal((await chain.walletAssets(creator.publicKey)).islands.find((i) => i.address === isl.address).free, false);
        const v2 = await L.mintFlobit(creator.publicKey, 589n);
        const again = C.buildV0NoAlt(creator.publicKey, await chain.blockhash(), [C.fubCommitIx(txCfg, creator.publicKey, isl.address, isl.state, [v2], 'Again', {...attach})], C.CU.commit(1));
        again.sign([creator]);
        await assert.rejects(chain.sendSigned(again.serialize()));
        assert.ok(!burned(await conn.getAccountInfo(v2)), 'second voucher intact');

        ev.commit = {signature: sig, slot: txInfo.slot, blockTime: txInfo.blockTime, txBytes: size, cuLimit: C.CU.commit(1), cuConsumed: txInfo.meta.computeUnitsConsumed,
            creator: creator.publicKey.toBase58(), island: isl.address, islandState: isl.state, voucherBurned: voucher.toBase58(), fub, fubId: Number(state.f.id),
            attachAccounts: Object.fromEntries(Object.entries(attach).filter(([, v]) => v).map(([k, v]) => [k, v.toBase58()])),
            islandStateBefore: {fub: before.fub.toBase58(), fubLayer: before.fubLayer, layers: before.layers},
            islandStateAfter: {fub: after.fub.toBase58(), fubLayer: after.fubLayer, layers: after.layers, rarity: after.rarity},
            islandAssetAttributes: asset.attributes, buildingTemplateUsage: usage, fubStatus: state.f.status, fubSlots: state.f.slots,
            readbackSlot: await conn.getSlot('confirmed'), cpiLog: cpiDepth, logs};
        t.diagnostic(`commit ${sig} slot ${txInfo.slot} ${size} B ${txInfo.meta.computeUnitsConsumed}/${C.CU.commit(1)} CU`);

        // ---- supplementary: operator sync -> publish -> fun_mint on the linked FUB
        try {
            const svg = (k) => `<g><circle cx="1500" cy="1500" r="${100 + k}"/></g>`;
            const item = (draftId, layer, price) => ({draftId, layer, name: 'Item ' + draftId, size: Buffer.byteLength(svg(draftId)), sha256: sha(svg(draftId)),
                price: String(BigInt(price) * D), ceiling: String(BigInt(price) * D), curveBps: 0, cap: 0, large: false, aiAssisted: false,
                metaJson: JSON.stringify({v: 1, name: 'Item ' + draftId}), metaHash: sha(JSON.stringify({v: 1, name: 'Item ' + draftId})), chainItemId: null, syncedMetaHash: null});
            let doc = {fub, programId: program.toBase58(), creator: creator.publicKey.toBase58(), draftId: 1, info: {name: 'Orbit Pets', json: '{"v":1}', hash: sha('{"v":1}')},
                layers: [{key: 'bg', required: true}, {key: 'body', required: true}], namesJson: '{"n":1}', namesHash: sha('{"n":1}'),
                options: {royaltyBps: 500, unique: true, maxSupply: 100, license: 'holder-commercial'}, items: [item(1, 'bg', 5), item(2, 'body', 20)], synced: {}};
            const predicted = planAll(doc, state);
            const run = await runOperator({chain, signer: keypairSigner(keys.operator), doc, send: true});
            assert.equal(run.inSync, true);
            doc = run.doc;
            let st = await chain.fub(fub);
            assert.equal(st.f.manifest.toString('hex'), predicted.manifest);
            const v = verifyPublish(doc, st, await chain.manifestEvents(fub));
            assert.deepEqual(v.problems, []);
            const sendAs = async (ixs, signer, cu) => { const x = C.buildV0NoAlt(signer.publicKey, await chain.blockhash(), ixs, cu); C.assertFits(x); x.sign([signer]); return chain.sendSigned(x.serialize()); };
            const tos = Buffer.from(sha('creator terms v1'), 'hex');
            const pubSig = await sendAs([C.fubPublishIx(txCfg, creator.publicKey, fub, Buffer.from(v.manifest, 'hex'), tos)], creator, C.CU.publish);
            st = await chain.fub(fub);
            assert.equal(st.f.status, 'open');
            const bg = doc.items[0].chainItemId, body = doc.items[1].chainItemId;
            const price = st.records[bg].price + st.records[body].price;
            const b0 = (await chain.dustOf(keys.buyer.publicKey)).amount;
            const mintSig = await sendAs([C.funMintIx(txCfg, keys.buyer.publicKey, fub, st.f, [bg, body], price)], keys.buyer, C.CU.mint(2));
            const b1 = (await chain.dustOf(keys.buyer.publicKey)).amount;
            assert.equal(b0 - b1, price);
            const fun = C.decodeCoreAsset((await conn.getAccountInfo(C.funPda(fub, 1, program))).data);
            assert.ok(fun.owner.equals(keys.buyer.publicKey));
            const linkStill = readIslandLink(cfg.islandProgram, isl.address, await conn.getAccountInfo(stateKey));
            assert.equal(linkStill.fub.toBase58(), fub);
            const mintTx = await conn.getTransaction(mintSig, {maxSupportedTransactionVersion: 0, commitment: 'confirmed'});
            ev.publishMint = {operatorOps: run.ops.length, manifest: v.manifest, publishSig: pubSig, mintSig, mintSlot: mintTx.slot, price: String(price),
                fun: C.funPda(fub, 1, program).toBase58(), funOwner: fun.owner.toBase58(), funName: fun.name, islandStillLinked: true};
            t.diagnostic(`publish ${pubSig}; fun_mint ${mintSig} slot ${mintTx.slot}`);
        } catch (e) {
            ev.publishMint = {error: errText(e).slice(0, 4000)};
            throw e;
        }
        ev.result = 'pass';
    } catch (e) {
        ev.result = 'fail';
        ev.error = errText(e).slice(0, 4000);
        throw e;
    } finally {
        ev.finishedAt = new Date().toISOString();
        delete ev.ledgerDir;
        fs.writeFileSync(EVIDENCE, JSON.stringify(ev, null, 1) + '\n');
        await L.stop();
    }
});
