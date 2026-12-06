// node --test tests/js/portal.test.mjs — the Portal's pure helpers and its demo service (resources/js/portal).
import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import {fileURLToPath} from 'node:url';
import {
    b58decode, b58encode, isSolanaAddress, solanaAddressProblem, isTxId, shortAddr, toUnits, fmtFlow, fmtSol, solShortfall,
    flovatarCard, flobitCard, planCrossing, syntheticFlobitId, normalizeJob, jobProgress, isLocked, explorerUrl, explorerTxUrl,
    mergeHistory, txErrorMessage, solErrorMessage, quoteErrorMessage, kindOf, MAX_ITEMS, JOB_STATES, STATE_LABEL,
} from '../../resources/js/portal/core.mjs';
import {SOL_TX_MARGIN, isEmail, faceErrorMessage, faucetErrorMessage} from '../../resources/js/portal/core.mjs';
import {createMockApi, mockItems, mockTxId, MOCK_CONFIG, MOCK_TX_CODE, MOCK_RELAYER, DEMO_SOLANA_ADDRESS} from '../../resources/js/portal/mock.mjs';
import {createMockPrivy, DEMO_FACE_ADDRESS} from '../../resources/js/portal/mock.mjs';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const SYSTEM = '11111111111111111111111111111111';
const WSOL = 'So11111111111111111111111111111111111111112';
const TOKEN = 'TokenkegQfeZyiNwAJbNbGKPFXCWuBvf9Ss623VQ5DA';

test('base58 + Solana address check (32 bytes)', () => {
    assert.equal(b58decode(SYSTEM).length, 32);
    assert.ok(b58decode(SYSTEM).every((b) => b === 0));
    assert.equal(b58encode(b58decode(TOKEN)), TOKEN);
    assert.equal(b58encode(b58decode(WSOL)), WSOL);
    assert.equal(b58decode('0OIl'), null);
    for (const ok of [SYSTEM, WSOL, TOKEN, DEMO_SOLANA_ADDRESS, MOCK_RELAYER]) { assert.equal(isSolanaAddress(ok), true, ok); }
    for (const bad of ['', 'abc', '0x27407eda8e2bb47c', TOKEN.slice(0, -1), TOKEN + '1', TOKEN.replace('k', 'l'), '1'.repeat(31), '1'.repeat(33), 'luca.sol',
        '5'.repeat(88)]) {
        assert.equal(isSolanaAddress(bad), false, bad);
    }
    assert.equal(isSolanaAddress('  ' + TOKEN + ' '), true, 'spaces around a pasted address are fine');
});

test('pasted address problems are explained in plain words', () => {
    assert.equal(solanaAddressProblem(TOKEN), '');
    assert.match(solanaAddressProblem(''), /Paste/);
    assert.match(solanaAddressProblem('0x27407eda8e2bb47c'), /no 0x/);
    assert.match(solanaAddressProblem('luca.sol'), /\.sol/);
    assert.match(solanaAddressProblem(TOKEN.replace('k', 'l')), /characters/);
    assert.match(solanaAddressProblem(TOKEN.slice(0, 20)), /length/);
});

test('ids and short forms', () => {
    assert.equal(isTxId('F'.repeat(64)), true);
    assert.equal(isTxId('f'.repeat(63)), false);
    assert.equal(shortAddr(TOKEN), 'Toke…Q5DA');
    assert.equal(shortAddr('abc'), 'abc');
});

