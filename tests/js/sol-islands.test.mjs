// node --test tests/js/sol-islands.test.mjs — Asteroid Islands on Solana: the program client of the page
// (resources/js/sol-islands/program.mjs) against the Rust test-harness vectors of the flovatar-solana islands client,
// the plain-v0 / no-lookup-table / 1,232-byte rules, resident batching, error messages and the demo service.
import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import {fileURLToPath} from 'node:url';
import {Keypair, PublicKey, VersionedTransaction} from '@solana/web3.js';
import * as P from '../../resources/js/sol-islands/program.mjs';
import {bs58, isSolanaAddress, shortAddr} from '../../resources/js/sol-islands/wallet.mjs';
import {accountErrorMessage} from '../../resources/js/sol-account/account.mjs';
import {createMockApi, DEMO_ADDRESS} from '../../resources/js/sol-islands/api.mjs';
import {anchorsFor, sceneSvg} from '../../resources/js/sol-islands/scene.mjs';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const V = JSON.parse(fs.readFileSync(path.join(root, 'tests/js/fixtures/sol-islands-vectors.json'), 'utf8'));
const k = (n) => new PublicKey(Buffer.alloc(32, n));
const byName = (n) => V.instructions.find((x) => x.name === n);
const same = (name, ix) => {
    const want = byName(name);
    assert.equal(ix.programId.toBase58(), want.program, name + ' program');
    assert.equal(Buffer.from(ix.data).toString('hex'), want.data, name + ' data');
    assert.deepEqual(ix.keys.map((m) => ({pubkey: m.pubkey.toBase58(), signer: m.isSigner, writable: m.isWritable})), want.accounts, name + ' accounts');
};
const T = {SKY: 1, BASE_C: 2, BASE_L: 4, STRUCT_L: 6, DISPLAY: 7, FX: 8, SKY2: 15};
const program = V.program;

test('PDAs match the Rust harness', () => {
    assert.equal(P.configPda(program).toBase58(), V.pdas.config);
    assert.equal(P.authorityPda(program).toBase58(), V.pdas.authority);
    assert.equal(P.collectionPda(program).toBase58(), V.pdas.collection);
    assert.equal(P.templatePda(7, program).toBase58(), V.pdas.template_7);
    const island = P.islandPda(k(11), program);
    assert.equal(island.toBase58(), V.pdas.island_of_v1);
    assert.equal(P.istatePda(island, program).toBase58(), V.pdas.istate_of_island);
});

test('devnet PDAs (config, collection) are the deployed ones', () => {
    const dev = 'FH1QbyfWsJkmamkuTx9iYRyAKaWn6qnYhRDEvZwcvJv6';
    assert.equal(P.configPda(dev).toBase58(), 'EDYU6FeJSTPhLemVP9svvTq1yhDfkwJMyvgsa4gZYfCi');
    assert.equal(P.collectionPda(dev).toBase58(), '3NADGkzaW17ASTdJjQ3SesYy9ffLPoATtW4jwQGGPFYH');
});

test('owner instructions are byte-identical to the Rust harness', () => {
    const owner = k(1), payer = k(2);
    const island = P.islandPda(k(11), program);
    const voucherCollection = byName('terraform_1').accounts[5].pubkey;
    same('terraform_1', P.terraformIx({program, owner, vouchers: [k(11)], layers: [T.SKY, T.BASE_C, 0, 0, 0, 0, T.DISPLAY, 0], voucherCollection}));
    same('terraform_5_tint_sponsor', P.terraformIx({program, owner, payer, vouchers: [k(11), k(12), k(13), k(14), k(15)], layers: [T.SKY, T.BASE_L, T.STRUCT_L, 0, 0, T.FX, T.DISPLAY, 0], tint: '#5fb04a', voucherCollection}));
    same('set_layer_sky', P.setLayerIx({program, owner, island, layer: 'sky', templateId: T.SKY2, oldTemplate: T.SKY}));
    same('set_layer_remove_fx', P.setLayerIx({program, owner, island, layer: 'fx', templateId: 0, oldTemplate: T.FX}));
    same('clear_residents_some', P.clearResidentsIx({program, owner, island, slots: ['P1', 'S3']}));
    same('clear_residents_all', P.clearResidentsIx({program, owner, island, slots: []}));
    same('set_name', P.setNameIx({program, owner, island, name: 'Kaax Outpost · Île'}));
});

