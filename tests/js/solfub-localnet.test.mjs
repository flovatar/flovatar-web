// SOLFUB_LOCALNET=1 node --test tests/js/solfub-localnet.test.mjs
// The web's Solana FUB code (client, chain reader, operator sync, publish check) against the REAL FUB program on a
// throwaway local validator (tools/solfub/localnet.mjs): commit -> operator sync -> manifest check -> publish -> ĐUST
// mint with the exact 95 / 2.5 / 2.5 split -> combo taken -> staged addition. Throwaway keys only; skipped without
// SOLFUB_LOCALNET=1 (needs solana-test-validator and the program binary).
import test from 'node:test';
import assert from 'node:assert/strict';
import crypto from 'node:crypto';
import {Keypair, PublicKey} from '@solana/web3.js';
import {Buffer} from 'buffer';
import * as C from '../../resources/js/solfub/client.mjs';
import {createChain} from '../../resources/js/solfub/chain.mjs';
import {planAll, verifyPublish, publishBlockers, nextOp} from '../../resources/js/solfub/plan.mjs';
import {runOperator, keypairSigner, checkOperator} from '../../resources/js/solfub/operator.mjs';
import {startLocalnet} from '../../tools/solfub/localnet.mjs';

const on = process.env.SOLFUB_LOCALNET === '1';
const sha = (s) => crypto.createHash('sha256').update(s).digest('hex');
const D = 10n ** 8n;