test('amounts: FLOW units and SOL (never rounded down)', () => {
    assert.equal(toUnits('0.1'), 10000000n);
    assert.equal(toUnits(1), 100000000n);
    assert.equal(toUnits('x'), null);
    assert.equal(fmtFlow('0.10000000'), '0.1');
    assert.equal(fmtFlow(123456789n), '1.23456789');
    assert.equal(fmtFlow('0'), '0');
    assert.equal(fmtSol(1000000000), '1');
    assert.equal(fmtSol(23456789), '0.0235');
    assert.equal(fmtSol(23400000), '0.0234');
    assert.equal(fmtSol(4435000), '0.00444');
    assert.equal(fmtSol(5000), '0.000005');
    assert.equal(fmtSol(0), '0');
    assert.equal(fmtSol(2500000000), '2.5');
    // what the page shows is always >= what is paid
    for (const l of [1, 4999, 5001, 123456, 9999999, 10000001, 37650000, 987654321]) {
        assert.ok(Number(fmtSol(l)) * 1e9 >= l - 0.5, String(l));
    }
    assert.equal(solShortfall(1000000000, 23456789), 0);
    assert.equal(SOL_TX_MARGIN, 900000, 'its own fee (5,000) + the minimum a Solana account must keep (890,880)');
    assert.equal(solShortfall(23456789, 23456789), 900000, 'the payer also needs its fee and must stay above the account minimum');
    assert.equal(solShortfall(23456789 + 900000, 23456789), 0);
    assert.equal(solShortfall(0, 100), 900100);
});

test('cards and the crossing plan', () => {
    const f = flovatarCard({id: '12', name: ' Rae ', metadata: {rareCount: '1', epicCount: '0', legendaryCount: '0'}, accessoryId: '8', hatId: null, eyeglassesId: '31', backgroundId: null});
    assert.deepEqual({id: f.id, name: f.name, named: f.named, rarity: f.rarity, image: f.image}, {id: '12', name: 'Rae', named: true, rarity: 'rare', image: '/api/image/12'});
    assert.deepEqual(f.equipped.map((e) => [e.slot, e.index, e.templateId, e.image]), [['Accessory', 0, '8', '/api/image/template/8'], ['Eyeglasses', 2, '31', '/api/image/template/31']]);
    const plain = flovatarCard({id: 3, name: '', metadata: {}}, 'https://x.test');
    assert.deepEqual([plain.name, plain.named, plain.rarity, plain.image, plain.equipped.length], ['Flovatar #3', false, 'common', 'https://x.test/api/image/3', 0]);
    const b = flobitCard({id: '40', templateId: '6', name: 'Top Hat', category: 'hat', rarity: 'Epic'});
    assert.deepEqual([b.id, b.templateId, b.category, b.rarity, b.image], ['40', '6', 'Hat', 'epic', '/api/image/template/6']);

    const flovatars = [plain, f, flovatarCard({id: '100', name: '', metadata: {}})];
    const flobits = [b, flobitCard({id: '7', templateId: '2', name: 'Spark', category: 'spark', rarity: 'common'})];
    const plan = planCrossing(flovatars, flobits, {flovatars: ['100', '12'], flobits: ['40', '999']});
    assert.deepEqual(plan.flovatarIds, ['12', '100'], 'numeric order');
    assert.deepEqual(plan.flobitIds, ['40'], 'unknown ids are dropped');
    assert.deepEqual([plan.count, plan.riders, plan.total], [3, 2, 5]);
    assert.equal(planCrossing(flovatars, flobits, {flovatars: [], flobits: []}).count, 0);
    assert.equal(MAX_ITEMS, 20);
});

test('synthetic id of an equipped Flobit (spec: 2^62 + flovatarId * 64 + slot)', () => {
    assert.equal(syntheticFlobitId('1', 0), '4611686018427387968');
    assert.equal(syntheticFlobitId('1', 3), '4611686018427387971');
    assert.equal(syntheticFlobitId('6789', 1), (4611686018427387904n + 6789n * 64n + 1n).toString());
});

