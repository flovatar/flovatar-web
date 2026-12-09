// node --test tests/js/sol-market.test.mjs — Flovatar market on Solana: the page's encoder for Tensor's Marketplace
// program (resources/js/sol-market/tcmp.mjs) against the golden vectors of Tensor's own client
// (flovatar-solana packages/dust-market/scripts/vectors.ts, @tensor-foundation/marketplace 1.0.0), the fee maths against
// the DEVNET end-to-end run (flovatar-solana docs/measurements/dust-market-devnet-2026-12-06.json), ListState decoding,
// the legacy / no-lookup-table / size rules, and the demo service.
import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import {fileURLToPath} from 'node:url';
import {Keypair, PublicKey, Transaction, TransactionInstruction} from '@solana/web3.js';
import * as T from '../../resources/js/sol-market/tcmp.mjs';
import {createMockApi, DEMO_ADDRESS, formatAmount, parseAmount} from '../../resources/js/sol-market/api.mjs';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const V = JSON.parse(fs.readFileSync(path.join(root, 'tests/js/fixtures/tcmp-vectors.json'), 'utf8'));
const role = (key) => (key.isSigner ? (key.isWritable ? 'ws' : 'rs') : (key.isWritable ? 'w' : 'r'));
const dump = (ix) => ({program: ix.programId, accounts: ix.keys.map((x) => [x.pubkey, role(x)]), data: Buffer.from(ix.data).toString('hex')});
const big = (v) => (v === null || v === undefined ? v : BigInt(v));

function build(c) {
    const i = c.input;
    if (i.action === 'list') { return T.listCore({owner: i.owner, asset: i.asset, collection: i.collection, amount: big(i.amount), currency: i.currency, makerBroker: i.makerBroker}); }
    if (i.action === 'edit') { return T.edit({owner: i.owner, asset: i.asset, amount: big(i.amount), currency: i.currency, makerBroker: i.makerBroker, expireInSec: big(i.expireInSec)}); }
    if (i.action === 'delist') { return T.delistCore({owner: i.owner, asset: i.asset, collection: i.collection, rentDestination: i.rentDestination}); }
    const l = i.listing;
    return T.buy({payer: i.payer, listing: {...l, amount: BigInt(l.amount)}, collection: i.collection, creators: i.creators, royaltyBps: i.royaltyBps, takerBroker: i.takerBroker});
}

test('every action is byte-identical to Tensor\'s own client (golden vectors)', () => {
    assert.ok(V.cases.length >= 13);
    for (const c of V.cases) {
        assert.deepEqual(dump(build(c)), c.ix, c.name);
    }
    assert.equal(T.listStatePda(V.cases[0].input.asset), V.listState);
});

test('fee maths = the devnet run (1.5 ĐUST and 0.002 SOL at 5% royalty)', () => {
    const q = T.quote(150_000_000n, 500);
    assert.equal(q.total, 160_500_000n);
    assert.equal(q.royalty, 7_500_000n);
    assert.equal(q.takerFee, 3_000_000n);
    assert.equal(q.makerBrokerFee + q.takerBrokerFee, 1_500_000n);
    assert.equal(q.treasury, 9_000_000n); // royalty + both broker shares = 6% of the price
    assert.equal(q.maxAmount, 157_500_000n);
    assert.equal(T.quote(2_000_000n, 500).treasury, 120_000n);
    // a Tensor-made listing (maker broker = Tensor's) still pays our royalty + taker share
    assert.equal(T.quote(1_000_000_000n, 500, {maker: false, taker: true, royalty: true}).treasury, 50_000_000n + 2_000_000n);
    // rounding follows the program (integer division at each step)
    const odd = T.quote(999n, 500);
    assert.equal(odd.takerFee, 19n); assert.equal(odd.makerBrokerFee, 7n); assert.equal(odd.takerBrokerFee, 2n); assert.equal(odd.royalty, 49n);
});

test('ListState decoder (compact Borsh options) matches the encoder layout', () => {
    const owner = Keypair.generate().publicKey; const asset = Keypair.generate().publicKey; const mint = Keypair.generate().publicKey; const broker = Keypair.generate().publicKey;
    const parts = [Uint8Array.from(T.LIST_STATE_DISCRIMINATOR), Uint8Array.of(1, 254), owner.toBytes(), asset.toBytes()];
    const amt = Buffer.alloc(8); amt.writeBigUInt64LE(150_000_000n); parts.push(amt);
    parts.push(Uint8Array.of(1), mint.toBytes());
    const exp = Buffer.alloc(8); exp.writeBigInt64LE(1_800_000_000n); parts.push(exp);
    parts.push(Uint8Array.of(0)); parts.push(Uint8Array.of(1), broker.toBytes()); parts.push(owner.toBytes(), new Uint8Array(32), new Uint8Array(64 + 66));
    const l = T.decodeListState('x', Buffer.concat(parts.map((p) => Buffer.from(p))));
    assert.equal(l.owner, owner.toBase58()); assert.equal(l.asset, asset.toBase58()); assert.equal(l.amount, 150_000_000n);
    assert.equal(l.currency, mint.toBase58()); assert.equal(l.expiry, 1_800_000_000n); assert.equal(l.privateTaker, null);
    assert.equal(l.makerBroker, broker.toBase58()); assert.equal(l.rentPayer, owner.toBase58()); assert.equal(l.cosigner, null);
    assert.equal(T.decodeListState('x', new Uint8Array(200)), null);
});