test('layer object → program order, tint parsing, slot grammar', () => {
    assert.deepEqual(P.layerArray({base: 79, sky: 104, display: 97, fx: 117}), [104, 79, 0, 0, 0, 117, 97, 0]);
    assert.deepEqual(P.hexToRgb('#EF2AC1'), [239, 42, 193]);
    assert.equal(P.hexToRgb('red'), null);
    assert.deepEqual(P.parseSlot('P3'), {kind: 0, index: 3});
    assert.deepEqual(P.parseSlot('S115'), {kind: 1, index: 115});
    assert.deepEqual(P.parseSlot('caretaker'), {kind: 2, index: 1});
    assert.throws(() => P.parseSlot('X1'));
    assert.throws(() => P.terraformIx({program, owner: k(1), vouchers: [k(1), k(2)], layers: {}, voucherCollection: k(3)}), /1 or 5/);
});

test('set_residents data: Core entries', () => {
    const ix = P.setResidentsIx({program, owner: k(1), island: k(9), entries: [{slot: 'P1', asset: k(21)}, {slot: 'S3', asset: k(22)}]});
    assert.equal(Buffer.from(ix.data).toString('hex'), '37ca6e86a6a3b06f' + '02000000' + '000100' + '010300');
    assert.equal(ix.keys.length, 6 + 2);
    assert.ok(ix.keys.slice(6).every((m) => !m.isSigner && !m.isWritable));
});

test('owner transactions: plain v0, NO lookup table, CU limit first, ≤ 1,232 B; worst terraform fits', () => {
    const owner = Keypair.generate().publicKey;
    const vouchers = [1, 2, 3, 4, 5].map(() => Keypair.generate().publicKey);
    const ix = P.terraformIx({program: 'FH1QbyfWsJkmamkuTx9iYRyAKaWn6qnYhRDEvZwcvJv6', owner, vouchers, layers: [104, 54, 91, 68, 93, 74, 96, 0], tint: '#ffffff', voucherCollection: Keypair.generate().publicKey});
    const {tx, size} = P.ownerTx({payer: owner, blockhash: Keypair.generate().publicKey.toBase58(), ixs: [ix], cuLimit: P.CU.terraform(5)});
    assert.equal(tx.version, 0);
    assert.equal(tx.message.addressTableLookups.length, 0);
    assert.ok(size <= 1232, 'size ' + size);
    assert.equal(tx.message.staticAccountKeys[0].toBase58(), owner.toBase58());
    const back = VersionedTransaction.deserialize(tx.serialize());
    assert.equal(back.message.compiledInstructions.length, 2);
    assert.equal(back.message.staticAccountKeys[back.message.compiledInstructions[0].programIdIndex].toBase58(), 'ComputeBudget111111111111111111111111111111');
    assert.equal(size, P.txSize(tx));
});

test('resident batches: 60 sets split into several plain v0 transactions, clears ride in the first', () => {
    const owner = Keypair.generate().publicKey;
    const sets = Array.from({length: 60}, (_, i) => ({slot: 'S' + (i + 1), asset: Keypair.generate().publicKey.toBase58()}));
    const txs = P.residentTxs({program: 'FH1QbyfWsJkmamkuTx9iYRyAKaWn6qnYhRDEvZwcvJv6', owner, island: Keypair.generate().publicKey, clears: ['P1', 'P2'], sets, blockhash: Keypair.generate().publicKey.toBase58()});
    assert.ok(txs.length >= 3 && txs.length <= 5, 'batches ' + txs.length);
    assert.equal(txs.reduce((n, t) => n + t.sets, 0), 60);
    assert.equal(txs[0].clears, 2);
    assert.ok(txs.slice(1).every((t) => t.clears === 0));
    assert.ok(txs.every((t) => t.size <= 1232 && t.tx.message.addressTableLookups.length === 0));
});

test('program errors → page messages', () => {
    assert.match(P.programErrorMessage({InstructionError: [1, {Custom: 6007}]}), /doesn.t hold one of the picked TerraKits/);
    assert.match(P.programErrorMessage('custom program error: 0x177a'), /Legendary TerraKits can.t be fused/);
    assert.match(P.programErrorMessage(null, ['Program log: AnchorError ... Error Number: 6036. Error Message: x']), /Flovatars only/);
    assert.match(P.programErrorMessage('Attempt to debit an account but found no record of a prior credit.'), /Not enough SOL/);
    assert.match(P.programErrorMessage('User rejected the request.'), /cancelled/);
    assert.equal(P.programErrorMessage('something else'), null);
});

test('wallet helpers', () => {
    const kp = Keypair.generate();
    assert.equal(bs58(kp.publicKey.toBytes()), kp.publicKey.toBase58());
    assert.equal(bs58(new Uint8Array(32)), '11111111111111111111111111111111');
    assert.ok(isSolanaAddress(kp.publicKey.toBase58()));
    assert.ok(!isSolanaAddress('0x2c6a4c4342aeca55'));
    assert.equal(shortAddr('A4K8xriGFToMLSkBq2kYsEriEQX2THzgCzF3SuJYD8Dy'), 'A4K8…D8Dy');
    assert.match(accountErrorMessage(new Error('Invalid email and code combination'), 'code'), /code is not right/);
});