test('job answers are normalised (spec v1.1 fields)', () => {
    const job = normalizeJob({
        job: 'a'.repeat(32), state: 'awaiting_payment', sender: '0x27407eda8e2bb47c', solanaAddress: TOKEN, txId: 'f'.repeat(64), lamports: 1,
        pay: {relayer: WSOL, reference: SYSTEM, lamports: 9300000},
        items: [
            {kind: 1, flowId: 12, name: 'Rae', image: '/a.svg', status: 'done', asset: TOKEN, sig: 's', cost: 3},
            {kind: 2, flowId: '4611686018427388672', equippedIn: 12, slot: 'hat', synthetic: true, image: '/b.svg', status: 'minting'},
            {kind: 'flobit', flowId: 40, image: '', status: 'weird'},
        ],
    });
    assert.equal(job.id, 'a'.repeat(32));
    assert.deepEqual([job.state, job.lamports, job.relayer, job.reference], ['awaiting_payment', 9300000, WSOL, SYSTEM]);
    assert.deepEqual(job.items.map((i) => [i.kind, i.flowId, i.name, i.equippedIn, i.status]), [
        ['flovatar', '12', 'Rae', null, 'done'], ['flobit', '4611686018427388672', 'Hat', '12', 'minting'], ['flobit', '40', 'Flobit', null, 'queued'],
    ]);
    assert.deepEqual(jobProgress(job), {total: 3, done: 1, failed: 0, percent: 33});
    assert.deepEqual(jobProgress(null), {total: 0, done: 0, failed: 0, percent: 0});

    const done = normalizeJob({job: 'b', state: 'done', deposited: 100, spent: 80, refund: 15, refundSig: 'r', depositSig: 'd', items: []});
    assert.deepEqual([done.deposited, done.spent, done.refund, done.refundSig, done.depositSig, done.reference], [100, 80, 15, 'r', 'd', '']);
    assert.equal(normalizeJob({state: 'something-new'}, 'x').state, 'minting');
    assert.equal(normalizeJob(null, 'x').id, 'x');
    assert.deepEqual([kindOf(1), kindOf('1'), kindOf('Flovatar'), kindOf(2), kindOf('flobit')], ['flovatar', 'flovatar', 'flovatar', 'flobit', 'flobit']);
    for (const s of JOB_STATES) { assert.ok(STATE_LABEL[s], s); }
    assert.deepEqual(['quoted', 'funded', 'expired'].map(isLocked), [false, false, false]);
    assert.deepEqual(['awaiting_payment', 'waiting_seal', 'minting', 'refunding', 'done', 'needs_review', 'failed'].map(isLocked), [true, true, true, true, true, true, true]);
});

test('explorer links', () => {
    assert.equal(explorerUrl({cluster: 'devnet', explorer: 'https://explorer.solana.com'}, TOKEN), 'https://explorer.solana.com/address/' + TOKEN + '?cluster=devnet');
    assert.equal(explorerUrl(null, TOKEN), 'https://explorer.solana.com/address/' + TOKEN + '?cluster=devnet');
    assert.equal(explorerUrl({cluster: 'mainnet-beta', explorer: 'https://explorer.solana.com/'}, TOKEN), 'https://explorer.solana.com/address/' + TOKEN);
    assert.equal(explorerUrl({cluster: 'devnet', explorer: 'https://x.test/a/{address}?c=devnet'}, TOKEN), 'https://x.test/a/' + TOKEN + '?c=devnet');
    assert.equal(explorerTxUrl({cluster: 'devnet'}, 'SIG'), 'https://explorer.solana.com/tx/SIG?cluster=devnet');
});

test('history: two answers, one row per crossing, newest first', () => {
    const rows = mergeHistory(
        [{job: 'a', state: 'done', created: '2026-12-01T10:00:00Z', count: 2}, {job: 'b', txId: 't', state: 'minting', created: '2026-12-03T10:00:00Z', count: 1}],
        [{job: 'a', state: 'done', created: '2026-12-01T10:00:00Z', count: 2}, {job: 'c', state: 'awaiting_payment', created: 1796400000, count: 5}],
        null,
    );
    assert.deepEqual(rows.map((r) => r.job), ['c', 'b', 'a']);
    assert.equal(rows[1].txId, 't');
    assert.equal(rows[0].time, 1796400000000);
    assert.deepEqual(mergeHistory(undefined, 'x'), []);
});

test('error sentences', () => {
    assert.match(txErrorMessage(new Error('User rejected signature')), /cancelled/);
    assert.match(txErrorMessage('Declined: Externally Halted'), /cancelled/);
    assert.match(txErrorMessage('[Error Code: 1103] storage capacity exceeded'), /FLOW/);
    assert.match(txErrorMessage('[Error Code: 1101] Could not borrow'), /no longer in your wallet/);
    assert.match(txErrorMessage('boom'), /did not go through/);
    assert.match(solErrorMessage({code: 4001, message: 'x'}, 'Phantom'), /cancelled in Phantom/);
    assert.match(solErrorMessage(new Error('Transfer: insufficient lamports')), /Not enough SOL/);
    assert.match(solErrorMessage(new Error('Blockhash not found')), /expired/);
    assert.match(quoteErrorMessage(new Error('not_owned')), /no longer in your Flow wallet/);
    assert.match(quoteErrorMessage(new Error('bad_item_count')), /too many/);
    assert.match(quoteErrorMessage(new Error('x')), /right now/);
});

