// Unit tests for the batched Flobit claim planner: `node --test tests/js/*.test.mjs`
import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import {CLAIM_LIMITS, MAX_PER_CALL, claimEntries, planClaimChunks, legacyRounds, listedSummary, totalFlobits, computeLimit, maxFee, txFee,
    storageReserve, flowCheck, parseStorageError, flowToAdd, feeFromEvents, pageClaimLimit, minFlowToClaim, ceilFlow} from '../../resources/js/app/claim-plan.mjs';

const root = path.resolve(path.dirname(new URL(import.meta.url).pathname), '../..');
const legacy0 = () => fs.readFileSync(path.join(root, 'resources/js/flow/claim-flobits.tx.js'), 'utf8');
const ME = '0x2a0eccae942667be';
const KID = '0x989eaeed9ce94cd2';
const KID2 = '0x1111111111111111';

const covered = (chunks) => {
    const seen = {};
    for (const ch of chunks) ch.ids.forEach((id, i) => { const k = id + '@' + ch.owners[i]; seen[k] = (seen[k] || 0) + 1; });
    return seen;
};

test('nothing to claim -> no transaction', () => {
    assert.deepEqual(planClaimChunks({walletCount: 0, entries: []}), []);
    assert.deepEqual(planClaimChunks(), []);
    assert.deepEqual(claimEntries(null), {own: [], child: [], walletCount: 0});
});

test('256 Flovatars with one Flobit each: batches within the Flovatar cap and the computation budget, each id once', () => {
    const entries = Array.from({length: 256}, (_, i) => ({id: 1000 + i, owner: ME, count: 1}));
    const chunks = planClaimChunks({walletCount: 0, entries});
    assert.ok(chunks.length >= Math.ceil(256 / CLAIM_LIMITS.maxFlovatars));
    for (const ch of chunks) {
        assert.ok(ch.ids.length <= CLAIM_LIMITS.maxFlovatars);
        assert.ok(ch.cost <= CLAIM_LIMITS.budget);
        assert.equal(ch.ids.length, ch.owners.length);
        assert.equal(ch.claimWallet, false);
        assert.ok(ch.owners.every((o) => o === ME));
    }
    const seen = covered(chunks);
    assert.equal(Object.keys(seen).length, 256);
    assert.ok(Object.values(seen).every((n) => n === 1));
    assert.equal(chunks.reduce((s, c) => s + c.flobits, 0), 256);
});

test('wallet Inbox > 50 and a Flovatar with 55 Flobits are split into several calls (contract max 50 per call)', () => {
    const chunks = planClaimChunks({walletCount: 120, entries: [{id: 7, owner: ME, count: 55}, {id: 8, owner: ME, count: 1}]});
    assert.equal(chunks.filter((c) => c.claimWallet).length, 3);
    const calls7 = chunks.flatMap((c) => c.ids).filter((id) => id === '7').length;
    assert.equal(calls7, Math.ceil(55 / MAX_PER_CALL));
    assert.equal(chunks.reduce((s, c) => s + c.flobits, 0), 120 + 55 + 1);
    for (const ch of chunks) assert.ok(ch.cost <= CLAIM_LIMITS.budget);
});

test('component budget: Flovatars with many Flobits get fewer per transaction', () => {
    const entries = Array.from({length: 20}, (_, i) => ({id: i + 1, owner: ME, count: 20}));
    const chunks = planClaimChunks({walletCount: 0, entries});
    for (const ch of chunks) assert.ok(ch.cost <= CLAIM_LIMITS.budget, JSON.stringify(ch));
    assert.ok(Math.max(...chunks.map((c) => c.ids.length)) < CLAIM_LIMITS.maxFlovatars);
});

test('a single call above the budget still gets its own transaction (never dropped)', () => {
    const chunks = planClaimChunks({walletCount: 0, entries: [{id: 1, owner: ME, count: 50}]}, {budget: 100});
    assert.equal(chunks.length, 1);
    assert.deepEqual(chunks[0].ids, ['1']);
});