test('legacy transactions without lookup tables fit easily (Phantom social-login accounts can sign them)', () => {
    for (const c of V.cases) {
        const ix = build(c);
        const signer = ix.keys.find((x) => x.isSigner); // the holder pays the fee: one signature
        const tx = new Transaction({feePayer: new PublicKey(signer.pubkey), recentBlockhash: PublicKey.default.toBase58()});
        tx.add(new TransactionInstruction({programId: new PublicKey(ix.programId), data: Buffer.from(ix.data), keys: ix.keys.map((x) => ({...x, pubkey: new PublicKey(x.pubkey)}))}));
        const size = tx.serialize({requireAllSignatures: false, verifySignatures: false}).length;
        assert.ok(size <= 1232, c.name + ' ' + size);
        assert.ok(size <= 760, c.name + ' grew to ' + size + ' B'); // devnet run: 288-689 B
    }
});

test('amount parsing / formatting for ĐUST (8 decimals) and SOL (9)', () => {
    assert.equal(parseAmount('1.5', 8), 150_000_000n);
    assert.equal(parseAmount('0,002', 9), 2_000_000n);
    assert.equal(parseAmount('12', 8), 1_200_000_000n);
    assert.equal(parseAmount('1.123456789', 8), null); // too many decimals
    assert.equal(parseAmount('-1', 8), null);
    assert.equal(parseAmount('', 8), null);
    assert.equal(formatAmount(150_000_000n, 8), '1.5');
    assert.equal(formatAmount(160_500_000n, 8), '1.605');
    assert.equal(formatAmount(2_000_000n, 9), '0.002');
});

test('no `**` in the market sources (the site Babel turns it into Math.pow, which throws on BigInt)', () => {
    for (const f of ['api.mjs', 'tcmp.mjs', 'index.js']) {
        const src = fs.readFileSync(path.join(root, 'resources/js/sol-market', f), 'utf8').replace(/\/\*[\s\S]*?\*\//g, '').replace(/\/\/.*$/gm, '');
        assert.ok(!/\*\*/.test(src), f);
    }
});

test('error text for the usual refusals', () => {
    assert.match(T.marketErrorMessage({InstructionError: [0, {Custom: 1}]}, ['Program log: Error: insufficient funds']), /Not enough balance/);
    assert.match(T.marketErrorMessage(null, ['Program log: AnchorError ... Error Code: PriceMismatch.']), /price changed/);
    assert.equal(T.marketErrorMessage(null, ['nothing']), '');
});

test('demo service: list, edit, buy, delist in memory', async () => {
    const mem = new Map();
    const storage = {getItem: (k) => mem.get(k) ?? null, setItem: (k, v) => mem.set(k, v)};
    const api = createMockApi({config: async () => ({cluster: 'devnet', dust: {mint: 'DUST', decimals: 8}, collections: {}, treasury: 'T'})}, {storage, speed: 100});
    const mine = await api.wallet(DEMO_ADDRESS);
    assert.ok(mine.items.length >= 3);
    const it = mine.items[0];
    await api.apply({kind: 'list', asset: it.asset, amount: '150000000', currency: 'DUST'});
    let all = (await api.listings()).listings;
    assert.ok(all.some((l) => l.asset === it.asset && l.mine === undefined || l.asset === it.asset));
    await api.apply({kind: 'edit', asset: it.asset, amount: '200000000', currency: null});
    all = (await api.listings()).listings;
    assert.equal(all.find((l) => l.asset === it.asset).currency, null);
    await api.apply({kind: 'delist', asset: it.asset});
    assert.ok(!(await api.listings()).listings.some((l) => l.asset === it.asset));
    const other = (await api.listings()).listings.find((l) => l.owner !== DEMO_ADDRESS);
    await api.apply({kind: 'buy', asset: other.asset});
    assert.ok((await api.wallet(DEMO_ADDRESS)).items.some((i) => i.asset === other.asset));
});

test('site wallet: sign with FlovatarWallet, broadcast through the market relay; signAndSend fallback', async () => {
    const {sendWithSiteWallet} = await import('../../resources/js/sol-market/api.mjs');
    const sent = [];
    const signer = {signTransaction: async (tx) => Uint8Array.from([1, 2, 3, tx.n])};
    const sig = await sendWithSiteWallet(signer, {n: 4}, async (b64) => { sent.push(b64); return {signature: 'SIG1'}; });
    assert.equal(sig, 'SIG1');
    assert.deepEqual(sent, [Buffer.from([1, 2, 3, 4]).toString('base64')]);
    await assert.rejects(sendWithSiteWallet(signer, {n: 1}, async () => ({error: 'refused: instruction outside the market program'})), /refused/);
    const legacy = {signAndSend: async () => ({signature: 'SIG2'})};
    assert.equal(await sendWithSiteWallet(legacy, {}, async () => { throw new Error('not used'); }), 'SIG2');
    // with the market's read RPC: FlovatarWallet.signAndSend with the market relay (send.mjs: re-ask + re-broadcast)
    let seen = null;
    const site = {signTransaction: async () => { throw new Error('not used'); }, signAndSend: async (t, opts) => { seen = opts; return 'SIG3'; }};
    const marketSend = async (b64) => ({signature: 'M-' + b64});
    assert.equal(await sendWithSiteWallet(site, {n: 5}, marketSend, async (m) => m), 'SIG3');
    assert.equal(await seen.relay.call('getBlockHeight', []), 'getBlockHeight');
    assert.equal(await seen.relay.broadcast(Uint8Array.from([1, 2])), 'M-' + Buffer.from([1, 2]).toString('base64'));
});