test('Face ID account: email check and error sentences', () => {
    assert.equal(isEmail('luca@example.com'), true);
    assert.equal(isEmail(' luca@example.com '), true);
    for (const bad of ['', 'luca', 'luca@', 'luca@example', 'lu ca@example.com']) { assert.equal(isEmail(bad), false, bad); }
    assert.match(faceErrorMessage(new Error('Invalid email and code combination'), 'code'), /not right/);
    assert.match(faceErrorMessage(new Error('too_many_requests'), 'email'), /Too many/);
    const closed = Object.assign(new Error('The operation either timed out or was not allowed.'), {name: 'NotAllowedError'});
    assert.match(faceErrorMessage(closed, 'passkey'), /prompt was closed/);
    assert.match(faceErrorMessage(closed, 'signin'), /start with your email/);
    assert.match(faceErrorMessage(new Error('Origin not allowed'), 'email'), /not set up for this site/);
    assert.match(faceErrorMessage(new Error('Failed to fetch dynamically imported module: https://x/js/portal-privy/index.js'), 'email'), /could not load/);
    assert.match(faceErrorMessage(new Error('load'), 'load'), /could not load/);
    assert.match(faceErrorMessage(new Error('Privy Solana wallet: timed out'), 'wallet'), /too long/);
    assert.match(faceErrorMessage(new Error('boom'), 'wallet'), /could not open your Solana account/);
    assert.match(faceErrorMessage(new Error('boom'), 'email'), /could not send the code/);
    // no jargon in any of them
    for (const stage of ['email', 'code', 'passkey', 'signin', 'wallet', 'load']) {
        assert.equal(/privy|webauthn|sdk|credential/i.test(faceErrorMessage(new Error('x'), stage)), false, stage);
    }
    assert.match(faucetErrorMessage(new Error('already_served')), /last 24 hours/);
    assert.match(faucetErrorMessage(new Error('daily_limit')), /today/);
    assert.match(faucetErrorMessage(new Error('faucet_empty')), /empty right now/);
    assert.match(faucetErrorMessage(new Error('job_not_payable')), /step 2/);
    assert.match(faucetErrorMessage(new Error('x')), /Try again/);
});

test('demo config follows the service shape and carries the real transaction', () => {
    assert.deepEqual(Object.keys(MOCK_CONFIG), ['flow', 'kinds', 'solana', 'payment']);
    assert.deepEqual(Object.keys(MOCK_CONFIG.flow), ['network', 'accessNode', 'discovery', 'lockAccount', 'contracts', 'txCode', 'txCodeSha256', 'maxItems', 'lockAccountV2', 'txCodeV2', 'txCodeV2Sha256']);
    assert.deepEqual(MOCK_CONFIG.kinds.sponsored, [7, 8]);
    assert.equal(MOCK_CONFIG.solana.faucet.perAddressPerDay, 3);
    assert.deepEqual(Object.keys(MOCK_CONFIG.solana), ['cluster', 'program', 'collections', 'explorer', 'relayer', 'rpcProxy', 'send', 'faucet']);
    assert.deepEqual(Object.keys(MOCK_CONFIG.payment), ['txMarginLamports', 'refundFeeLamports', 'expiryHours']);
    assert.match(MOCK_TX_CODE, /transaction\(flovatarIds: \[UInt64\], flobitIds: \[UInt64\], solanaAddress: String, jobId: String\)/);
    assert.ok(MOCK_TX_CODE.includes(MOCK_CONFIG.flow.lockAccount));
    assert.equal(/FlowToken|\bfee\b|UFix64/.test(MOCK_TX_CODE.replace(/\/\/.*$/gm, '')), false, 'no FLOW fee in the transaction');
});

