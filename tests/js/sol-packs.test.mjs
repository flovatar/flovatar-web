// Pack transactions of the Solana /pack page (resources/js/sol-packs/tx.mjs): open_pack (flovatar program, FLVSNAP3)
// and buy_pack (builders program, P1 spec v1). Checked against the program IDLs when the private repo is on this machine.
import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import {createHash, generateKeyPairSync, sign as edSign, verify as edVerify} from 'node:crypto';
import * as web3 from '@solana/web3.js';
import {buildBuyPackTx, buildOpenPackTx, buyPackAccounts, buyPackData, openPackAccounts, openPackComputeUnitLimit, openPackData, packCommitmentPreimage,
    packReservationMessage, ED25519_PROGRAM,
    hexBytes, u32le, OPEN_PACK_DISCRIMINATOR, BUY_PACK_DISCRIMINATOR, MPL_CORE, TOKEN_2022, SYSVAR_INSTRUCTIONS, SYSTEM} from '../../resources/js/sol-packs/tx.mjs';

const PORTAL = '5x55XNDyeCaLyjyU8Snb3Amk5m8go6dEewsi7K5Roi5K';
const BUILDERS = 'BuwUzZezhJSsbQaB1vvcCQiy5GBKW7To7SAnUae1SZkS';
const OWNER = 'F2XD8qRCD7eEwqU5du6184hPdCCycuE4BD9dSrbwt3Ht';
const BLOCKHASH = 'GHtXQBsoZHVnNFa9YevAzFr17DJjgHXk3ycTKD5xD3Zi';
const SALT = 'ab'.repeat(32);
const ITEMS = [{flow_id: '72096', template_id: '69'}, {flow_id: '72097', template_id: '72'}, {flow_id: '72098', template_id: '243'}];
const sha = (b) => createHash('sha256').update(b).digest();
const idl = (rel) => {
    const p = path.join(os.homedir(), rel);
    return fs.existsSync(p) ? JSON.parse(fs.readFileSync(p, 'utf8')) : null;
};

test('discriminators = sha256("global:<name>")[0..8]', () => {
    assert.deepEqual(OPEN_PACK_DISCRIMINATOR, [...sha('global:open_pack').subarray(0, 8)]);
    assert.deepEqual(BUY_PACK_DISCRIMINATOR, [...sha('global:buy_pack').subarray(0, 8)]);
});

test('commitment preimage: salt · n · (flow_id u64 LE, template u64 LE) × n', () => {
    const pre = packCommitmentPreimage(hexBytes(SALT), ITEMS);
    assert.equal(pre.length, 32 + 1 + 16 * 3);
    assert.equal(pre[32], 3);
    assert.deepEqual([...pre.subarray(33, 41)], [0xa0, 0x19, 1, 0, 0, 0, 0, 0]); // 72096 = 0x0119a0
    assert.deepEqual([...pre.subarray(41, 49)], [69, 0, 0, 0, 0, 0, 0, 0]);
});

test('open_pack data: discriminator, pack id u64, Vec<PackItem> (u32 len + u64 pairs), salt [32]', () => {
    const d = openPackData('16355', ITEMS, hexBytes(SALT));
    assert.equal(d.length, 8 + 8 + 4 + 16 * 3 + 32);
    assert.deepEqual([...d.subarray(8, 16)], [0xe3, 0x3f, 0, 0, 0, 0, 0, 0]);
    assert.deepEqual([...d.subarray(16, 20)], [3, 0, 0, 0]);
    assert.deepEqual([...d.subarray(d.length - 32)], [...hexBytes(SALT)]);
});

test('open_pack tx: plain v0, CU limit + open_pack, IDL account order, remaining = Flobit PDAs, ≤ 1232 B (10 items too)', () => {
    const tx = buildOpenPackTx(web3, {program: PORTAL, owner: OWNER, packId: '16355', items: ITEMS, salt: SALT, blockhash: BLOCKHASH});
    const m = tx.message;
    assert.equal(m.version, 0);
    assert.equal(m.addressTableLookups.length, 0);
    assert.equal(m.header.numRequiredSignatures, 1);
    const keys = m.staticAccountKeys.map((k) => k.toBase58());
    assert.equal(keys[0], OWNER);
    const [cu, ix] = m.compiledInstructions;
    assert.equal(keys[cu.programIdIndex], 'ComputeBudget111111111111111111111111111111');
    const units = new DataView(cu.data.buffer, cu.data.byteOffset).getUint32(1, true);
    assert.equal(units, openPackComputeUnitLimit(web3, PORTAL, '16355', ITEMS));
    assert.ok(units >= Math.ceil(((32000 + 28000 * 3) * 1.2) / 1000) * 1000 && units < 200000, 'measured 3-item base 114,785 fits');
    assert.equal(keys[ix.programIdIndex], PORTAL);
    const a = openPackAccounts(web3, {program: PORTAL, packId: '16355', items: ITEMS});
    assert.deepEqual(ix.accountKeyIndexes.map((i) => keys[i]), [OWNER, OWNER, a.config, a.authority, a.pack, a.packCollection, a.flobitCollection, MPL_CORE, SYSTEM, ...a.flobits]
        .map((k) => (typeof k === 'string' ? k : k.toBase58())));
    assert.ok(m.isAccountWritable(ix.accountKeyIndexes[4]) && m.isAccountWritable(ix.accountKeyIndexes[9]));
    assert.ok(!m.isAccountWritable(ix.accountKeyIndexes[2]));
    assert.ok(tx.serialize().length <= 1232);
    const ten = Array.from({length: 10}, (_, i) => ({flow_id: String(80000 + i), template_id: String(60 + i)}));
    assert.ok(buildOpenPackTx(web3, {program: PORTAL, owner: OWNER, packId: '9', items: ten, salt: SALT, blockhash: BLOCKHASH}).serialize().length <= 1232);
    assert.throws(() => buildOpenPackTx(web3, {program: PORTAL, owner: OWNER, packId: '9', items: [], salt: SALT, blockhash: BLOCKHASH}), /1 to 10/);
    assert.throws(() => buildOpenPackTx(web3, {program: PORTAL, owner: OWNER, packId: '9', items: ITEMS, salt: 'ab', blockhash: BLOCKHASH}), /32 bytes/);
});

