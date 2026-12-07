// Solana builders (resources/js/sol-builders/tx.mjs) checked against P1's published IDL (tests/js/fixtures/
// flovatar-builders.idl.json = flovatar-solana feat/builders scripts/builders/flovatar-builders.idl.json) and the public
// values of P1's localnet run (tests/js/fixtures/builders-e2e-localnet.json: PDAs, combinations, tx sizes, drip amount).
// The builders program is NOT on devnet yet: these tests are the proof for account order / PDAs / args / sizes.
import {test} from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import {PublicKey, Keypair} from '@solana/web3.js';
import {buildTx, assetPda} from '../../resources/js/sol-site/tx.mjs';
import * as B from '../../resources/js/sol-builders/tx.mjs';

const idl = JSON.parse(fs.readFileSync(new URL('./fixtures/flovatar-builders.idl.json', import.meta.url)));
const run = JSON.parse(fs.readFileSync(new URL('./fixtures/builders-e2e-localnet.json', import.meta.url)));
const P = idl.address;
const OWNER = new PublicKey('F2XD8qRCD7eEwqU5du6184hPdCCycuE4BD9dSrbwt3Ht');
const MINT = new PublicKey(run.dustMint);
const BH = 'EtWTRABZaYq6iMfeYKouRu166VU2xqa1wcaWoxPkrZBG';
const camel = (s) => s.replace(/_([a-z])/g, (_, c) => c.toUpperCase());
const types = Object.fromEntries(idl.types.map((t) => [t.name, t.type]));

// ---- independent borsh encoder driven by the IDL types
function encode(type, v) {
    if (typeof type === 'string') {
        const n = (bytes, signed) => { const o = Buffer.alloc(bytes); if (bytes === 1) { o.writeUInt8(Number(v)); } else if (bytes === 2) { o.writeUInt16LE(Number(v)); } else if (bytes === 4) { o.writeUInt32LE(Number(v)); } else if (signed) { o.writeBigInt64LE(BigInt(v)); } else { o.writeBigUInt64LE(BigInt(v)); } return o; };
        switch (type) {
            case 'u8': return n(1); case 'u16': return n(2); case 'u32': return n(4); case 'u64': return n(8); case 'i64': return n(8, true);
            case 'bool': return Buffer.from([v ? 1 : 0]);
            case 'string': { const s = Buffer.from(v, 'utf8'); return Buffer.concat([encode('u32', s.length), s]); }
            case 'pubkey': return new PublicKey(v).toBuffer();
        }
        throw new Error('type ' + type);
    }
    if (type.vec) { return Buffer.concat([encode('u32', v.length), ...v.map((x) => encode(type.vec, x))]); }
    if (type.array) { assert.equal(v.length, type.array[1]); return Buffer.concat(v.map((x) => encode(type.array[0], x))); }
    if (type.option) { return v == null ? Buffer.from([0]) : Buffer.concat([Buffer.from([1]), encode(type.option, v)]); }
    if (type.defined) { const t = types[type.defined.name]; return Buffer.concat(t.fields.map((f) => encode(f.type, v[camel(f.name)]))); }
    throw new Error('type ' + JSON.stringify(type));
}
const ixDef = (name) => idl.instructions.find((i) => i.name === name);

/** Accounts vs the IDL: order, writable, signer, fixed addresses, PDAs (const / arg / account seeds). */
function checkAgainstIdl(name, ix, args, remaining = 0) {
    const def = ixDef(name);
    assert.ok(def, name);
    assert.equal(ix.programId.toBase58(), P);
    assert.deepEqual([...ix.data.slice(0, 8)], def.discriminator, name + ' discriminator');
    const argBytes = Buffer.concat(def.args.map((a) => encode(a.type, args[camel(a.name)])));
    assert.equal(Buffer.from(ix.data.slice(8)).toString('hex'), argBytes.toString('hex'), name + ' args');
    const accs = def.accounts.filter((a) => !a.optional);
    assert.equal(ix.keys.length, accs.length + remaining, name + ' account count');
    const byName = {};
    accs.forEach((a, i) => { byName[a.name] = ix.keys[i].pubkey; });
    accs.forEach((a, i) => {
        const k = ix.keys[i];
        assert.equal(k.isWritable, !!a.writable, `${name}.${a.name} writable`);
        assert.equal(k.isSigner, !!a.signer, `${name}.${a.name} signer`);
        if (a.address) { assert.equal(k.pubkey.toBase58(), a.address, `${name}.${a.name} address`); }
        if (a.pda && !a.pda.program) {
            const seeds = a.pda.seeds.map((s) => {
                if (s.kind === 'const') { return Buffer.from(s.value); }
                if (s.kind === 'account') { return byName[s.path].toBuffer(); }
                if (s.kind === 'arg') {
                    const path = s.path.split('.');
                    const argDef = def.args.find((x) => x.name === path[0]);
                    let t = argDef.type, v = args[camel(path[0])];
                    if (path[1]) { t = types[t.defined.name].fields.find((f) => f.name === path[1]).type; v = v[camel(path[1])]; }
                    return encode(t, v);
                }
                throw new Error('seed ' + s.kind);
            });
            assert.equal(k.pubkey.toBase58(), PublicKey.findProgramAddressSync(seeds, new PublicKey(P))[0].toBase58(), `${name}.${a.name} PDA`);
        }
    });
    remaining && ix.keys.slice(accs.length).forEach((k) => assert.ok(k.isWritable && !k.isSigner, name + ' remaining accounts writable'));
    return byName;
}