function demo(opts = {}) {
    let clock = 1764900000000;
    const api = createMockApi({latency: 0, now: () => clock, ...opts});
    const flovatar = flovatarCard({id: '1', name: '', metadata: {}, accessoryId: '8', hatId: '6', eyeglassesId: null, backgroundId: null});
    const flobit = flobitCard({id: '18', templateId: '4', name: 'Spark', category: 'spark', rarity: 'common'});
    const plan = planCrossing([flovatar], [flobit], {flovatars: ['1'], flobits: ['18']});
    return {api, plan, tick: (ms) => { clock += ms; }};
}
const ask = (d) => d.api.quote({flowAddress: '0x27407eda8e2bb47c', solanaAddress: TOKEN, flovatarIds: d.plan.flovatarIds, flobitIds: d.plan.flobitIds, plan: d.plan});

test('demo service: quote -> deposit -> fund -> lock -> minting -> refund -> done', async () => {
    const d = demo();
    assert.deepEqual(mockItems(d.plan).map((i) => [i.kind, i.flowId, i.equippedIn || null]), [
        [1, '1', null], [2, syntheticFlobitId('1', 0), '1'], [2, syntheticFlobitId('1', 1), '1'], [2, '18', null],
    ]);
    const cfg = await d.api.config();
    assert.equal(cfg.solana.relayer, MOCK_RELAYER);

    const q = await ask(d);
    assert.deepEqual(Object.keys(q), ['job', 'reference', 'relayer', 'lamports', 'sponsored', 'items']);
    assert.equal(q.sponsored, false);
    assert.match(q.job, /^[0-9a-f]{32}$/, 'job id = 32 lowercase hex chars');
    assert.equal(isSolanaAddress(q.reference) && isSolanaAddress(q.relayer), true);
    assert.equal(q.items, 4, 'equipped Flobits are priced too');
    assert.ok(q.lamports > 0);

    let job = await d.api.job(q.job);
    assert.equal(job.state, 'quoted');
    assert.deepEqual(job.pay, {relayer: q.relayer, reference: q.reference, lamports: q.lamports});
    assert.deepEqual(await d.api.history({flow: '0x27407eda8e2bb47c'}), [], 'quotes without payment are not history');

    assert.equal((await d.api.rpc({method: 'getBalance'})).result.value, 2500000000);
    assert.equal(isSolanaAddress((await d.api.rpc({method: 'getLatestBlockhash'})).result.value.blockhash), true);
    assert.ok((await d.api.rpc({method: 'sendTransaction'})).error, 'the proxy is read-only');

    const signature = d.api.deposit(q.job, DEMO_SOLANA_ADDRESS);
    assert.deepEqual(await d.api.fund({job: q.job, signature}), {ok: true, state: 'funded'});
    job = await d.api.job(q.job);
    assert.deepEqual([job.state, job.deposited, job.depositSig, job.pay], ['funded', q.lamports, signature, undefined]);
    assert.equal((await d.api.history({solana: DEMO_SOLANA_ADDRESS}))[0].state, 'funded');

    const txId = mockTxId(q.job);
    assert.equal(isTxId(txId), true);
    d.api.register(txId, q.job);
    assert.deepEqual(await d.api.lock({txId}), {job: q.job, txId, state: 'funded'});
    assert.equal((await d.api.job(txId)).job, q.job, 'a job is found by its Flow transaction id too');

    d.tick(5300);
    job = await d.api.job(q.job);
    assert.equal(job.state, 'minting');
    assert.deepEqual(job.items.map((i) => i.status), ['minting', 'queued', 'queued', 'queued']);
    d.tick(2000);
    job = await d.api.job(q.job);
    assert.deepEqual(job.items.map((i) => i.status), ['done', 'minting', 'queued', 'queued']);
    assert.equal(isSolanaAddress(job.items[0].asset), true);
    d.tick(6000);
    job = await d.api.job(q.job);
    assert.equal(job.state, 'refunding');
    d.tick(2000);
    job = await d.api.job(q.job);
    assert.equal(job.state, 'done');
    assert.equal(job.spent + job.refund + MOCK_CONFIG.payment.refundFeeLamports, job.deposited);
    assert.ok(job.refundSig);
    assert.deepEqual((await d.api.history({flow: '0x27407EDA8E2BB47C'})).map((r) => [r.job, r.txId, r.state, r.count]), [[q.job, txId, 'done', 4]]);
    await assert.rejects(d.api.job('nope'), (e) => e.status === 404);
    await assert.rejects(d.api.quote({flowAddress: '0x1', solanaAddress: TOKEN, flovatarIds: [], flobitIds: []}), /bad_item_count/);
});