test('pack PDA = the devnet Portal pack asset of #16355 (index address)', () => {
    const a = openPackAccounts(web3, {program: PORTAL, packId: '16355', items: ITEMS});
    assert.equal(a.pack.toBase58(), 'EDFESK2XHfPjGMToHtBTyoUH4REgnKewvo3cdAntGbJP');
    assert.equal(a.packCollection.toBase58(), '8kzYkPtQhi6DXCQx86GKiztAnAPYSG7UwgL5uaE2FXLF');
    assert.equal(a.flobitCollection.toBase58(), '3HpAwe1LEVgExEi9W6DrUcxVxAUjgdvCSSuGBMGrRbeh');
});

test('buy_pack data + tx: SOL sale (buyer_ata = None → program id), ĐUST sale (buyer ATA), max_price = shown price', () => {
    const d = buyPackData(1, '11349904', '10000000', 0);
    assert.equal(d.length, 8 + 4 + 8 + 8 + 8);
    assert.deepEqual([...d.subarray(8, 12)], [...u32le(1)]);
    assert.deepEqual([...d.subarray(20, 28)], [0x80, 0x96, 0x98, 0, 0, 0, 0, 0]);
    const treasury = '6zHRCyEgNKJBkAHkniFz5kzyGDQqCdnGkbedyYhNwk66';
    const mint = 'GmPfRKzZQXXvuTk8jPDac2fbx3Z4qGiDAzSCqzdUTPJL';
    const sol = buildBuyPackTx(web3, {program: BUILDERS, buyer: OWNER, saleId: 1, packId: '11349904', price: '10000000', dust: false, treasury, dustMint: mint, blockhash: BLOCKHASH});
    const m = sol.message;
    const keys = m.staticAccountKeys.map((k) => k.toBase58());
    const ix = m.compiledInstructions[1];
    const a = buyPackAccounts(web3, {program: BUILDERS, saleId: 1, packId: '11349904', buyer: OWNER, dustMint: mint});
    assert.equal(a.sale.toBase58(), '2KLYSz8nA9258LjfjVuM2LKU3RGPerCfaNBtajDozmRD', 'localnet public.json packSale1');
    assert.deepEqual(ix.accountKeyIndexes.map((i) => keys[i]), [OWNER, a.config.toBase58(), a.builders.toBase58(), a.sale.toBase58(), a.pack.toBase58(),
        a.packCollection.toBase58(), treasury, mint, BUILDERS, SYSVAR_INSTRUCTIONS, TOKEN_2022, MPL_CORE, SYSTEM]);
    assert.ok(m.isAccountWritable(ix.accountKeyIndexes[6]), 'treasury writable');
    assert.ok(sol.serialize().length <= 1232);
    const dust = buildBuyPackTx(web3, {program: BUILDERS, buyer: OWNER, saleId: 2, packId: '7', price: '50000000000', dust: true, treasury, dustMint: mint, blockhash: BLOCKHASH});
    const dk = dust.message.staticAccountKeys.map((k) => k.toBase58());
    const dix = dust.message.compiledInstructions[1];
    assert.equal(dk[dix.accountKeyIndexes[8]], buyPackAccounts(web3, {program: BUILDERS, saleId: 2, packId: '7', buyer: OWNER, dustMint: mint}).buyerAta.toBase58());
    assert.throws(() => buildBuyPackTx(web3, {program: BUILDERS, buyer: OWNER, saleId: 1, packId: '1', price: '0', dust: false, treasury, dustMint: mint, blockhash: BLOCKHASH}), /no price/);
});

