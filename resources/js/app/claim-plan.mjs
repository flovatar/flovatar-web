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
    dustCall: 300,         // withdrawFlovatarDust call (Flovatar page claim only)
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

/*
 * FLOW for fees and storage (Flow docs "Fees" + FlowStorageFees/FlowFees core contracts; parameters read on mainnet and
 * testnet 2026-11-30, identical): fee = surge x (0.0001 inclusion + 0.00004 per computation unit). Before a transaction
 * is committed, every touched account must stay within its storage capacity = FLOW balance x 100,000,000 bytes (0 below
 * 0.001 FLOW), and for the PAYER the balance counts minus the MAXIMUM fee of the transaction, i.e. the fee as if it used
 * its whole compute limit. A limit of 9,999 holds back 0.40006 FLOW, so a wallet with less fails with "storage limit
 * check failed ... capacity (0 bytes)" even when the claim itself needs ~400 computation (fee ~0.016).
 * Mainnet fork (bisected to 0.0002 FLOW, a holder with 2.83 MB of storage = 0.0283 FLOW reserve): 1 / 5 / 15 Flovatars
 * need 0.4285 / 0.4285 / 0.4287 FLOW at limit 9,999, and 0.0686 / 0.1426 / 0.3351 FLOW at the adaptive limits
 * 1,000 / 2,850 / 7,650 = exactly maxFee(limit) + storage used / 100,000,000.
 * So each batch gets its own limit (planned cost x 1.5, min 1,000), and when the wallet's FLOW is known the planner
 * shrinks the batches until each one's maximum fee fits (down to one Flovatar per transaction).
 */
export const FLOW_FEES = Object.freeze({
    surge: 1,
    inclusion: 0.0001,        // FLOW per transaction
    perComputation: 0.00004,  // FLOW per computation unit (executionEffortCost 4000 per 1e8 effort)
    bytesPerFlow: 1e8,        // storage capacity per FLOW (100 MB)
    minReserve: 0.001,        // minimum account balance / storage reservation
});
export const LIMIT_RULES = Object.freeze({factor: 1.5, min: 1000, max: 9999});
export const STORAGE_PER_FLOBIT = 700;   // bytes the receiving account grows per claimed Flobit (fork: ~650)
export const COLLECTION_BYTES = 1500;    // a new Flobit collection + its capability
export const FLOW_MARGIN = 0.001;        // safety margin on top of the computed minimum

const fees = (f) => ({...FLOW_FEES, ...(f || {})});
const num = (v) => {
    const n = typeof v === 'number' ? v : parseFloat(v);
    return Number.isFinite(n) ? n : NaN;
};

/** Compute limit of a transaction with a planned cost: cost x 1.5 rounded up, at least 1,000, at most 9,999. */
export function computeLimit(cost, rules) {
    const R = {...LIMIT_RULES, ...(rules || {})};
    const c = Math.max(0, num(cost) || 0);
    return Math.min(R.max, Math.max(R.min, Math.ceil(c * R.factor)));
}

/** Maximum fee (FLOW) the network holds back from the payer for a transaction with this compute limit. */
export function maxFee(limit, f) {
    const F = fees(f);
    return F.surge * (F.inclusion + F.perComputation * Math.max(0, num(limit) || 0));
}

/** Fee (FLOW) actually charged for a transaction that used `computation` units. */
export function txFee(computation, f) {
    return maxFee(computation, f);
}

/** FLOW an account must keep for `bytes` of storage. */
export function storageReserve(bytes, f) {
    const F = fees(f);
    return Math.max(F.minReserve, Math.max(0, num(bytes) || 0) / F.bytesPerFlow);
}

/** Round a FLOW amount UP to 3 decimals (what we ask the user to add). */
export function ceilFlow(v) {
    return Math.ceil(Math.max(0, num(v) || 0) * 1000 - 1e-9) / 1000;
}

/**
 * Wallet FLOW state for the planner: {balance, storageUsed, hasCollection} -> normalised, or null when unknown.
 * (Read with get-flow-storage.script.js; unknown -> the planner behaves as before, only the limits are adaptive.)
 */