test('program-wide PDAs = P1 localnet run', () => {
    assert.equal(P, 'BuwUzZezhJSsbQaB1vvcCQiy5GBKW7To7SAnUae1SZkS');
    assert.equal(run.program, P);
    assert.equal(B.buildersPda(P).toBase58(), run.builders);
    assert.equal(B.rarityMapPda(P).toBase58(), run.rarityMap);
    assert.equal(B.likeeSeriesPda(P, 1).toBase58(), run.likeeSeries1);
    assert.equal(B.ataOf(B.dripVaultAuthorityPda(P), MINT).toBase58(), run.dripVault);
});

test('combinations + registry hash = Flow strings of the localnet smoke run', () => {
    assert.equal(B.flovatarCombination([38, 289, 0, 251, 448, 429, 87]), 'B38H289FxE251N448M429C87');
    assert.equal(B.flovatarCombination({body: 1, hair: 2, facialHair: 3, eyes: 4, nose: 5, mouth: 6, clothing: 7}), 'B1H2F3E4N5M6C7');
    assert.equal(B.flobotCombination([622, 681, 596, 708, 648]), 'B622H681A596L708F648');
    assert.equal(B.likeeCombination(1, [0, 16, 58, 90, 116, 140, 0, 0]), 'S1-L2_16-L3_58-L4_90-L5_116-L6_140');
    const {hash, value} = B.regHash('abc');
    assert.equal(Buffer.from(hash).toString('hex'), 'ba7816bf8f01cfea414140de5dae2223b00361a396177a9cb410ff61f20015ad');
    assert.equal(value, Buffer.from(hash).readBigUInt64LE(0));
    assert.equal(B.chunkFor([{chunk: 0, lo: 0}, {chunk: 1, lo: 100n}, {chunk: 2, lo: 500n}], 499n), 1);
    assert.equal(B.chunkFor([{chunk: 0, lo: 0}, {chunk: 1, lo: 100n}], 100n), 1);
    assert.ok(B.registryHas([1n, 5n, 9n, 12n], 9n));
    assert.ok(!B.registryHas([1n, 5n, 9n, 12n], 10n));
});

test('mint_flovatar_from_spark: accounts/PDAs/args vs IDL; 7 boosts + 4 optional fit in 1,232 B', () => {
    const args = {args: {sparkId: 72110n, traits: [38n, 289n, 0n, 251n, 448n, 429n, 87n], boostIds: [], optionalIds: []}};
    const ix = B.mintFlovatarIx({program: P, owner: OWNER, nextId: 6721, sparkId: 72110, traits: [38, 289, 0, 251, 448, 429, 87], comboChunk: 2});
    const a = checkAgainstIdl('mint_flovatar_from_spark', ix, args);
    assert.equal(a.flovatar_asset.toBase58(), run.smoke.flovatar.split(' ')[1]);
    assert.equal(a.flovatar_collection.toBase58(), run.collections['1']);
    assert.equal(a.flobit_collection.toBase58(), run.collections['2']);
    assert.equal(a.category_map.toBase58(), run.categoryMap);
    assert.equal(a.combo_chunk.toBase58(), B.registryChunkPda(P, 1, 2).toBase58());
    assert.equal(a.combo_mark.toBase58(), B.uniqueMarkPda(P, 1, B.regHash('B38H289FxE251N448M429C87').hash).toBase58());
    assert.equal(buildTx({payer: OWNER, blockhash: BH, instructions: [ix], units: B.CU.mint_flovatar_from_spark}).serialize().length, 754);
    const boosts = [1, 2, 3, 4, 5, 6, 7].map((i) => 80000 + i), opt = [90001, 90002, 90003, 90004];
    const big = B.mintFlovatarIx({program: P, owner: OWNER, nextId: 6721, sparkId: 72110, traits: [38, 289, 0, 251, 448, 429, 87], boostIds: boosts, optionalIds: opt, comboChunk: 2});
    checkAgainstIdl('mint_flovatar_from_spark', big, {args: {...args.args, boostIds: boosts, optionalIds: opt}}, 11);
    // remaining accounts: boost Flobits first, then the optional Flobits (BUILDERS.md)
    assert.equal(big.keys[15].pubkey.toBase58(), assetPda(P, 2, 80001).toBase58());
    assert.equal(big.keys[22].pubkey.toBase58(), assetPda(P, 2, 90001).toBase58());
    const size = buildTx({payer: OWNER, blockhash: BH, instructions: [big], units: B.CU.mint_flovatar_from_spark}).serialize().length;
    assert.equal(size, 1206); // P1 measured 1,206 B for 7 boosts + 4 optional
});

