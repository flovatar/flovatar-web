// node --test tests/js/sol-wallet-kit.test.mjs — account menu / Add SOL / wallet page helpers of the Solana host
// (resources/js/sol-wallet/{balances,fund,transfer}.mjs, docs/SOLANA-SITE.md §Wallet page, §Add SOL).
import test from 'node:test';
import assert from 'node:assert/strict';
import * as web3 from '@solana/web3.js';
import {formatUnits, formatSol, parseUnits, pow10, parseTokenAccounts, mergeByMint, readBalances, itemCounts, createProxyRpc, TOKEN_2022, TOKEN_PROGRAM} from '../../resources/js/sol-wallet/balances.mjs';
import {fundingAction, suggestLamports, privyAmount, faucetText, isNoSolText, walletAppHint} from '../../resources/js/sol-wallet/fund.mjs';
import {buildSolTransfer, buildTokenTransfer, associatedTokenAddress, recipientProblem, sendCost, solSendProblem, u64le, createWalletRelay, simulationText, ATA_PROGRAM} from '../../resources/js/sol-wallet/transfer.mjs';
import fs from 'node:fs';
import path from 'node:path';
import {fileURLToPath} from 'node:url';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const MINT = 'AzTdtcbooaRB7XEQ2HvBQozMo8WRQz6og9H8Ugrtrn9Q';
const FROM = 'F2XD8qRCD7eEwqU5du6184hPdCCycuE4BD9dSrbwt3Ht';
const TO = 'GR9uhyR8ohS7Xz7B3AZhrdUCtqxCGAAZiQsRULX6bkdh';
const BH = 'EtWTRABZaYq6iMfeYKouRu166VU2xqa1wcaWoxPkrZBG';

test('formatUnits / formatSol: exact, cut not rounded, grouped, tiny amounts', () => {
    assert.equal(formatSol('500000000'), '0.5');
    assert.equal(formatSol(1234567890123n), '1,234.5678');
    assert.equal(formatSol('0'), '0');
    assert.equal(formatSol('1'), '<0.0001');
    assert.equal(formatUnits('74252000000', 8, {maxFrac: 2}), '742.52');
    assert.equal(formatUnits('100000000', 8), '1');
    assert.equal(formatUnits('123456789', 0), '123,456,789');
    assert.equal(formatUnits('18446744073709551615', 9, {maxFrac: 9, group: false}), '18446744073.709551615');
    assert.equal(formatUnits(undefined, 8), '0');
});

test('parseUnits: decimals, refusals', () => {
    assert.equal(parseUnits('1', 8), 100000000n);
    assert.equal(parseUnits('0.001', 9), 1000000n);
    assert.equal(parseUnits('1,000.5', 8), 100050000000n);
    assert.equal(parseUnits('.5', 9), 500000000n);
    assert.equal(parseUnits('0', 9), null);
    assert.equal(parseUnits('1.123456789', 8), null);
    assert.equal(parseUnits('-1', 8), null);
    assert.equal(parseUnits('abc', 8), null);
    assert.equal(pow10(3), 1000n);
});