export function flowState(s) {
    if (!s) return null;
    const balance = num(s.balance);
    const storageUsed = num(s.storageUsed);
    if (!Number.isFinite(balance) || !Number.isFinite(storageUsed)) return null;
    return {balance, storageUsed, hasCollection: s.hasCollection !== false};
}

/** Storage reserve (FLOW) after claiming `flobits` Flobits into an account with this state. */
export function reserveAfter(flow, flobits, f) {
    const s = flowState(flow);
    if (!s) return NaN;
    return storageReserve(s.storageUsed + (s.hasCollection ? 0 : COLLECTION_BYTES) + STORAGE_PER_FLOBIT * Math.max(0, flobits || 0), f);
}

/** Smallest balance that lets the cheapest claim (one Flovatar, limit 1,000) through. */
export function minFlowToClaim(flow, flobits, f, rules) {
    const R = {...LIMIT_RULES, ...(rules || {})};
    return reserveAfter(flow, flobits, f) + maxFee(R.min, f) + FLOW_MARGIN;
}

/**
 * Split the claim into transactions.
 * input:  {walletCount, entries: [{id, owner, count}]}
 * flow:   optional wallet state of the PAYER {balance, storageUsed, hasCollection}: batches are made small enough that
 *         each one's maximum fee fits the balance left after the storage reserve and the fees of the earlier batches.
 * output: [{claimWallet, ids: [String], owners: [String], flobits, cost, limit, flowNeeded}] in order; every Flobit is
 *         covered once: a Flovatar with more than 50 Flobits appears in ceil(n/50) calls, a wallet Inbox with more than
 *         50 Flobits gets claimWallet in ceil(n/50) transactions. limit = computeLimit(cost); flowNeeded = the balance the
 *         payer needs before that batch (null without flow) if it pays its own fees.
 */
export function planClaimChunks({walletCount = 0, entries = []} = {}, limits = {}, flow = null) {
    const L = {...CLAIM_LIMITS, ...(limits || {})};
    const F = fees(L.fees);
    const R = {...LIMIT_RULES, ...(L.limitRules || {})};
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
    const totalFlobits = calls.reduce((s, c) => s + c.n, 0) + walletLeft;
    const fs = flowState(flow);
    const reserve = fs ? reserveAfter(fs, totalFlobits, F) : 0;
    let spent = 0;  // estimated fees of the batches before the current one (planned cost >= measured computation)
    // largest planned cost whose limit's maximum fee still fits what is left of the balance (never below what the
    // minimum limit allows anyway)
    const flowBudget = () => {
        if (!fs) return Infinity;
        const avail = fs.balance - reserve - FLOW_MARGIN - spent;
        const maxLimit = Math.floor((avail / F.surge - F.inclusion) / F.perComputation);
        return Math.max(Math.floor(R.min / R.factor), Math.floor(Math.min(R.max, maxLimit) / R.factor));
    };
    const chunks = [];
    let cur = null;
    let budget = L.budget;
    const close = () => {
        if (!cur) return;
        cur.limit = computeLimit(cur.cost, R);
        cur.flowNeeded = fs ? reserve + spent + maxFee(cur.limit, F) + FLOW_MARGIN : null;
        spent += txFee(cur.cost, F);
    };
    const open = () => {
        close();
        cur = {claimWallet: false, ids: [], owners: [], flobits: 0, cost: L.base};
        chunks.push(cur);
        budget = Math.min(L.budget, flowBudget());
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
        const fits = cur && cur.ids.length < L.maxFlovatars && (cur.cost + c <= budget || cur.ids.length === 0 && !cur.claimWallet);
        if (!fits) open();
        cur.ids.push(call.id);
        cur.owners.push(call.owner);
        cur.flobits += call.n;
        cur.cost += c;
    }
    close();
    return chunks;
}

/**
 * Can the payer afford the plan with its own FLOW? -> {known, ok, balance, needed, add, batchesAffordable, minNeeded, minAdd}
 * needed/add: to claim everything as planned; minNeeded/minAdd: for the cheapest single claim. Amounts rounded up to
 * 0.001 FLOW. Wallets that pay the fee for the user (sponsored payer) don't need it: this is a hint, never a block.
 */
