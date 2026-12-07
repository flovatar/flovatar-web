// claim_drip transaction of the ĐUST page (resources/js/sol-dust/claim.mjs; P1 spec v1.1, builders program).
import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import {createHash} from 'node:crypto';
import os from 'node:os';
import path from 'node:path';
import * as web3 from '@solana/web3.js';
import {buildClaimTx, claimAccounts, claimDripData, dustMintFromConfig, u64le, CLAIM_DRIP_DISCRIMINATOR, CONFIG_DUST_MINT_OFFSET, TOKEN_2022, ATA_PROGRAM, MPL_CORE} from '../../resources/js/sol-dust/claim.mjs';

const PROGRAM = 'BuwUzZezhJSsbQaB1vvcCQiy5GBKW7To7SAnUae1SZkS';
const OWNER = 'CfxpWGoF8egmRM4NMs4TsuCuxe42vmzP1nQVoXUzbdcB';
const MINT = 'GoviB1iy2QY5kq9wxw7raKGoAdFc9FHHFsnZaWUpY5C5';
const BLOCKHASH = 'GHtXQBsoZHVnNFa9YevAzFr17DJjgHXk3ycTKD5xD3Zi';

test('data: anchor discriminator of claim_drip + flovatar id u64 LE', () => {
    // sha256("global:claim_drip")[0..8]
    const disc = Array.from(new Uint8Array(require_sha256('global:claim_drip')).slice(0, 8));
    assert.deepEqual(CLAIM_DRIP_DISCRIMINATOR, disc);
    assert.deepEqual(Array.from(claimDripData(258)), [...disc, 2, 1, 0, 0, 0, 0, 0, 0]);
    assert.deepEqual(Array.from(u64le('18446744073709551615')), [255, 255, 255, 255, 255, 255, 255, 255]);
});

test('accounts: PDAs of the builders program, Token-2022 ATAs', () => {
    const pid = new web3.PublicKey(PROGRAM);
    const pda = (...s) => web3.PublicKey.findProgramAddressSync(s, pid)[0].toBase58();
    const a = claimAccounts(web3, {program: PROGRAM, flovatarId: 12, owner: OWNER, dustMint: MINT});
    assert.equal(a.asset.toBase58(), pda(Buffer.from('asset'), Buffer.from([1]), Buffer.from([12, 0, 0, 0, 0, 0, 0, 0])));
    assert.equal(a.collection.toBase58(), pda(Buffer.from('collection'), Buffer.from([1])));
    assert.equal(a.dripStartChunk.toBase58(), pda(Buffer.from('dripstart'), Buffer.from([0, 0])), 'ids 0..2499 = chunk 0');
    assert.equal(claimAccounts(web3, {program: PROGRAM, flovatarId: 5001, owner: OWNER, dustMint: MINT}).dripStartChunk.toBase58(),
        pda(Buffer.from('dripstart'), Buffer.from([2, 0])), 'id 5001 = chunk 2 (u16 LE)');
    assert.equal(a.config.toBase58(), pda(Buffer.from('config')));
    const ata = (w) => web3.PublicKey.findProgramAddressSync([new web3.PublicKey(w).toBuffer(), new web3.PublicKey(TOKEN_2022).toBuffer(), new web3.PublicKey(MINT).toBuffer()], new web3.PublicKey(ATA_PROGRAM))[0].toBase58();
    assert.equal(a.ownerAta.toBase58(), ata(OWNER));
    assert.equal(a.dripVault.toBase58(), ata(a.dripAuth.toBase58()));
});

test('config: the ĐUST mint sits at bytes 104..136 of Config', () => {
    const bytes = new Uint8Array(400);
    bytes.set(new web3.PublicKey(MINT).toBytes(), CONFIG_DUST_MINT_OFFSET);
    assert.equal(dustMintFromConfig(web3, bytes), MINT);
    assert.throws(() => dustMintFromConfig(web3, new Uint8Array(20)), /not set up/);
});

test('transaction: plain v0, no lookup table, CU limit + idempotent ATA + claim_drip in IDL account order, fits 1232 B', () => {
    const tx = buildClaimTx(web3, {program: PROGRAM, flovatarId: 12, owner: OWNER, payer: OWNER, dustMint: MINT, blockhash: BLOCKHASH});
    const m = tx.message;
    assert.equal(m.version, 0);
    assert.equal(m.addressTableLookups.length, 0);
    assert.equal(m.compiledInstructions.length, 3);
    const keys = m.staticAccountKeys.map((k) => k.toBase58());
    const ix = (i) => m.compiledInstructions[i];
    assert.equal(keys[ix(0).programIdIndex], 'ComputeBudget111111111111111111111111111111');
    assert.equal(keys[ix(1).programIdIndex], ATA_PROGRAM);
    assert.deepEqual(Array.from(ix(1).data), [1]);
    assert.equal(keys[ix(2).programIdIndex], PROGRAM);
    const a = claimAccounts(web3, {program: PROGRAM, flovatarId: 12, owner: OWNER, dustMint: MINT});
    const expected = [OWNER, OWNER, a.config, a.builders, a.authority, a.asset, a.collection, a.dripStartChunk, a.dripAuth, a.dripVault, a.ownerAta, MINT, TOKEN_2022, MPL_CORE, '11111111111111111111111111111111'].map(String).map((x) => (x.toBase58 ? x.toBase58() : x));
    assert.deepEqual(ix(2).accountKeyIndexes.map((i) => keys[i]), expected.map((x) => (typeof x === 'string' ? x : x.toBase58())));
    assert.equal(keys[0], OWNER, 'fee payer first');
    assert.equal(m.header.numRequiredSignatures, 1);
    assert.ok(tx.serialize().length <= 1232);
});

test('IDL check (when the private builders repo is on this machine): accounts + discriminator match', (t) => {
    const idlPath = path.join(os.homedir(), 'work/fs-builders/scripts/builders/flovatar-builders.idl.json');
    if (!fs.existsSync(idlPath)) { t.skip('builders IDL not present'); return; }
    const idl = JSON.parse(fs.readFileSync(idlPath, 'utf8'));
    const ix = idl.instructions.find((i) => i.name === 'claim_drip');
    assert.deepEqual(ix.discriminator, CLAIM_DRIP_DISCRIMINATOR);
    assert.deepEqual(ix.accounts.map((x) => x.name), ['payer', 'owner', 'config', 'builders', 'authority', 'flovatar_asset', 'flovatar_collection',
        'drip_start_chunk', 'drip_vault_authority', 'drip_vault', 'owner_ata', 'dust_mint', 'token_program', 'mpl_core_program', 'system_program']);
    assert.deepEqual(ix.accounts.filter((x) => x.writable).map((x) => x.name), ['payer', 'builders', 'flovatar_asset', 'flovatar_collection', 'drip_vault', 'owner_ata']);
    assert.equal(idl.address, PROGRAM);
});

function require_sha256(s) {
    return createHash('sha256').update(s).digest();
}