test('no ** in the wallet sources (Babel → Math.pow throws on BigInt)', () => {
    for (const f of ['balances.mjs', 'fund.mjs', 'transfer.mjs', 'page.js']) {
        const src = fs.readFileSync(path.join(root, 'resources/js/sol-wallet', f), 'utf8').replace(/\/\*[\s\S]*?\*\//g, '').replace(/\/\/.*$/gm, '');
        assert.equal(/\S\s*\*\*\s*\S/.test(src), false, f);
    }
});

const parsedRow = (mint, amount, decimals, pubkey) => ({pubkey, account: {data: {parsed: {info: {mint, tokenAmount: {amount, decimals}}}}}});

test('token accounts: parse, merge by mint, balances with the site ĐUST list', async () => {
    const rows = parseTokenAccounts({value: [parsedRow(MINT, '100', 8, 'a1'), parsedRow(MINT, '50', 8, 'a2'), {bad: 1}]}, TOKEN_2022);
    assert.equal(rows.length, 2);
    const merged = mergeByMint(rows);
    assert.deepEqual(merged.map((r) => [r.mint, r.amount, r.accounts.length]), [[MINT, '150', 2]]);

    const calls = [];
    const rpc = {async call(method, params) {
        calls.push([method, params[1] && params[1].programId]);
        if (method === 'getBalance') { return {value: 500000000}; }
        if (params[1].programId === TOKEN_2022) { return {value: [parsedRow(MINT, '74252000000', 8, 'x'), parsedRow('Other1111111111111111111111111111111111111', '5', 2, 'y')]}; }
        return {value: [parsedRow('Nft11111111111111111111111111111111111111', '1', 0, 'z')]};
    }};
    const tokens = [{mint: MINT, label: 'ĐUST', decimals: 8}, {mint: 'GoviB1iy2QY5kq9wxw7raKGoAdFc9FHHFsnZaWUpY5C5', label: 'ĐUST (market/FUB test mint)', decimals: 8}];
    const out = await readBalances(rpc, FROM, tokens);
    assert.equal(out.sol, '500000000');
    assert.deepEqual(out.dust.map((t) => [t.label, t.amount]), [['ĐUST', '74252000000'], ['ĐUST (market/FUB test mint)', '0']]);
    assert.deepEqual(out.others.map((t) => [t.amount, t.nft]), [['5', false], ['1', true]]);
    assert.deepEqual(calls.map((c) => c[0]), ['getBalance', 'getTokenAccountsByOwner', 'getTokenAccountsByOwner']);
    // the account menu reads only SOL + Token-2022
    calls.length = 0;
    const menu = await readBalances(rpc, FROM, tokens, {withOthers: false});
    assert.equal(calls.length, 2);
    assert.deepEqual(menu.others, []);
    assert.ok(calls.every((c) => c[1] !== TOKEN_PROGRAM));
});

test('proxy RPC: posts JSON-RPC to the site proxy, surfaces errors', async () => {
    const seen = [];
    const rpc = createProxyRpc('/sol/rpc', {fetchImpl: async (url, init) => {
        seen.push([url, JSON.parse(init.body).method]);
        return {status: 200, json: async () => (JSON.parse(init.body).method === 'bad' ? {error: {code: -32601, message: 'method not allowed'}} : {result: 7})};
    }});
    assert.equal(await rpc.call('getBalance', [FROM]), 7);
    await assert.rejects(rpc.call('bad', []), /method not allowed/);
    assert.deepEqual(seen[0], ['/sol/rpc', 'getBalance']);
});

test('itemCounts: kinds with items only, labels', () => {
    assert.deepEqual(itemCounts({items: {flovatar: [1, 2], flobit: [], collectible: [1]}}, {flovatar: 'Flovatars', collectible: 'Stardust Collectibles'}),
        [{kind: 'flovatar', label: 'Flovatars', count: 2}, {kind: 'collectible', label: 'Stardust Collectibles', count: 1}]);
});

test('funding mode → action per wallet kind', () => {
    assert.equal(fundingAction('privy', 'account'), 'privy');
    assert.equal(fundingAction('privy', 'standard'), 'wallet-app');
    assert.equal(fundingAction('privy', 'injected'), 'wallet-app');
    assert.equal(fundingAction('faucet', 'account'), 'faucet');
    assert.equal(fundingAction('faucet', 'standard'), 'faucet');
    assert.equal(fundingAction('manual', 'account'), 'manual');
    assert.equal(fundingAction('manual', 'standard'), 'wallet-app');
    assert.equal(fundingAction('off', 'account'), 'off');
    assert.equal(fundingAction(undefined, 'account'), 'off');
});

test('suggested amount: need − balance + margin, 0.05 SOL when unknown, capped', () => {
    assert.equal(suggestLamports({}), 50000000);
    assert.equal(suggestLamports({needed: 30000000, balance: 5000000}), 35000000);
    assert.equal(suggestLamports({needed: 1000, balance: 1000000}), 10000000); // at least 0.01
    assert.equal(suggestLamports({needed: 900000000, balance: 0, cap: 100000000}), 100000000);
    assert.equal(suggestLamports({cap: 100000000}), 50000000);
    assert.equal(privyAmount(35000000), '0.035');
    assert.equal(privyAmount(0), '0.05');
    assert.equal(privyAmount(1), '0.01');
});

test('faucet texts, "not enough SOL" detection, wallet-app hint', () => {
    assert.match(faucetText('already_served', {retryAfter: 7200}), /3 times.*about 2 h.*faucet\.solana\.com/);
    assert.match(faucetText({error: 'daily_limit'}), /handed out/);
    assert.match(faucetText('faucet_empty'), /tap is empty/);
    assert.match(faucetText('not_signed_in'), /Verify your wallet/);
    assert.match(faucetText('ip_limit'), /several times today/);
    assert.match(faucetText(new Error('boom')), /could not be sent/);
    assert.ok(isNoSolText('Not enough SOL in this account to pay the network fee and the storage.'));
    assert.ok(isNoSolText('Not enough SOL in this wallet for the network fee and storage (rent). Add some devnet SOL and try again.'));
    assert.ok(isNoSolText('Transaction simulation failed: insufficient lamports 100, need 2000'));
    assert.ok(!isNoSolText('Not enough ĐUST in this wallet'));
    assert.ok(!isNoSolText('Solana is not answering'));
    assert.match(walletAppHint('Phantom'), /^Open Phantom and use its Buy button/);
});

function decode(tx) {
    const m = tx.message;
    const keys = m.staticAccountKeys.map((k) => k.toBase58());
    return {keys, header: m.header, lookups: m.addressTableLookups.length, ixs: m.compiledInstructions.map((ix) => ({program: keys[ix.programIdIndex], accounts: ix.accountKeyIndexes.map((i) => keys[i]), data: Buffer.from(ix.data)}))};
}

test('Send SOL: v0, one signer, one System transfer from the sender', () => {
    const tx = buildSolTransfer(web3, {from: FROM, to: TO, lamports: 1000000n, blockhash: BH});
    const d = decode(tx);
    assert.equal(tx.version, 0);
    assert.equal(d.lookups, 0);
    assert.equal(d.header.numRequiredSignatures, 1);
    assert.equal(d.keys[0], FROM);
    assert.equal(d.ixs.length, 1);
    assert.equal(d.ixs[0].program, '11111111111111111111111111111111');
    assert.deepEqual(d.ixs[0].accounts, [FROM, TO]);
    assert.equal(d.ixs[0].data.readUInt32LE(0), 2);
    assert.equal(d.ixs[0].data.readBigUInt64LE(4), 1000000n);
    assert.ok(tx.serialize().length < 1232);
});

test('Send ĐUST: idempotent ATA create + Token-2022 TransferChecked (mint, decimals, owner authority)', () => {
    const tx = buildTokenTransfer(web3, {from: FROM, to: TO, mint: MINT, amount: 100000000n, decimals: 8, blockhash: BH});
    const d = decode(tx);
    const srcAta = associatedTokenAddress(web3, FROM, MINT);
    const dstAta = associatedTokenAddress(web3, TO, MINT);
    assert.equal(d.header.numRequiredSignatures, 1);
    assert.equal(d.keys[0], FROM);
    assert.equal(d.ixs.length, 2);
    assert.equal(d.ixs[0].program, ATA_PROGRAM);
    assert.deepEqual([...d.ixs[0].data], [1]);
    assert.deepEqual(d.ixs[0].accounts, [FROM, dstAta, TO, MINT, '11111111111111111111111111111111', TOKEN_2022]);
    assert.equal(d.ixs[1].program, TOKEN_2022);
    assert.deepEqual(d.ixs[1].accounts, [srcAta, MINT, dstAta, FROM]);
    assert.equal(d.ixs[1].data[0], 12);
    assert.equal(d.ixs[1].data.readBigUInt64LE(1), 100000000n);
    assert.equal(d.ixs[1].data[9], 8);
    // a known source account is used as is
    const tx2 = buildTokenTransfer(web3, {from: FROM, to: TO, mint: MINT, amount: 1n, decimals: 8, blockhash: BH, source: TO});
    assert.equal(decode(tx2).ixs[1].accounts[0], TO);
});

test('recipient + amount checks, costs', () => {
    assert.equal(recipientProblem(web3, FROM, TO), '');
    assert.match(recipientProblem(web3, FROM, FROM), /your own address/);
    assert.match(recipientProblem(web3, FROM, 'nope'), /not a Solana address/);
    const pda = associatedTokenAddress(web3, TO, MINT); // off curve
    assert.equal(recipientProblem(web3, FROM, pda), '');
    assert.match(recipientProblem(web3, FROM, pda, {token: true}), /program account/);
    assert.equal(sendCost({kind: 'sol'}), 5000);
    assert.equal(sendCost({kind: 'token', recipientHasAccount: true, rentLamports: 2074080}), 5000);
    assert.equal(sendCost({kind: 'token', recipientHasAccount: false, rentLamports: 2074080}), 2079080);
    assert.equal(solSendProblem({balance: '500000000', lamports: 1000000n}), '');
    assert.match(solSendProblem({balance: '1000', lamports: 1000n}), /Not enough SOL/);
    assert.match(solSendProblem({balance: '1000000', lamports: 500000n}), /0\.00089/);
    assert.equal(solSendProblem({balance: '1005000', lamports: 1000000n}), ''); // everything minus the fee
    assert.deepEqual([...u64le(258n)], [2, 1, 0, 0, 0, 0, 0, 0]);
    assert.throws(() => u64le(-1n));
});

test('wallet relay: broadcast (signature / refused / transient), simulate, texts', async () => {
    const posts = [];
    let answer = {status: 200, body: {signature: 'SIG'}};
    const relay = createWalletRelay({rpc: {call: async () => 1}, sendUrl: '/sol/api/wallet/send', simulateUrl: '/sol/api/wallet/simulate',
        fetchImpl: async (url, init) => { posts.push([url, JSON.parse(init.body)]); return {status: answer.status, json: async () => answer.body}; }});
    assert.equal(await relay.broadcast(Uint8Array.from([1, 2, 3])), 'SIG');
    assert.deepEqual(posts[0], ['/sol/api/wallet/send', {tx: 'AQID', skipPreflight: true}]);
    answer = {status: 422, body: {error: 'refused: no transfer'}};
    await assert.rejects(relay.broadcast(Uint8Array.from([1])), (e) => e.refused === true && /no transfer/.test(e.message));
    answer = {status: 503, body: {error: 'Solana RPC unavailable'}};
    await assert.rejects(relay.broadcast(Uint8Array.from([1])), (e) => e.transient === true);
    answer = {status: 200, body: {result: {value: {err: null, logs: ['ok'], unitsConsumed: 150}}}};
    assert.deepEqual(await relay.simulate(Uint8Array.from([1])), {err: null, logs: ['ok'], unitsConsumed: 150});
    answer = {status: 422, body: {error: 'refused: this token cannot be sent from the wallet page'}};
    await assert.rejects(relay.simulate(Uint8Array.from([1])), (e) => e.refused === true);
    assert.equal(await relay.call('getBalance', []), 1);
    assert.equal(simulationText({err: null}), '');
    assert.match(simulationText({err: {InstructionError: [0, {Custom: 1}]}, logs: ['Program log: Error: insufficient funds']}), /Not enough/);
    assert.match(simulationText({err: 'AccountNotFound', logs: []}), /network fee/);
});