test('build_flobot: accounts/PDAs/args vs IDL, size = localnet (735 B); kits then background', () => {
    const ix = B.buildFlobotIx({program: P, owner: OWNER, nextId: 614, kitIds: [18191482], parts: [622, 681, 596, 708, 648], comboChunk: 0});
    const a = checkAgainstIdl('build_flobot', ix, {args: {kitIds: [18191482n], parts: [622n, 681n, 596n, 708n, 648n], backgroundId: null}}, 1);
    assert.equal(a.flobot_asset.toBase58(), run.smoke.flobot.split(' ')[1]);
    assert.equal(a.flobot_collection.toBase58(), run.collections['3']);
    assert.equal(buildTx({payer: OWNER, blockhash: BH, instructions: [ix], units: B.CU.build_flobot}).serialize().length, 735);
    const bg = B.buildFlobotIx({program: P, owner: OWNER, nextId: 614, kitIds: [1, 2, 3, 4, 5], parts: [622, 681, 596, 708, 648], backgroundId: 77, comboChunk: 0});
    checkAgainstIdl('build_flobot', bg, {args: {kitIds: [1n, 2n, 3n, 4n, 5n], parts: [622n, 681n, 596n, 708n, 648n], backgroundId: 77n}}, 6);
    assert.equal(bg.keys[19].pubkey.toBase58(), assetPda(P, 2, 77).toBase58());
});

test('mint_likee: accounts/PDAs/args vs IDL, size = localnet (729 B), ĐUST ATA of the owner', () => {
    const t = [0, 16, 58, 90, 116, 140, 0, 0];
    const ix = B.mintLikeeIx({program: P, owner: OWNER, nextId: 807, series: 1, templates: t, maxPrice: 136072949831n, comboChunk: 0, dustMint: MINT});
    const a = checkAgainstIdl('mint_likee', ix, {args: {series: 1n, templates: t.map(BigInt), maxPrice: 136072949831n}});
    assert.equal(a.likee_asset.toBase58(), run.smoke.likee.split(' ')[1]);
    assert.equal(a.likee_collection.toBase58(), run.collections['4']);
    assert.equal(a.likee_series.toBase58(), run.likeeSeries1);
    assert.equal(a.owner_ata.toBase58(), B.ataOf(OWNER, MINT).toBase58());
    assert.equal(a.dust_mint.toBase58(), run.dustMint);
    assert.equal(buildTx({payer: OWNER, blockhash: BH, instructions: [ix], units: B.CU.mint_likee}).serialize().length, 729);
});