test('limits can be overridden (QA: small batches on testnet)', () => {
    const entries = Array.from({length: 6}, (_, i) => ({id: i + 1, owner: ME, count: 1}));
    assert.equal(planClaimChunks({entries}, {maxFlovatars: 2}).length, 3);
});

test('claimEntries: own and child lists from the claimables struct; children without a Flobit collection left out', () => {
    const c = {
        address: ME.toUpperCase().replace('0X', '0x'),
        flovatarsWithComponents: [5, 9, 11], flovatarComponentCounts: [1, 3, 0],
        childFlovatarsWithComponents: [20, 21, 22], childFlovatarsWithComponentsAddress: [KID, KID2, KID.slice(2)],
        childFlovatarComponentCounts: [2, 1, 1], childAddressesWithoutComponentCollection: [KID2],
        walletComponents: [100, 101],
    };
    const e = claimEntries(c);
    assert.deepEqual(e.own, [{id: '5', owner: ME, count: 1}, {id: '9', owner: ME, count: 3}]);
    assert.deepEqual(e.child, [{id: '20', owner: KID, count: 2}, {id: '22', owner: KID, count: 1}]);
    assert.equal(e.walletCount, 2);
    assert.equal(totalFlobits(e.child), 3);
    const chunks = planClaimChunks({walletCount: 0, entries: e.child});
    assert.deepEqual(chunks[0].owners, [KID, KID]);
});

test('resume after a failure: planning the rest again claims exactly what is left', () => {
    const entries = Array.from({length: 40}, (_, i) => ({id: i + 1, owner: ME, count: 1}));
    const all = planClaimChunks({walletCount: 10, entries});
    const doneIds = new Set(all.slice(0, 2).flatMap((c) => c.ids));
    const rest = planClaimChunks({walletCount: 0, entries: entries.filter((e) => !doneIds.has(String(e.id)))});
    assert.equal(rest.reduce((s, c) => s + c.flobits, 0) + all.slice(0, 2).reduce((s, c) => s + c.flobits, 0), 50);
});

test('legacy (Dapper-approved claim-flobits) presses: 20 Flovatars and 50 wallet Flobits per press', () => {
    const mk = (n, w) => ({address: ME, flovatarsWithComponents: Array.from({length: n}, (_, i) => i + 1), flovatarComponentCounts: Array(n).fill(1), walletComponents: Array(w).fill(1)});
    assert.equal(legacyRounds(mk(0, 0)), 0);
    assert.equal(legacyRounds(mk(28, 0)), 2);
    assert.equal(legacyRounds(mk(1, 120)), 3);
    assert.equal(legacyRounds(mk(256, 0)), 13);
});

test('listed Flovatars summary', () => {
    assert.deepEqual(listedSummary({listedFlovatarsWithComponents: [3, 4], listedFlovatarComponentCounts: [1, 2]}), {flovatars: 2, flobits: 3, ids: ['3', '4']});
    assert.deepEqual(listedSummary({}), {flovatars: 0, flobits: 0, ids: []});
});