test('demo service: locked but unpaid -> awaiting_payment -> pay to complete; failing item -> needs_review; storage survives', async () => {
    const d = demo({unpaid: true});
    const q = await ask(d);
    await d.api.fund({job: q.job, signature: d.api.deposit(q.job, DEMO_SOLANA_ADDRESS)});
    const txId = mockTxId(q.job);
    d.api.register(txId, q.job);
    await d.api.lock({txId});
    d.tick(6000);
    let job = await d.api.job(q.job);
    assert.equal(job.state, 'awaiting_payment');
    assert.equal(job.pay.lamports, q.lamports);
    assert.equal((await d.api.history({flow: '0x27407eda8e2bb47c'}))[0].state, 'awaiting_payment');
    await d.api.fund({job: q.job, signature: 'again'});
    d.tick(100);
    assert.equal((await d.api.job(q.job)).state, 'minting');

    const f = demo({fail: true});
    const fq = await ask(f);
    await f.api.fund({job: fq.job, signature: f.api.deposit(fq.job, DEMO_SOLANA_ADDRESS)});
    f.api.register(mockTxId(fq.job), fq.job);
    await f.api.lock({txId: mockTxId(fq.job)});
    f.tick(60000);
    job = await f.api.job(fq.job);
    assert.equal(job.state, 'needs_review');
    assert.deepEqual(job.items.map((i) => i.status), ['done', 'done', 'done', 'failed']);

    const store = new Map();
    const storage = {getItem: (k) => (store.has(k) ? store.get(k) : null), setItem: (k, v) => store.set(k, v)};
    const a = createMockApi({latency: 0, storage});
    const sq = await a.quote({flowAddress: '0x1', solanaAddress: TOKEN, flovatarIds: ['5'], flobitIds: []});
    assert.equal((await createMockApi({latency: 0, storage}).job(sq.job)).state, 'quoted', 'a reload finds the job again');
});

test('demo Face ID account: starts empty, the faucet gives exactly what the quote misses, the deposit spends it', async () => {
    const d = demo();
    const q = await ask(d);
    const balance = async (a) => (await d.api.rpc({method: 'getBalance', params: [a, {commitment: 'confirmed'}]})).result.value;
    assert.equal(await balance(DEMO_FACE_ADDRESS), 0, 'a new account holds nothing');
    assert.equal(await balance(DEMO_SOLANA_ADDRESS), 2500000000, 'the demo wallet is funded');
    assert.equal(solShortfall(await balance(DEMO_FACE_ADDRESS), q.lamports), q.lamports + SOL_TX_MARGIN);
    const f = await d.api.faucet({address: DEMO_FACE_ADDRESS, job: q.job});
    assert.equal(f.ok, true);
    assert.equal(f.lamports, q.lamports + SOL_TX_MARGIN);
    assert.equal(solShortfall(await balance(DEMO_FACE_ADDRESS), q.lamports), 0);
    assert.equal((await d.api.faucet({address: DEMO_FACE_ADDRESS, job: q.job})).lamports, 0, 'nothing more when it is enough');
    d.api.deposit(q.job, DEMO_FACE_ADDRESS);
    assert.equal(await balance(DEMO_FACE_ADDRESS), SOL_TX_MARGIN - 5000);
    await assert.rejects(d.api.faucet({address: DEMO_FACE_ADDRESS, job: 'nope'}), /unknown job/);
    await assert.rejects(demo({nofaucet: true}).api.faucet({address: DEMO_FACE_ADDRESS, job: q.job}), /faucet_empty/);
    await assert.rejects(d.api.send({transaction: 'AA=='}), /send_failed/, 'the demo never broadcasts');
});