export function flowCheck(chunks, flow, f, rules) {
    const fs = flowState(flow);
    if (!fs || !chunks || chunks.length === 0) return {known: !!fs, ok: true, add: 0, minAdd: 0, batchesAffordable: chunks ? chunks.length : 0};
    const needed = chunks.reduce((m, c) => Math.max(m, c.flowNeeded || 0), 0);
    let batchesAffordable = 0;
    for (const c of chunks) {
        if ((c.flowNeeded || 0) <= fs.balance) batchesAffordable++; else break;
    }
    const flobits = chunks.reduce((s, c) => s + (c.flobits || 0), 0);
    const minNeeded = minFlowToClaim(fs, flobits, f, rules);
    return {
        known: true,
        ok: needed <= fs.balance,
        balance: fs.balance,
        needed: ceilFlow(needed),
        add: ceilFlow(needed - fs.balance),
        batchesAffordable,
        minNeeded: ceilFlow(minNeeded),
        minAdd: ceilFlow(minNeeded - fs.balance),
    };
}

/**
 * Parse Flow's storage error: "The account with address (0x…) uses N bytes of storage which is over its capacity
 * (M bytes)" -> {account, usedBytes, capacityBytes, shortFlow} (shortFlow = FLOW missing for that transaction), or null.
 */
export function parseStorageError(message, f) {
    const s = '' + (message || '');
    if (!/storage limit check failed|over its capacity|storage capacity/i.test(s)) return null;
    const F = fees(f);
    const m = s.match(/uses\s+(\d+)\s+bytes of storage which is over its capacity\s*\((\d+)\s*bytes\)/i);
    const a = s.match(/address\s*\(?\s*(?:0x)?([0-9a-f]{16})\s*\)?/i);
    const used = m ? parseInt(m[1], 10) : NaN;
    const cap = m ? parseInt(m[2], 10) : NaN;
    return {
        account: a ? '0x' + a[1].toLowerCase() : '',
        usedBytes: used,
        capacityBytes: cap,
        shortFlow: m ? Math.max(0, (used - cap) / F.bytesPerFlow) : NaN,
    };
}

/** FLOW fee charged by a sealed transaction (FlowFees.FeesDeducted events of an FCL transaction status), 0 if unknown. */
export function feeFromEvents(events) {
    return (events || []).reduce((s, e) => {
        if (!e || !/FlowFees\.FeesDeducted$/.test('' + e.type)) return s;
        const a = num(e.data ? e.data.amount : NaN);
        return Number.isFinite(a) ? s + a : s;
    }, 0);
}

/**
 * Who paid a sealed transaction's fee (FCL events): the `from` of the FlowToken.TokensWithdrawn whose amount equals the
 * FlowFees.FeesDeducted amount. '' if unknown. Wallets that sponsor fees (the wallet's own payer account) show up here,
 * so the site only stops at the FLOW-affordable batches when the user's own account pays.
 */
export function feePayer(events) {
    const fee = feeFromEvents(events);
    if (!(fee > 0)) return '';
    const w = (events || []).find((e) => e && /FlowToken\.TokensWithdrawn$/.test('' + e.type) && e.data && Math.abs(num(e.data.amount) - fee) < 1e-9);
    return w && w.data.from ? normAddr(w.data.from) : '';
}

/**
 * FLOW to add after a storage-check failure: the missing capacity of that transaction + the fee it already charged
 * (failed transactions pay their fee too) + the margin, rounded up to 0.001. 0 when the error had no numbers.
 */
export function flowToAdd(storage, feePaid) {
    if (!storage || !Number.isFinite(storage.shortFlow)) return 0;
    return ceilFlow(storage.shortFlow + Math.max(0, num(feePaid) || 0) + FLOW_MARGIN);
}

/**
 * Compute limit of the Flovatar page's claim (claim-flovatar-airdrop: one Flovatar's Inbox Flobits + its ĐUST), from the
 * number of Flobits waiting in that Flovatar's Inbox (max 50 per call).
 */
export function pageClaimLimit(count, limits) {
    const L = {...CLAIM_LIMITS, ...(limits || {})};
    const n = Math.max(1, Math.min(toInt(count), MAX_PER_CALL));
    return computeLimit(L.base + L.flovatarBase + L.perComponent * n + L.dustCall);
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