test('customisations: set_name (643 B) / add_story / set_position / unlock vs IDL', () => {
    const n = B.setNameIx({program: P, owner: OWNER, kind: 1, assetId: 6721, name: 'Builder0932069', nameChunk: 0, dustMint: MINT});
    const a = checkAgainstIdl('set_name', n, {kind: 1, assetId: 6721n, name: 'Builder0932069'});
    assert.equal(a.asset.toBase58(), run.smoke.flovatar.split(' ')[1]);
    assert.equal(a.name_chunk.toBase58(), B.registryChunkPda(P, 2, 0).toBase58());
    assert.equal(a.name_mark.toBase58(), B.uniqueMarkPda(P, 2, B.regHash('Builder0932069').hash).toBase58());
    assert.equal(buildTx({payer: OWNER, blockhash: BH, instructions: [n], units: B.CU.set_name}).serialize().length, 643);
    const ln = B.setNameIx({program: P, owner: OWNER, kind: 'likee', assetId: 807, name: 'Lulu', nameChunk: 0, dustMint: MINT});
    const la = checkAgainstIdl('set_name', ln, {kind: 4, assetId: 807n, name: 'Lulu'});
    assert.equal(la.collection.toBase58(), run.collections['4']);
    assert.equal(la.name_mark.toBase58(), B.uniqueMarkPda(P, 5, B.regHash('Lulu').hash).toBase58());
    checkAgainstIdl('add_story', B.addStoryIx({program: P, owner: OWNER, kind: 1, assetId: 6721, text: 'Once upon a time… 🌙', dustMint: MINT}), {kind: 1, assetId: 6721n, text: 'Once upon a time… 🌙'});
    checkAgainstIdl('set_position', B.setPositionIx({program: P, owner: OWNER, kind: 1, assetId: 6721, lat: '45.4642', lon: '-9.19', dustMint: MINT}), {kind: 1, assetId: 6721n, latE8: 4546420000n, lonE8: -919000000n});
    checkAgainstIdl('unlock', B.unlockIx({program: P, owner: OWNER, assetId: 6721, what: 'chat', dustMint: MINT}), {kind: 1, assetId: 6721n, what: 2});
    assert.throws(() => B.setPositionIx({program: P, owner: OWNER, kind: 1, assetId: 1, lat: '91', lon: '0', dustMint: MINT}), /range/);
    assert.throws(() => B.addStoryIx({program: P, owner: OWNER, kind: 3, assetId: 1, text: 'x', dustMint: MINT}), /Flovatar or Likee/);
});

test('claim_drip (spec v1.1, + drip_start_chunk) vs IDL (+ owner ATA create first): crank-paid size = localnet (732 B)', () => {
    const crank = Keypair.generate().publicKey;
    const ix = B.claimDripIx({program: P, payer: crank, owner: OWNER, flovatarId: 6721, dustMint: MINT});
    const a = checkAgainstIdl('claim_drip', ix, {flovatarId: 6721n});
    assert.equal(a.drip_vault.toBase58(), run.dripVault);
    assert.equal(a.owner_ata.toBase58(), B.ataOf(OWNER, MINT).toBase58());
    assert.equal(a.drip_start_chunk.toBase58(), PublicKey.findProgramAddressSync([Buffer.from('dripstart'), Buffer.from([2, 0])], new PublicKey(P))[0].toBase58()); // 6721 / 2500 = 2
    const ata = B.createAtaIdempotentIx({payer: crank, owner: OWNER, mint: MINT});
    assert.equal(ata.keys[1].pubkey.toBase58(), a.owner_ata.toBase58());
    assert.deepEqual([...ata.data], [1]);
    assert.equal(buildTx({payer: crank, blockhash: BH, instructions: [ata, ix], units: B.CU.claim_drip}).serialize().length, 732);
    const own = B.claimDripIx({program: P, payer: OWNER, owner: OWNER, flovatarId: 6721, dustMint: MINT});
    assert.ok(buildTx({payer: OWNER, blockhash: BH, instructions: [B.createAtaIdempotentIx({payer: OWNER, owner: OWNER, mint: MINT}), own], units: B.CU.claim_drip}).serialize().length < 732);
});