test('demo Face ID provider: email -> code -> passkey -> account; session survives a reload; sign out', async () => {
    const data = {};
    const storage = {getItem: (k) => (k in data ? data[k] : null), setItem: (k, v) => { data[k] = String(v); }};
    const p = createMockPrivy({storage, latency: 0});
    await p.init();
    assert.equal(await p.restore(), null);
    await assert.rejects(p.sendCode('fail@example.com'), /too_many/);
    await p.sendCode('luca@example.com');
    await assert.rejects(p.verifyCode('000000'), /Invalid/);
    assert.deepEqual(await p.verifyCode('123456'), {hasPasskey: false, address: null});
    await p.savePasskey();
    const address = await p.ensureWallet();
    assert.equal(address, DEMO_FACE_ADDRESS);
    assert.equal(isSolanaAddress(address), true);
    assert.deepEqual(p.session(), {userId: 'demo', email: 'luca@example.com', address, passkeys: 1});
    // a reload: a new provider over the same storage
    const again = createMockPrivy({storage, latency: 0});
    assert.equal((await again.restore()).address, address);
    await again.logout();
    assert.equal(await createMockPrivy({storage, latency: 0}).restore(), null);
    // returning holder: the passkey brings the same account back; the email code path skips the passkey step
    const back = createMockPrivy({storage, latency: 0});
    assert.equal((await back.signInWithPasskey()).email, 'luca@example.com');
    assert.equal(await back.ensureWallet(), address);
    await back.logout();
    await back.sendCode('luca@example.com');
    assert.deepEqual(await back.verifyCode('654321'), {hasPasskey: true, address});
    await assert.rejects(back.signTransaction(new Uint8Array(1)), /never signs/);
    assert.equal((await back.exportKey()).demo, true);
});