test('reservation message: shared vector with PackReservation (PHP), 92 B v1 / 96 B v1.2 with the sale epoch', () => {
    const base = {program: BUILDERS, saleId: 1, packId: '11349904', buyer: OWNER, expiry: 1765000000};
    const m1 = packReservationMessage(web3, base);
    const m2 = packReservationMessage(web3, {...base, epoch: 7});
    assert.equal(m1.length, 92);
    assert.equal(m2.length, 96);
    assert.equal(sha(m1).toString('hex'), '51878fcdb4425d29b4546adbc3543644f9c73e9fa536bf99d38920b2e21847fa');
    assert.equal(sha(m2).toString('hex'), 'b921a5af1098546aced34ac2337041646ae334986edb887d75ec205cf6acf1fc');
});

test('reserved buy_pack tx: [CU, Ed25519 verify (inline, indexes 0xFFFF), buy_pack(expiry)], signature checks out', () => {
    const {publicKey, privateKey} = generateKeyPairSync('ed25519');
    const signer = new web3.PublicKey(Buffer.from(publicKey.export({format: 'jwk'}).x, 'base64url')).toBase58();
    const expiry = 1765000300;
    const msg = packReservationMessage(web3, {program: BUILDERS, saleId: 1, packId: '11349904', buyer: OWNER, expiry, epoch: 7});
    const signature = new Uint8Array(edSign(null, Buffer.from(msg), privateKey));
    const tx = buildBuyPackTx(web3, {program: BUILDERS, buyer: OWNER, saleId: 1, packId: '11349904', price: '10000000', dust: true,
        treasury: '6zHRCyEgNKJBkAHkniFz5kzyGDQqCdnGkbedyYhNwk66', dustMint: 'GmPfRKzZQXXvuTk8jPDac2fbx3Z4qGiDAzSCqzdUTPJL', blockhash: BLOCKHASH,
        expiry, reservation: {signer, signature, epoch: 7}});
    const m = tx.message;
    const keys = m.staticAccountKeys.map((k) => k.toBase58());
    assert.equal(m.compiledInstructions.length, 3);
    const [, ed, buy] = m.compiledInstructions;
    assert.equal(keys[ed.programIdIndex], ED25519_PROGRAM);
    assert.equal(ed.accountKeyIndexes.length, 0);
    const d = Buffer.from(ed.data);
    assert.equal(d[0], 1);
    const u16 = (o) => d.readUInt16LE(o);
    assert.deepEqual([u16(2), u16(4), u16(6), u16(8), u16(10), u16(12), u16(14)], [48, 0xffff, 16, 0xffff, 112, 96, 0xffff]);
    assert.equal(new web3.PublicKey(d.subarray(16, 48)).toBase58(), signer);
    assert.deepEqual(new Uint8Array(d.subarray(112)), msg, 'the message is rebuilt from the tx fields');
    assert.ok(edVerify(null, d.subarray(112), publicKey, d.subarray(48, 112)));
    assert.equal(keys[buy.programIdIndex], BUILDERS);
    assert.equal(Buffer.from(buy.data).readBigInt64LE(28), BigInt(expiry), 'buy_pack expiry = the reservation expiry');
    assert.ok(tx.serialize().length <= 1232, 'fits (P1 measured 844 B for ĐUST + reservation)');
    assert.throws(() => buildBuyPackTx(web3, {program: BUILDERS, buyer: OWNER, saleId: 1, packId: '1', price: '1', dust: false, treasury: OWNER,
        dustMint: OWNER, blockhash: BLOCKHASH, expiry, reservation: {signer, signature: new Uint8Array(10), epoch: 7}}), /64 bytes/);
});

test('IDL check (when the private repo is on this machine): open_pack + buy_pack accounts, args, discriminators', (t) => {
    const flov = idl('work/fs-builders/target/idl/flovatar.json');
    const bld = idl('work/fs-builders/scripts/builders/flovatar-builders.idl.json');
    if (!flov && !bld) { t.skip('IDLs not present'); return; }
    for (const i of [flov, bld].filter(Boolean)) {
        const op = i.instructions.find((x) => x.name === 'open_pack');
        assert.deepEqual(op.discriminator, OPEN_PACK_DISCRIMINATOR);
        assert.deepEqual(op.accounts.map((x) => x.name), ['owner', 'payer', 'config', 'authority', 'pack_asset', 'pack_collection', 'flobit_collection', 'mpl_core_program', 'system_program']);
        assert.deepEqual(op.args.map((x) => x.name), ['pack_id', 'items', 'salt']);
        const bp = i.instructions.find((x) => x.name === 'buy_pack');
        if (bp) {
            assert.deepEqual(bp.discriminator, BUY_PACK_DISCRIMINATOR);
            assert.deepEqual(bp.accounts.map((x) => x.name), ['buyer', 'config', 'builders', 'sale', 'pack_asset', 'pack_collection', 'treasury', 'dust_mint', 'buyer_ata',
                'instructions', 'token_program', 'mpl_core_program', 'system_program']);
            assert.deepEqual(bp.accounts.filter((x) => x.optional).map((x) => x.name), ['buyer_ata']);
            assert.deepEqual(bp.args.map((x) => [x.name, x.type]), [['sale_id', 'u32'], ['pack_id', 'u64'], ['max_price', 'u64'], ['expiry', 'i64']]);
        }
    }
});