test('drip math = Flow rule (localnet smoke paid 3,423.77568 ĐUST for a common Flovatar)', () => {
    const builders = {dripStart: 1688768515n, dripRate: 91447000n, dripEnd: 0n};
    assert.equal(B.dripAmount(1248, B.rarityScoreE8(0, 0, 0), 91447000n), 342377568000n);
    assert.equal(B.formatDust(342377568000n, 8), '3,423.77568');
    const p = B.dripPreview({lastDrip: 0, now: 1688768515 + 1248 * 86400 + 5000, builders});
    assert.deepEqual([p.days, p.amount], [1248, 342377568000n]);
    assert.equal(B.dripPreview({lastDrip: 1700000000, now: 1700000000 + 86400, builders}).days, 0); // > 1 day needed
    assert.equal(B.dripPreview({lastDrip: null, now: 1, builders}).unknown, true);
    // v1.1 start order: attribute vs registry entry (later wins), else the admin default for unknown starts
    const t0 = 1700000000;
    assert.equal(B.dripPreview({lastDrip: null, registryStart: t0, now: t0 + 3 * 86400 + 1, builders}).days, 3);
    assert.equal(B.dripPreview({lastDrip: t0, registryStart: t0 + 86400, now: t0 + 3 * 86400 + 1, builders}).days, 2);
    assert.equal(B.dripPreview({lastDrip: 0, registryStart: t0, now: t0 + 2 * 86400 + 1, builders}).days, 2); // 0 = distribution start, older
    assert.equal(B.dripPreview({lastDrip: null, now: t0 + 5 * 86400 + 1, builders: {...builders, dripUnknownStart: BigInt(t0)}}).days, 5);
    const chunk = new Uint8Array(16 + 2500 * 4);
    new DataView(chunk.buffer).setUint32(16 + (6721 % 2500) * 4, t0, true);
    assert.equal(B.dripStartEntry(chunk, 6721), t0);
    assert.equal(B.dripStartEntry(null, 6721), 0);
    // Flow getRarityScore: (5r + 25e + 125l + commons - 6) * 100 / 744
    assert.equal(B.rarityScoreE8(2, 1, 0), ((2n * 5n + 25n + 3n - 6n) * 100n * 100000000n) / 744n);
    assert.equal(B.parseDust('1,234.5'), 123450000000n);
});

test('account decoders: BuilderConfig (IDL layout), registry chunk, Likee series price', () => {
    const def = idl.types.find((t) => t.name === 'BuilderConfig').type.fields;
    const v = {bump: 254, pauseFlags: 4, registriesLocked: 62, nextFlovatarId: 6722n, nextFlobotId: 615n, nextLikeeId: 808n,
        prices: {flovatarName: 10000000000n, flovatarStory: 5000000000n, flovatar_3d: 15000000000n, flovatarChat: 500000000000n, flovatarPosition: 1000000000n, likeeName: 10000000000n, likeeStory: 5000000000n, likeePosition: 1000000000n},
        newMintDripFromStart: true, mintedFlovatars: 1n, mintedFlobots: 1n, mintedLikees: 1n, dripStart: 1688768515n, dripRate: 91447000n, dripEnd: 0n,
        dripMaxPerDay: 1000000000000n, dripDay: 20430, dripDayAmount: 5n, dripTotal: 6n, dripVaultBump: 253, dripUnknownStart: 1690000000n, freezeFlowHeight: 173348794n, reserved: new Array(48).fill(0)};
    const data = Buffer.concat([Buffer.from(B.ACCOUNT_DISC.BuilderConfig), ...def.map((f) => encode(f.type, v[camel(f.name)]))]);
    const d = B.decodeBuilderConfig(new Uint8Array(data));
    assert.equal(d.nextFlovatarId, 6722n);
    assert.equal(d.nextLikeeId, 808n);
    assert.equal(d.pauseFlags & B.PAUSE.likee, 4);
    assert.equal(d.prices.flovatar_chat, 500000000000n);
    assert.equal(d.dripRate, 91447000n);
    assert.equal(d.dripVaultBump, 253);
    assert.equal(d.dripUnknownStart, 1690000000n);
    assert.equal(d.freezeFlowHeight, 173348794n); // v1.2
    const chunk = Buffer.concat([Buffer.from(B.ACCOUNT_DISC.RegistryChunk), Buffer.from([1]), encode('u16', 2), Buffer.from([255]), encode('u64', 100n), encode('u64', 2n ** 64n - 1n), encode('u32', 3), encode('u64', 150n), encode('u64', 170n), encode('u64', 999n)]);
    const c = B.decodeRegistryChunk(new Uint8Array(chunk));
    assert.deepEqual([c.regKind, c.chunk, c.lo, c.values.length], [1, 2, 100n, 3]);
    assert.ok(B.registryHas(c.values, 170n));
    const rec = (id, layer, max, minted, price) => Buffer.concat([encode('u64', id), Buffer.from([layer]), encode('u32', max), encode('u32', minted), encode('u64', price)]);
    const series = Buffer.concat([Buffer.from(B.ACCOUNT_DISC.LikeeSeries), encode('u64', 1n), Buffer.from([255, 1]), encode('u64', 5000000n), encode('u32', 50000), encode('u32', 806), Buffer.from([62]), encode('u16', 2), rec(16, 2, 250, 13, 100n), rec(58, 3, 250, 1, 200n)]);
    const s = B.decodeLikeeSeries(new Uint8Array(series));
    assert.deepEqual([s.series, s.locked, s.coreMask, s.templates.length], [1n, true, 62, 2]);
    assert.equal(B.likeePrice(s, [0, 16, 58, 0, 0, 0, 0, 0]), 300n);
    assert.equal(B.likeePrice(s, [0, 58, 0, 0, 0, 0, 0, 0]), null); // wrong layer
});