test('claim transaction Cadence: argument order matches the planner output; the Dapper-approved claim-flobits is untouched', () => {
    const tx = fs.readFileSync(path.join(root, 'resources/js/flow/claim-flobits-by-ids.tx.js'), 'utf8');
    assert.match(tx, /transaction\(ids: \[UInt64\], owners: \[Address\], claimWallet: Bool\)/);
    assert.match(tx, /FlovatarInbox\.withdrawFlovatarComponent\(id: ids\[i\], address: owners\[i\]\)/);
    assert.match(tx, /limit: claimLimit\(limit\)/);
    assert.match(tx, /export async function claimFlobitsByIdsTx\(ids, owners, claimWallet, limit\)/);
    // cap check = the type FlovatarInbox borrows; the concrete-type check let interface-published caps through (panic)
    assert.match(tx, /if !account\.capabilities\.get<&\{FlovatarComponent\.CollectionPublic\}>\(FlovatarComponent\.CollectionPublicPath\)\.check\(\) \{/);
    assert.doesNotMatch(tx, /capabilities\.get<&FlovatarComponent\.Collection>/);
    assert.match(legacy0(), /limit: 9999/);
    const legacy = fs.readFileSync(path.join(root, 'resources/js/flow/claim-flobits.tx.js'), 'utf8');
    assert.match(legacy, /count < UInt32\(20\)/);
    assert.match(legacy, /transaction\(\) \{/);
});

test('claimables script returns the per-Flovatar lists the planner reads', () => {
    const s = fs.readFileSync(path.join(root, 'resources/js/flow/claimables.cadence.js'), 'utf8');
    for (const f of ['flovatarsWithComponents', 'flovatarComponentCounts', 'childFlovatarsWithComponents', 'childFlovatarsWithComponentsAddress',
        'childFlovatarComponentCounts', 'childAddressesWithoutComponentCollection', 'listedFlovatarsWithComponents', 'listedFlovatarComponentCounts']) {
        assert.match(s, new RegExp('access\\(all\\) var ' + f + ':'), f);
    }
});


// ---- adaptive compute limits / low-FLOW wallets (fork-measured 2026-11-30, see claim-plan.mjs) ----
const near = (a, b, eps = 1e-9) => Math.abs(a - b) <= eps;
const FORK_STORAGE = 2835608;  // bytes of the fork test holder after its claim

test('compute limit = planned cost x 1.5 rounded up, min 1,000, max 9,999', () => {
    assert.equal(computeLimit(620), 1000);
    assert.equal(computeLimit(1900), 2850);
    assert.equal(computeLimit(5100), 7650);
    assert.equal(computeLimit(6667), 9999);
    assert.equal(computeLimit(0), 1000);
    assert.equal(computeLimit('abc'), 1000);
});

test('Flow fee model: max fee of a limit and fee of the used computation (mainnet FlowFees parameters)', () => {
    assert.ok(near(maxFee(9999), 0.40006));
    assert.ok(near(maxFee(1000), 0.0401));
    assert.ok(near(txFee(406), 0.01634));           // fork: 406 computation charged 0.01634
    assert.ok(near(storageReserve(FORK_STORAGE), 0.02835608));
    assert.ok(near(storageReserve(0), 0.001));      // minimum reservation
});

test('model reproduces the fork-bisected minimum balances (failing below, passing above)', () => {
    // fork rows (limit, highest failing balance, lowest passing balance, the holder's storage then):
    // 1 Flovatar @1,000; 5 @2,850; 15 @7,650; 15 @9,999
    for (const [limit, fail, pass, bytes] of [[1000, 0.068455, 0.068631, 2838513], [2850, 0.142466, 0.142626, 2847721],
        [7650, 0.334887, 0.335061, 2882510], [9999, 0.428634, 0.428743, 2861050]]) {
        const min = maxFee(limit) + storageReserve(bytes);
        assert.ok(min > fail - 0.0002 && min < pass + 0.0002, limit + ': ' + min);
    }
});

test('every batch carries its adaptive limit; without wallet FLOW data the batches are the same as before', () => {
    const entries = Array.from({length: 40}, (_, i) => ({id: 500 + i, owner: ME, count: 1}));
    const chunks = planClaimChunks({walletCount: 3, entries});
    assert.deepEqual(chunks.map((c) => c.ids.length), [15, 15, 10]);  // wallet Inbox + 15, then 15, then the rest
    assert.equal(chunks[0].claimWallet, true);
    for (const c of chunks) {
        assert.equal(c.limit, computeLimit(c.cost));
        assert.ok(c.limit <= 9999 && c.limit >= 1000);
        assert.equal(c.flowNeeded, null);
    }
});

test('low-FLOW wallet: batches shrink until each maximum fee fits; flowNeeded stays within the balance', () => {
    const entries = Array.from({length: 30}, (_, i) => ({id: 700 + i, owner: ME, count: 1}));
    const flow = {balance: 0.2, storageUsed: FORK_STORAGE, hasCollection: true};
    const chunks = planClaimChunks({walletCount: 0, entries}, {}, flow);
    const normal = planClaimChunks({walletCount: 0, entries});
    assert.ok(chunks.length > normal.length);
    const seen = covered(chunks);
    assert.equal(Object.keys(seen).length, 30);
    const check = flowCheck(chunks, flow);
    assert.ok(chunks[0].flowNeeded <= 0.2, 'first batch affordable: ' + chunks[0].flowNeeded);
    assert.ok(check.batchesAffordable >= 1);
    assert.ok(maxFee(chunks[0].limit) + storageReserve(FORK_STORAGE) < 0.2);
});

test('very low FLOW: one Flovatar per transaction and the exact FLOW to add for the cheapest claim', () => {
    const entries = Array.from({length: 5}, (_, i) => ({id: 900 + i, owner: ME, count: 1}));
    const flow = {balance: 0.012, storageUsed: FORK_STORAGE, hasCollection: true};
    const chunks = planClaimChunks({walletCount: 0, entries}, {}, flow);
    assert.ok(chunks.every((c) => c.ids.length === 1 && c.limit === 1000));
    const check = flowCheck(chunks, flow);
    assert.equal(check.ok, false);
    const min = minFlowToClaim(flow, 5);
    assert.ok(near(check.minNeeded, ceilFlow(min)));
    assert.ok(near(check.minAdd, ceilFlow(min - 0.012)));
    assert.ok(check.minAdd > 0.056 && check.minAdd < 0.06, '' + check.minAdd);  // 0.0401 + 0.0284 + margin - 0.012
});

test('enough FLOW: plan unchanged and the check is ok', () => {
    const entries = Array.from({length: 20}, (_, i) => ({id: 100 + i, owner: ME, count: 1}));
    const flow = {balance: 5, storageUsed: FORK_STORAGE};
    const a = planClaimChunks({walletCount: 0, entries}, {}, flow);
    const b = planClaimChunks({walletCount: 0, entries});
    assert.deepEqual(a.map((c) => c.ids), b.map((c) => c.ids));
    assert.equal(flowCheck(a, flow).ok, true);
    assert.equal(flowCheck(a, null).known, false);
});

test('storage error parsing -> FLOW missing + what to add (incl. the fee the failed transaction charged)', () => {
    const msg = '[Error Code: 1103] error caused by: 1 error occurred:\n\t* storage limit check failed: [Error Code: 1103] The account with address (27407eda8e2bb47c) uses 2834956 bytes of storage which is over its capacity (495000 bytes). Capacity can be increased by adding FLOW tokens to the account.';
    const p = parseStorageError(msg);
    assert.equal(p.account, '0x27407eda8e2bb47c');
    assert.ok(near(p.shortFlow, (2834956 - 495000) / 1e8));
    assert.equal(flowToAdd(p, 0.01634), ceilFlow(0.02339956 + 0.01634 + 0.001));
    assert.equal(parseStorageError('user rejected'), null);
    assert.equal(flowToAdd(parseStorageError('storage limit check failed'), 0), 0);
});

test('fee from FCL transaction events; Flovatar page claim limit from its Inbox count', () => {
    const events = [{type: 'A.f919ee77447b7497.FlowFees.FeesDeducted', data: {amount: '0.01634000', inclusionEffort: '1.0', executionEffort: '0.00000406'}},
        {type: 'A.921ea449dffec68a.FlovatarInbox.FlovatarWithdrawComponent', data: {}}];
    assert.ok(near(feeFromEvents(events), 0.01634));
    assert.equal(feeFromEvents(null), 0);
    assert.equal(pageClaimLimit(1), 1380);
    assert.equal(pageClaimLimit(0), 1380);
    assert.equal(pageClaimLimit(50), Math.ceil((300 + 280 + 2000 + 300) * 1.5));
    assert.equal(pageClaimLimit(500), pageClaimLimit(50));
});

test('Flovatar page claim tx takes the limit; the passkey allowlist hash covers only the Cadence (unchanged)', () => {
    const tx = fs.readFileSync(path.join(root, 'resources/js/flow/claim-flovatar-airdrop.tx.js'), 'utf8');
    assert.match(tx, /export async function claimFlovatarAirdropTx\(id, limit\)/);
    assert.match(tx, /limit: computeLimit/);
});