test('localnet: commit -> operator sync -> publish -> mint (real program)', {skip: !on && 'set SOLFUB_LOCALNET=1', timeout: 1200000}, async (t) => {
    const L = await startLocalnet({rpcPort: Number(process.env.SOLFUB_TEST_PORT || 18899), log: (m) => t.diagnostic(m)});
    try {
        const {keys, program} = L;
        const chain = createChain({connection: L.conn, programId: program, cluster: 'localnet'});
        await chain.assert();
        const cfg = await chain.config();
        assert.equal(cfg.dustDecimals, 8);
        assert.equal(cfg.operators.length, 1);
        const txCfg = chain.txCfg(cfg);
        const send = async (ixs, signer, cu) => {
            const tx = C.buildV0NoAlt(signer.publicKey, await chain.blockhash(), ixs, cu);
            const size = C.assertFits(tx);
            assert.equal(tx.message.addressTableLookups.length, 0);
            tx.sign([signer]);
            return {sig: await chain.sendSigned(tx.serialize()), size};
        };

        // wallet discovery: one real voucher (template 72), one Flobit that is not a voucher, two free islands
        const voucher = await L.mintVoucher(keys.creator.publicKey, 72, 197);
        await L.mintVoucher(keys.creator.publicKey, 99, 198);
        const assets = await chain.walletAssets(keys.creator.publicKey);
        assert.deepEqual(assets.vouchers.map((v) => v.address), [voucher.toBase58()]);
        assert.equal(assets.vouchers[0].rarity, 'common');
        assert.equal(assets.islands.length, 2);
        assert.ok(assets.islands.every((i) => i.free));
        const island = assets.islands.find((i) => i.address === keys.island.publicKey.toBase58());

        // commit (creator signs, plain v0, no ALT)
        const commit = await send([C.fubCommitIx(txCfg, keys.creator.publicKey, island.address, island.state, [voucher], 'Orbit Pets')], keys.creator, C.CU.commit(1));
        t.diagnostic('commit tx ' + commit.size + ' B');
        const fub = C.fubPda(island.address, program).toBase58();
        let state = await chain.fub(fub);
        assert.equal(state.f.status, 'building');
        assert.equal(state.f.slots, 25);
        assert.equal(state.f.creator.toBase58(), keys.creator.publicKey.toBase58());
        assert.equal((await chain.walletAssets(keys.creator.publicKey)).islands.find((i) => i.address === island.address).free, false);
        assert.equal(await chain.fubAddressById(Number(state.f.id)), fub);

        // the draft document the site serves to the operator
        const svg = (k) => `<g><circle cx="1500" cy="1500" r="${100 + k}"/></g>`;
        const item = (draftId, layer, price, extra = {}) => ({draftId, layer, name: 'Item ' + draftId, size: Buffer.byteLength(svg(draftId)), sha256: sha(svg(draftId)),
            price: String(BigInt(price) * D), ceiling: String(BigInt(price) * D), curveBps: 0, cap: 0, large: false, aiAssisted: false,
            metaJson: JSON.stringify({v: 1, name: 'Item ' + draftId}), metaHash: sha(JSON.stringify({v: 1, name: 'Item ' + draftId})), chainItemId: null, syncedMetaHash: null, ...extra});
        let doc = {fub, programId: program.toBase58(), creator: keys.creator.publicKey.toBase58(), draftId: 1,
            info: {name: 'Orbit Pets', json: '{"v":1}', hash: sha('{"v":1}')},
            layers: [{key: 'bg', required: true}, {key: 'body', required: true}, {key: 'hat', required: false}], namesJson: '{"n":1}', namesHash: sha('{"n":1}'),
            options: {royaltyBps: 500, unique: true, maxSupply: 300, license: 'holder-commercial'},
            items: [item(1, 'bg', 5), item(2, 'body', 20), item(3, 'hat', 12), item(4, 'body', 7, {curveBps: 250, ceiling: String(50n * D), cap: 10})], synced: {}};
        const predicted = planAll(doc, state);

        // operator guards: admin key, upgrade authority (deployer) and unregistered keys are refused
        await assert.rejects(checkOperator(chain, keys.admin.publicKey), /admin/);
        await assert.rejects(checkOperator(chain, keys.upgrade.publicKey), /upgrade authority/);
        await assert.rejects(runOperator({chain, signer: keypairSigner(Keypair.generate()), doc, send: true}), /not a registered operator/);
        const dry = await runOperator({chain, signer: keypairSigner(keys.operator), doc, send: false});
        assert.equal(dry.ops.length, predicted.ops.length);
        assert.equal(dry.simulated.err, null, 'first op simulates fine');

        // real sync
        const run = await runOperator({chain, signer: keypairSigner(keys.operator), doc, send: true, log: (m) => t.diagnostic(m)});
        assert.equal(run.inSync, true);
        doc = run.doc;
        state = await chain.fub(fub);
        assert.equal(state.f.manifest.toString('hex'), predicted.manifest, 'the web simulation predicts the program manifest exactly');
        assert.equal(nextOp(doc, state), null);
        assert.deepEqual(publishBlockers(state.f), []);
        const events = await chain.manifestEvents(fub);
        const v = verifyPublish(doc, state, events);
        assert.deepEqual(v.problems, []);
        assert.equal(v.manifest, state.f.manifest.toString('hex'));
        assert.equal(events[0].op, C.OP.COMMIT);

        // publish: a stale manifest is refused, the verified one goes through
        const tos = Buffer.from(sha('creator terms v1'), 'hex');
        await assert.rejects(send([C.fubPublishIx(txCfg, keys.creator.publicKey, fub, Buffer.alloc(32, 1), tos)], keys.creator, C.CU.publish),
            (e) => (C.programError(e.err || e.message) || {}).name === 'ManifestMismatch');
        await send([C.fubPublishIx(txCfg, keys.creator.publicKey, fub, Buffer.from(v.manifest, 'hex'), tos)], keys.creator, C.CU.publish);
        state = await chain.fub(fub);
        assert.equal(state.f.status, 'open');
        assert.equal(state.f.tosHash.toString('hex'), tos.toString('hex'));

        // mint: picks in z order, exact split
        const bg = doc.items.find((i) => i.draftId === 1).chainItemId, body = doc.items.find((i) => i.draftId === 2).chainItemId;
        const price = state.records[bg].price + state.records[body].price;
        const before = {buyer: (await chain.dustOf(keys.buyer.publicKey)).amount, creator: (await chain.dustOf(keys.creator.publicKey)).amount,
            treasury: (await chain.dustOf(keys.treasury.publicKey)).amount, supply: BigInt((await L.conn.getTokenSupply(cfg.dustMint)).value.amount)};
        const m = await send([C.funMintIx(txCfg, keys.buyer.publicKey, fub, state.f, [bg, body], price)], keys.buyer, C.CU.mint(2));
        t.diagnostic('mint tx ' + m.size + ' B');
        const after = {buyer: (await chain.dustOf(keys.buyer.publicKey)).amount, creator: (await chain.dustOf(keys.creator.publicKey)).amount,
            treasury: (await chain.dustOf(keys.treasury.publicKey)).amount, supply: BigInt((await L.conn.getTokenSupply(cfg.dustMint)).value.amount)};
        const fee = price * 250n / 10000n;
        assert.equal(before.buyer - after.buyer, price);
        assert.equal(after.treasury - before.treasury, fee);
        assert.equal(before.supply - after.supply, fee);
        assert.equal(after.creator - before.creator, price - 2n * fee);
        state = await chain.fub(fub);
        assert.equal(state.f.minted, 1);
        const fun = await L.conn.getAccountInfo(C.funPda(fub, 1, program));
        assert.equal(C.decodeCoreAsset(fun.data).owner.toBase58(), keys.buyer.publicKey.toBase58());
        // same combination again: unique FUB -> ComboTaken; price cap below the quote -> PriceAboveMax
        await assert.rejects(send([C.funMintIx(txCfg, keys.buyer.publicKey, fub, state.f, [bg, body], price)], keys.buyer, C.CU.mint(2)), (e) => (C.programError(e.err || e.message) || {}).name === 'ComboTaken');
        const hat = doc.items.find((i) => i.draftId === 3).chainItemId;
        const p3 = state.records[bg].price + state.records[body].price + state.records[hat].price;
        await assert.rejects(send([C.funMintIx(txCfg, keys.buyer.publicKey, fub, state.f, [bg, body, hat], p3 - 1n)], keys.buyer, C.CU.mint(3)), (e) => (C.programError(e.err || e.message) || {}).name === 'PriceAboveMax');

        // after publish: the operator stages a new item into an existing layer -> pending chain
        doc.items.push(item(5, 'hat', 9));
        const add = await runOperator({chain, signer: keypairSigner(keys.operator), doc, send: true});
        assert.equal(add.ops.length, 1);
        state = await chain.fub(fub);
        assert.equal(state.f.staged, 1);
        const ev2 = await chain.manifestEvents(fub);
        const v2 = verifyPublish(add.doc, state, ev2);
        assert.deepEqual(v2.problems, []);
        assert.equal(v2.pending, state.f.pending.toString('hex'));
    } finally {
        await L.stop();
    }
});
