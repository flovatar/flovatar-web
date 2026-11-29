/**
 * Flobit Inbox claims in batches (resources/js/flow/claim-flobits-by-ids.tx.js).
 *
 * The claimables script (get-claimables) lists the Flovatars that really have Flobits waiting in their Inbox, with the
 * number of Flobits each, for this account and for its linked (HybridCustody child) accounts. Instead of one transaction
 * that walks over every Flovatar of the account, "Claim all" sends only those ids, split into batches that stay well under
 * the 9,999 computation limit of a Flow transaction. The cost model below was measured on a mainnet fork
 * (FlovatarInbox.withdrawFlovatarComponent: a fixed part per Flovatar + a part per Flobit, max 50 Flobits per call).
 *
 * Pure functions, no DOM / FCL: unit tested in tests/js/claim-plan.test.mjs.
 */

// FlovatarInbox.withdrawFlovatarComponent / withdrawWalletComponent deliver at most 50 Flobits per call.
export const MAX_PER_CALL = 50;

export const CLAIM_LIMITS = Object.freeze({
    budget: 6000,          // computation units per transaction (limit 9,999; keep a wide margin)
    maxFlovatars: 15,      // Flovatar claims per transaction, whatever the budget says
    base: 300,             // transaction overhead (prepare, collection check)
    flovatarBase: 280,     // per withdrawFlovatarComponent call (owner check, Inbox borrow)
    perComponent: 40,      // per Flobit moved (withdraw + deposit + event)
    walletBase: 100,       // withdrawWalletComponent call
});
// Measured (mainnet fork, real drop state): 1 / 5 / 10 / 15 Flovatars with one Flobit each = 481-530 / 1,559 / 2,809 /
// 3,927; 20 Flovatars 5,053-6,300 (Flovatars differ: up to ~300 each); one Flovatar with 50 Flobits 2,134; 50 wallet-Inbox
// Flobits 1,887. With 15 Flovatars per transaction a batch stays under ~5,000 (half the limit).

const toInt = (v) => {
    const n = parseInt(v, 10);
    return Number.isFinite(n) && n > 0 ? n : 0;
};

const normAddr = (a) => {
    if (!a) return '';
    const s = String(a).trim().toLowerCase();
    return s.startsWith('0x') ? s : '0x' + s;
};

/**
 * Flovatars with Flobits in their Inbox, from a claimables struct.
 * own:   [{id, owner: <account>, count}] for the account's own Flovatars
 * child: [{id, owner: <child address>, count}] for Flovatars held by linked child accounts that can receive Flobits
 *        (children without a Flobit collection are left out: the contract would panic; see childrenWithoutCollection)
 */
export function claimEntries(claimables) {
    const c = claimables || {};
    const self = normAddr(c.address);
    const own = [];
    const ids = c.flovatarsWithComponents || [];
    const counts = c.flovatarComponentCounts || [];
    ids.forEach((id, i) => {
        const n = toInt(counts[i]);
        if (n > 0) own.push({id: String(id), owner: self, count: n});
    });
    const blocked = new Set((c.childAddressesWithoutComponentCollection || []).map(normAddr));
    const child = [];
    const cids = c.childFlovatarsWithComponents || [];
    const caddr = c.childFlovatarsWithComponentsAddress || [];
    const ccounts = c.childFlovatarComponentCounts || [];
    cids.forEach((id, i) => {
        const owner = normAddr(caddr[i]);
        const n = toInt(ccounts[i]);
        if (owner && n > 0 && !blocked.has(owner)) child.push({id: String(id), owner, count: n});
    });
    return {own, child, walletCount: (c.walletComponents || []).length};
}

const flovatarCost = (n, L) => L.flovatarBase + L.perComponent * Math.min(n, MAX_PER_CALL);
const walletCost = (n, L) => L.walletBase + L.perComponent * Math.min(n, MAX_PER_CALL);

/**
 * Split the claim into transactions.
 * input:  {walletCount, entries: [{id, owner, count}]}
 * output: [{claimWallet, ids: [String], owners: [String], flobits, cost}] in order; every Flobit is covered once:
 *         a Flovatar with more than 50 Flobits appears in ceil(n/50) calls, a wallet Inbox with more than 50 Flobits
 *         gets claimWallet in ceil(n/50) transactions.
 */
export function planClaimChunks({walletCount = 0, entries = []} = {}, limits = {}) {
    const L = {...CLAIM_LIMITS, ...(limits || {})};
    const calls = [];
    for (const e of entries) {
        let left = toInt(e.count);
        while (left > 0) {
            const n = Math.min(left, MAX_PER_CALL);
            calls.push({id: String(e.id), owner: normAddr(e.owner), n});
            left -= n;
        }
    }
    let walletLeft = toInt(walletCount);
    const chunks = [];
    let cur = null;
    const open = () => {
        cur = {claimWallet: false, ids: [], owners: [], flobits: 0, cost: L.base};
        chunks.push(cur);
    };
    // wallet Inbox first (one call per transaction, max 50 Flobits per call)
    while (walletLeft > 0) {
        const n = Math.min(walletLeft, MAX_PER_CALL);
        open();
        cur.claimWallet = true;
        cur.flobits += n;
        cur.cost += walletCost(n, L);
        walletLeft -= n;
    }
    for (const call of calls) {
        const c = flovatarCost(call.n, L);
        const fits = cur && cur.ids.length < L.maxFlovatars && (cur.cost + c <= L.budget || cur.ids.length === 0 && !cur.claimWallet);
        if (!fits) open();
        cur.ids.push(call.id);
        cur.owners.push(call.owner);
        cur.flobits += call.n;
        cur.cost += c;
    }
    return chunks;
}

/** Number of "Claim all" presses the legacy (Dapper-approved) transaction needs: 20 Flovatars + 50 wallet Flobits each. */
export function legacyRounds(claimables) {
    const {own, walletCount} = claimEntries(claimables);
    const byFlovatar = own.reduce((m, e) => Math.max(m, Math.ceil(e.count / MAX_PER_CALL)), 0);
    return Math.max(Math.ceil(own.length / 20), Math.ceil(walletCount / MAX_PER_CALL), byFlovatar, 0);
}

/** Flobits waiting in Flovatars listed for sale (not claimable until the listing is cancelled or the Flovatar sold). */
export function listedSummary(claimables) {
    const c = claimables || {};
    const ids = c.listedFlovatarsWithComponents || [];
    const counts = c.listedFlovatarComponentCounts || [];
    return {flovatars: ids.length, flobits: counts.reduce((s, v) => s + toInt(v), 0), ids: ids.map(String)};
}

export function totalFlobits(entries) {
    return entries.reduce((s, e) => s + toInt(e.count), 0);
}