test('Config decoder: dust_mint + paused at the IDL offsets', () => {
    const def = idl.types.find((t) => t.name === 'Config').type.fields;
    const k = (n) => Keypair.generate().publicKey.toBase58();
    const v = {admin: k(), claimAuthority: k(), treasury: k(), dustMint: run.dustMint, snapshotRoot: new Array(32).fill(7), paused: true,
        fees: new Array(9).fill(0n), royaltyReceiver: k(), royaltyBps: 500, flovatarCollection: k(), flobitCollection: k()};
    const fixed = def.slice(0, def.findIndex((f) => f.type === 'string'));
    const data = Buffer.concat([Buffer.from(B.ACCOUNT_DISC.Config), ...fixed.map((f) => encode(f.type, v[camel(f.name)])), Buffer.alloc(64)]);
    assert.deepEqual(B.decodeConfig(new Uint8Array(data)), {dustMint: run.dustMint, paused: true});
});

test('builder pages on the Solana host: Flow storefront links -> Solana market', async () => {
    const {marketHref} = await import('../../resources/js/sol-builders/links.mjs');
    assert.equal(marketHref('/marketplace#templatecat=spark&sortby=pricelow', '/market'), '/market?kind=flobit');
    assert.equal(marketHref('/marketplace#templatecat=boost&rarity=epic&sortby=pricelow', '/market'), '/market?kind=flobit');
    assert.equal(marketHref('/marketplace#templatecat=flobits&templateid=387', '/market'), '/market?kind=flobit');
    assert.equal(marketHref('/marketplace', '/market'), '/market');
    assert.equal(marketHref('/marketplaces-of-the-world', '/market'), null);
    assert.equal(marketHref('/market', '/market'), null);
    assert.equal(marketHref('/marketplace', null), null); // market off: the Flow-only note explains
});

test('v1.2: set_name rule = Flow String.length (grapheme clusters), no control chars, byte caps; 400k CU for the Flovatar mint', () => {
    assert.equal(B.CU.mint_flovatar_from_spark, 400000);
    assert.equal(B.nameProblem('Lumen'), '');
    assert.match(B.nameProblem('e\u0301\u0302'), /3 to 31/);            // 1 grapheme
    assert.equal(B.nameProblem('👨‍👩‍👧👨‍👩‍👧👨‍👩‍👧'), '');                 // 3 graphemes (families), 54 B ≤ 64
    assert.match(B.nameProblem('👨‍👩‍👧👨‍👩‍👧👨‍👩‍👧', 4), /too long/);       // Likee: 31 B cap
    assert.match(B.nameProblem('ab\ncd'), /control/);
    assert.match(B.nameProblem(' Lumen'), /spaces/);
    assert.match(B.nameProblem('x'.repeat(32)), /3 to 31/);
    assert.ok(B.BUILDER_ERRORS[6090].includes('Flow mint'));
});

test('builder template art comes from the origin of the template data (never mixed)', async () => {
    const {templateArt} = await import('../../resources/js/sol-builders/links.mjs');
    assert.equal(templateArt('/api/image/template/12', ''), '/api/image/template/12');
    assert.equal(templateArt('/api/image/template/12', 'https://flovatar.com/'), 'https://flovatar.com/api/image/template/12');
    assert.equal(templateArt('/images/3d/12.png', 'https://flovatar.com'), 'https://flovatar.com/images/3d/12.png');
    assert.equal(templateArt('', 'https://flovatar.com'), '');                       // no template picked
    assert.equal(templateArt('https://cdn.example/x.png', 'https://flovatar.com'), 'https://cdn.example/x.png');
    const pages = fs.readFileSync(new URL('../../resources/js/sol-builders/pages.js', import.meta.url), 'utf8');
    assert.match(pages, /templatesOrigin/);   // the mixins wrap getTemplateUrl / getTempUrl with the same origin
    for (const f of ['builder.js', 'flobot-builder.js', 'dust-builder.js']) {
        const src = fs.readFileSync(new URL('../../resources/js/app/' + f, import.meta.url), 'utf8');
        assert.match(src, /getTemplateUrl\(flow_id\)/, f);   // the method names the mixin wraps still exist
    }
});