test('portal sources: no ** (Babel -> Math.pow breaks BigInt) and no signing call besides the one payment', () => {
    const dir = path.join(root, 'resources/js/portal');
    for (const f of fs.readdirSync(dir)) {
        const src = fs.readFileSync(path.join(dir, f), 'utf8');
        const code = src.replace(/`[\s\S]*?`/g, '``').replace(/\/\*[\s\S]*?\*\//g, '').replace(/\/\/.*$/gm, '');
        assert.equal(/\S\s*\*\*\s*\S/.test(code), false, f + ' uses **');
        assert.equal(/signMessage|signAllTransactions|signAndSendAllTransactions|signUserMessage/.test(code), false, f + ' must not ask for other signatures');
        if (f !== 'solana.js') { assert.equal(/signAndSendTransaction/.test(code), false, f); }
        // the Face ID account signs exactly one thing, the same SOL deposit: one call in index.js (mock.mjs only refuses)
        const signs = (code.match(/\.signTransaction\(/g) || []).length;
        assert.equal(signs, f === 'index.js' ? 1 : 0, f + ' signTransaction calls');
        if (f === 'index.js') { assert.match(code, /face\.signTransaction\(transaction\.serialize\(\)\)/); }
    }
});

// ---- portal v2 (docs/PORTAL-V2.md): every kind, ĐUST, sponsored vouchers, Add-vs-Pay wording
import {voucherKind, flobotCard, collectibleCard, packCard, kindCount, kindNumber, solNeedBreakdown} from '../../resources/js/portal/core.mjs';
import {DEMO_HOLDINGS} from '../../resources/js/portal/mock.mjs';

test('v2: kinds, voucher templates and counts', () => {
    assert.deepEqual([1, 2, 3, 4, 5, 6, 7, 8].map(kindOf), ['flovatar', 'flobit', 'flobot', 'collectible', 'pack', 'dust', 'island', 'fub']);
    assert.equal(kindNumber('pack'), 5);
    const v = MOCK_CONFIG.kinds.vouchers;
    assert.deepEqual(['69', '70', '71', '72', '73', '74', '4'].map((t) => voucherKind(t, v)), ['island', 'island', 'island', 'fub', 'fub', 'fub', null]);
    assert.equal(kindCount('flobot', 1), '1 Flobot');
    assert.equal(kindCount('collectible', 2), '2 Stardust Collectibles');
    assert.equal(kindCount('island', 3), '3 Island vouchers');
});

test('v2: planCrossing carries Flobots, collectibles, known packs and an exact ĐUST amount', () => {
    const fl = flovatarCard({id: '1', name: '', metadata: {}, accessoryId: '8', hatId: null, eyeglassesId: null, backgroundId: null});
    const fb = [flobitCard({id: '72103', templateId: '69', name: 'Land', category: 'terrakit', rarity: 'common'}), flobitCard({id: '18', templateId: '4', name: 'Spark', category: 'spark', rarity: 'common'})];
    fb[0].voucher = voucherKind('69', MOCK_CONFIG.kinds.vouchers);
    const more = {flobots: DEMO_HOLDINGS.flobots.map(flobotCard), collectibles: DEMO_HOLDINGS.collectibles.map(collectibleCard), packs: DEMO_HOLDINGS.packs.map(packCard)};
    const p = planCrossing([fl], fb, {flovatars: ['1'], flobits: ['72103', '18'], flobots: ['2', '1'], collectibles: ['1'], packs: ['16356'], dust: '25.5'}, more);
    assert.deepEqual([p.flobotIds, p.collectibleIds, p.packIds], [['1', '2'], ['1'], ['16356']], 'sorted by id');
    assert.equal(p.dust, '25.50000000', 'UFix64 string, no float rounding');
    assert.equal(p.count, 7);
    assert.equal(p.riders, 1);
    assert.deepEqual(p.byKind, {flovatar: 1, island: 1, flobit: 2, flobot: 2, collectible: 1, pack: 1});
    assert.equal(p.v2, true);
    const dustOnly = planCrossing([], [], {dust: '0.00000001'}, more);
    assert.deepEqual([dustOnly.count, dustOnly.empty, dustOnly.dust], [0, false, '0.00000001'], 'ĐUST can cross alone');
    assert.equal(planCrossing([], [], {dust: '0'}, more).empty, true);
    assert.equal(planCrossing([], [], {flovatars: []}).v2, false, 'v1 picks stay v1');
    assert.equal(packCard({id: '9'}).known, false, 'a pack without a manifest cannot cross');
});

test('v2: Add SOL vs Pay — the difference is what the account must keep (rent-exempt minimum + fee)', () => {
    const b = solNeedBreakdown(27800000);
    assert.deepEqual(b, {pay: '0.0278', need: '0.0287', keep: '0.0009'});
    assert.equal(SOL_TX_MARGIN, 900000);
});

test('v2: demo quote of TerraKit vouchers only is sponsored (nothing to pay) and completes without a refund', async () => {
    let clock = 1764900000000;
    const api = createMockApi({latency: 0, now: () => clock});
    const fb = flobitCard({id: '72103', templateId: '69', name: 'Land', category: 'terrakit', rarity: 'common'});
    fb.voucher = 'island';
    const plan = planCrossing([], [fb], {flobits: ['72103']});
    const q = await api.quote({flowAddress: '0x27407eda8e2bb47c', solanaAddress: TOKEN, flovatarIds: [], flobitIds: ['72103'], plan});
    assert.deepEqual([q.lamports, q.sponsored], [0, true]);
    let job = await api.job(q.job);
    assert.deepEqual([job.state, job.pay, job.sponsored], ['funded', undefined, true]);
    const txId = mockTxId(q.job);
    api.register(txId, q.job);
    await api.lock({txId});
    clock += 60000;
    job = await api.job(q.job);
    assert.deepEqual([job.state, job.items[0].kind, job.refund], ['done', 7, 0]);
});

test('v2: faucet refusal names the 3-per-day limit; v2 quote errors read plainly', () => {
    assert.match(faucetErrorMessage(new Error('already_served')), /3 times in the last 24 hours/);
    assert.match(quoteErrorMessage(new Error('kind_not_open')), /cannot cross yet/);
    assert.match(quoteErrorMessage(new Error('pack_unknown')), /inside one of these packs/);
    assert.match(quoteErrorMessage(new Error('bad_dust_amount')), /ĐUST amount/);
});