const CFG = {
    designationPrefix: 'K313/', svgOpen: '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 3025.27 4033.12"', premium: {common: 3, epic: 6, legendary: 10}, tierScale: {common: 0.16},
    sceneOrder: ['sky', 'base', 'structure', '@residents-back', 'structure:front', 'fub', '@caretaker', '@residents-front', 'display', '@display-screen', 'display:front', 'foreground', 'fx'],
    templates: [
        {id: 1, layer: 'sky', rarity: 'any', enabled: true, anchors: {}},
        {id: 2, layer: 'base', rarity: 'common', enabled: true, anchors: {P1: [1500, 2600, 0.27, 'front', false], P2: [900, 2500, 0.27, 'back', false]}},
        {id: 3, layer: 'structure', rarity: 'common', enabled: true, anchors: {P2: [1000, 2400, 0.25, 'back', false]}},
        {id: 4, layer: 'display', rarity: 'any', enabled: true, anchors: {}, screen: {x: 10, y: 20, w: 300, h: 200, quad: []}},
    ],
};
const ART = {1: {svg: '<rect id="sky"/>', svgFront: '', svgLength: 16, svgFrontLength: 0}, 2: {svg: '<g id="b"/>', svgFront: '', svgLength: 10, svgFrontLength: 0},
    3: {svg: '<g id="s"/>', svgFront: '<g id="sf"/>', svgLength: 10, svgFrontLength: 11}, 4: {svg: '<g id="d"/>', svgFront: '', svgLength: 10, svgFrontLength: 0}};

test('scene: structure anchors win over base, defaults fill the rest; residents + screen are injected', () => {
    const a = anchorsFor(CFG, 'common', {base: 2, structure: 3});
    assert.deepEqual(a.P1, [1500, 2600, 0.27, 'front', false]);
    assert.deepEqual(a.P2, [1000, 2400, 0.25, 'back', false]);
    assert.equal(a.P3[1], 2660);
    const svg = sceneSvg(CFG, {layers: {sky: 1, base: 2, structure: 3, display: 4}, rarity: 'common', serial: 7, tint: null}, ART,
        [{slot: 'P1', href: 'data:image/svg+xml;base64,AA'}, {slot: 'P2', href: 'data:image/svg+xml;base64,BB'}], {href: 'data:image/png;base64,CC', slot: 'S1'});
    assert.ok(svg.indexOf('<rect id="sky"/>') < svg.indexOf('<g id="b"/>'));
    assert.ok(svg.includes('<g id="residents-back"><g class="island-resident" data-slot="P2"'));
    assert.ok(svg.includes('<g id="residents-front"><g class="island-resident" data-slot="P1"'));
    assert.ok(svg.includes('id="screen-S1"') && svg.includes('data:image/png;base64,CC'));
    assert.ok(svg.indexOf('id="residents-back"') < svg.indexOf('id="layer-structure-front"'));
});

test('demo service: terraform burns the picked TerraKits, residents / layer / name change the demo island', async () => {
    const mem = new Map();
    const storage = {getItem: (key) => mem.get(key) ?? null, setItem: (key, v) => mem.set(key, v)};
    const real = {config: async () => ({designationPrefix: 'K313/'}), template: async () => null, artUrl: (a) => '/art/' + a};
    const api = createMockApi(real, {storage, speed: 50});
    const w = await api.wallet(DEMO_ADDRESS);
    assert.equal(w.terrakits.length, 12);
    const commons = w.terrakits.filter((x) => x.rarity === 'common').slice(0, 5).map((x) => x.asset);
    const r = await api.apply({kind: 'terraform', vouchers: commons, layers: {base: 31, structure: 36, display: 97}, rarity: 'epic'});
    assert.equal(r.serial, 9001);
    const w2 = await api.wallet(DEMO_ADDRESS);
    assert.equal(w2.terrakits.length, 7);
    assert.equal(w2.islands[0].designation, 'K313/9001');
    await api.apply({kind: 'residents', serial: 9001, clears: [], sets: [{slot: 'P1', asset: w2.flovatars[0].asset}]});
    await api.apply({kind: 'layer', serial: 9001, layer: 'sky', templateId: 104});
    await api.apply({kind: 'name', serial: 9001, name: 'Demo'});
    const i = await api.island(9001);
    assert.equal(i.residentsList[0].slot, 'P1');
    assert.equal(i.layers.sky, 104);
    assert.equal(i.name, 'Demo');
    await assert.rejects(api.apply({kind: 'terraform', vouchers: commons, layers: {}, rarity: 'epic'}), /gone/);
});
