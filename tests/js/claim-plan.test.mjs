// Unit tests for the batched Flobit claim planner: `node --test tests/js/*.test.mjs`
import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import {CLAIM_LIMITS, MAX_PER_CALL, claimEntries, planClaimChunks, legacyRounds, listedSummary, totalFlobits} from '../../resources/js/app/claim-plan.mjs';

const root = path.resolve(path.dirname(new URL(import.meta.url).pathname), '../..');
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
    assert.match(tx, /limit: 9999/);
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
