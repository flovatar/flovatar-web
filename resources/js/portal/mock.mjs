/**
 * The Portal: mock of the portal service API (?mock=1), in the browser. Answers follow docs/PORTAL.md (PORTAL-SPEC §3)
 * field for field, so the page code is the same in demo and real mode. Nothing is sent to any chain: the SOL payment
 * and the Flow transaction are made-up ids and the crossing advances with the clock (so a reload resumes it). Jobs live
 * in localStorage.
 */
import {b58encode, kindOf, syntheticFlobitId, SOL_TX_MARGIN} from './core.mjs';

// Shape of the portal's lock transaction (v1.1, Flow mainnet addresses), shown in the demo only. The real page always
// uses the code the service publishes in /portal-api/config.
export const MOCK_TX_CODE = `import NonFungibleToken from 0x1d7e57aa55817448
import Flovatar from 0x921ea449dffec68a
import FlovatarComponent from 0x921ea449dffec68a

// Flovatar Portal: ONE-WAY crossing Flow -> Solana.
// Moves the listed Flovatars (equipped Flobits travel inside them) and loose Flobits from the signer into the locked
// account 0x0e9a3299e5ab890d (every key revoked: nobody can ever withdraw). No FLOW fee: the Solana costs are paid in
// SOL with a deposit to the portal relayer BEFORE this transaction; \`jobId\` (32 lowercase hex chars) names that
// prepaid job. The signed \`solanaAddress\` argument is where the portal mints the items on Solana.
transaction(flovatarIds: [UInt64], flobitIds: [UInt64], solanaAddress: String, jobId: String) {
    let flovatars: auth(NonFungibleToken.Withdraw) &Flovatar.Collection?
    let flobits: auth(NonFungibleToken.Withdraw) &FlovatarComponent.Collection?
    let lockFlovatars: &Flovatar.Collection
    let lockFlobits: &FlovatarComponent.Collection

    prepare(signer: auth(BorrowValue) &Account) {
        // Solana address: base58 of exactly 32 bytes (checked here so a typo can never lock items)
        let b58 = solanaAddress.utf8
        assert(b58.length >= 32 && b58.length <= 44, message: "invalid Solana address")
        var value: UInt256 = 0
        var zeros = 0
        var leading = true
        for c in b58 {
            var d: UInt8 = 255
            if c >= 49 && c <= 57 { d = c - 49 }             // 1-9
            else if c >= 65 && c <= 72 { d = c - 56 }        // A-H
            else if c >= 74 && c <= 78 { d = c - 57 }        // J-N
            else if c >= 80 && c <= 90 { d = c - 58 }        // P-Z
            else if c >= 97 && c <= 107 { d = c - 64 }       // a-k
            else if c >= 109 && c <= 122 { d = c - 65 }      // m-z
            assert(d < 58, message: "invalid Solana address")
            if leading && d == 0 { zeros = zeros + 1 } else { leading = false }
            assert(value <= (UInt256.max - UInt256(d)) / 58, message: "invalid Solana address")
            value = value * 58 + UInt256(d)
        }
        var size = 0
        while value > 0 {
            value = value >> 8
            size = size + 1
        }
        assert(zeros + size == 32, message: "invalid Solana address")

        for h in jobId.utf8 {
            assert((h >= 48 && h <= 57) || (h >= 97 && h <= 102), message: "invalid job id")
        }

        self.flovatars = flovatarIds.length > 0
            ? signer.storage.borrow<auth(NonFungibleToken.Withdraw) &Flovatar.Collection>(from: Flovatar.CollectionStoragePath)
            : nil
        self.flobits = flobitIds.length > 0
            ? signer.storage.borrow<auth(NonFungibleToken.Withdraw) &FlovatarComponent.Collection>(from: FlovatarComponent.CollectionStoragePath)
            : nil
        let lock = getAccount(0x0e9a3299e5ab890d)
        self.lockFlovatars = lock.capabilities.borrow<&Flovatar.Collection>(Flovatar.CollectionPublicPath)
            ?? panic("portal Flovatar receiver missing")
        self.lockFlobits = lock.capabilities.borrow<&FlovatarComponent.Collection>(FlovatarComponent.CollectionPublicPath)
            ?? panic("portal Flobit receiver missing")
    }

    pre {
        flovatarIds.length + flobitIds.length > 0: "nothing to migrate"
        flovatarIds.length + flobitIds.length <= 20: "at most 20 items per crossing"
        jobId.length == 32: "invalid job id"
        flovatarIds.length == 0 || self.flovatars != nil: "no Flovatar collection"
        flobitIds.length == 0 || self.flobits != nil: "no Flobit collection"
    }

    execute {
        for id in flovatarIds {
            self.lockFlovatars.deposit(token: <-self.flovatars!.withdraw(withdrawID: id))
        }
        for id in flobitIds {
            self.lockFlobits.deposit(token: <-self.flobits!.withdraw(withdrawID: id))
        }
    }
}
`;

export const MOCK_CONFIG = {
    flow: {
        network: 'mainnet',
        accessNode: 'https://rest-mainnet.onflow.org',
        discovery: 'https://fcl-discovery.onflow.org/authn',
        lockAccount: '0x0e9a3299e5ab890d',
        contracts: {Flovatar: '0x921ea449dffec68a', FlovatarComponent: '0x921ea449dffec68a'},
        txCode: MOCK_TX_CODE,
        txCodeSha256: '(demo)',
        maxItems: 20,
        // portal v2: migrate_v2.cdc into the locked account (the demo shows the v1 code body; never sent)
        lockAccountV2: '0x0e9a3299e5ab890d',
        txCodeV2: MOCK_TX_CODE,
        txCodeV2Sha256: '(demo)',
    },
    // TerraKit vouchers of Flow mainnet: Island templates 592–594, FUB 589–591
    kinds: {mintable: [1, 2, 3, 4, 5, 6, 7, 8], level: 'v3', vouchers: {island: ['592', '593', '594'], fub: ['589', '590', '591']}, sponsored: [7, 8], maxDust: '1000000.00000000', dustDecimals: 8},
    solana: {
        cluster: 'devnet',
        program: 'Demo111111111111111111111111111111111111111',
        collections: {flovatar: 'Demo111111111111111111111111111111111111112', flobit: 'Demo111111111111111111111111111111111111113'},
        explorer: 'https://explorer.solana.com',
        relayer: '',
        rpcProxy: true,
        send: true,
        faucet: {address: 'Demo111111111111111111111111111111111111114', maxLamports: 100000000, perAddressPerDay: 3},
    },
    payment: {txMarginLamports: 15000, refundFeeLamports: 5000, expiryHours: 24},
};

/** /config of the devnet rehearsal (proof of ownership on Flow mainnet, no Flow transaction). */
export const MOCK_REHEARSAL_CONFIG = {
    ...MOCK_CONFIG,
    flow: {
        network: 'rehearsal',
        accessNode: 'https://rest-mainnet.onflow.org',
        discovery: 'https://fcl-discovery.onflow.org/authn',
        contracts: {Flovatar: '0x921ea449dffec68a'},
        maxItems: 20,
        proof: {appIdentifier: 'https://solana.flovatar.com', nonceTtlSec: 600, proofTtlSec: 1800, fclCrypto: '0xb4b82a1c9d21d284',
            include: ['0x33f75ff0b830dcec', '0xead892083b3e2c6c'], exclude: ['0x55ad22f01ef568a1']},
    },
    rehearsal: {epoch: 1, dustBlock: 0, faucetCapLamportsPerFlowAddress: 100000000},
};

// cost model of the demo (lamports): per created item + a flat margin; ~12% comes back as the refund
const COST_ITEM = 4600000;
const COST_FLAT = 150000;

// timeline of a mock crossing after the lock (ms, before `speed`)
const T_SEAL = 2600;
const T_VERIFY = 2600;
const T_ITEM = 1900;
const T_REFUND = 1800;

/** Deterministic pseudo-random bytes from a seed string (mock addresses / signatures stay the same after a reload). */
function seededBytes(seed, n) {
    let h = 2166136261;
    for (let i = 0; i < seed.length; i++) { h ^= seed.charCodeAt(i); h = Math.imul(h, 16777619) >>> 0; }
    const out = new Uint8Array(n);
    for (let i = 0; i < n; i++) {
        h ^= h << 13; h >>>= 0; h ^= h >>> 17; h ^= h << 5; h >>>= 0;
        out[i] = h & 0xff;
    }
    return out;
}
const hex = (bytes) => Array.from(bytes).map((b) => b.toString(16).padStart(2, '0')).join('');

// made-up but well-formed Solana addresses (32 bytes)
export const MOCK_RELAYER = b58encode(seededBytes('demo:relayer', 32));
export const DEMO_SOLANA_ADDRESS = b58encode(seededBytes('demo:traveller', 32));
// the demo Solana account (email sign-up): like a real new account, it starts with 0 SOL
export const DEMO_FACE_ADDRESS = b58encode(seededBytes('demo:face', 32));

export function mockTxId(seed) { return hex(seededBytes('tx:' + seed, 32)); }
export function mockSignature(seed) { return b58encode(seededBytes('sig:' + seed, 64)); }

/** Service order: Flovatars first, then their equipped Flobits, then loose Flobits. */
export function mockItems(plan) {
    const items = [];
    plan.flovatars.forEach((f) => items.push({kind: 1, flowId: f.id, name: f.name, image: f.image}));
    plan.flovatars.forEach((f) => f.equipped.forEach((e) => items.push({
        kind: 2, flowId: syntheticFlobitId(f.id, e.index), name: e.slot + ' of ' + f.name, image: e.image, equippedIn: f.id,
    })));
    plan.flobits.forEach((b) => items.push({kind: b.voucher === 'island' ? 7 : (b.voucher === 'fub' ? 8 : 2), flowId: b.id, name: b.name, image: b.image}));
    (plan.flobots || []).forEach((b) => items.push({kind: 3, flowId: b.id, name: b.name, image: ''}));
    (plan.collectibles || []).forEach((b) => items.push({kind: 4, flowId: b.id, name: b.name, image: ''}));
    (plan.packs || []).forEach((b) => items.push({kind: 5, flowId: b.id, name: b.name, image: ''}));
    if (plan.dust) { items.push({kind: 6, flowId: 'dust', name: plan.dust.replace(/\.?0+$/, '') + ' ĐUST', image: ''}); }
    return items;
}

/**
 * @param opts.storage  localStorage-like (getItem/setItem); null = memory only
 * @param opts.now      () => ms
 * @param opts.speed    > 1 = faster crossing (QA)
 * @param opts.fail     true = the last item of every crossing fails (demo of the failure state)
 * @param opts.broke    true = the demo Solana wallet holds almost no SOL (demo of "Not enough SOL")
 * @param opts.unpaid   true = the first deposit never arrives, so the crossing ends in awaiting_payment (demo of "Pay to complete")
 * @param opts.nofaucet true = the test-SOL faucet is empty (demo of the faucet refusal)
 * @param opts.latency  ms every call waits (0 in tests)
 */
export function createMockApi(opts = {}) {
    const KEY = 'flovatar.portal.mock.jobs.v2';
    const storage = opts.storage || null;
    const now = opts.now || (() => Date.now());
    const speed = Math.max(0.1, Number(opts.speed) || 1);
    const latency = opts.latency === undefined ? 180 : opts.latency;
    let memory = {};
    let serial = 0;

    const load = () => {
        if (!storage) { return memory; }
        try { return JSON.parse(storage.getItem(KEY) || '{}') || {}; } catch (e) { return {}; }
    };
    const save = (jobs) => {
        memory = jobs;
        if (storage) { try { storage.setItem(KEY, JSON.stringify(jobs)); } catch (e) { /* private mode: memory only */ } }
    };
    const wait = (value) => (latency ? new Promise((resolve) => setTimeout(() => resolve(value), latency)) : Promise.resolve(value));
    const fail = (message, status) => wait(null).then(() => { const e = new Error(message); e.status = status; throw e; });
    const clone = (v) => JSON.parse(JSON.stringify(v));
    const find = (jobs, id) => jobs[id] || Object.values(jobs).find((rec) => rec.txId === id) || null;

    // SOL of the demo Solana account (starts empty, filled by the faucet, spent by deposits); the demo wallet is rich
    const SOL_KEY = 'flovatar.portal.mock.sol.v1';
    let solMemory = {};
    const loadSol = () => {
        if (!storage) { return solMemory; }
        try { return JSON.parse(storage.getItem(SOL_KEY) || '{}') || {}; } catch (e) { return {}; }
    };
    const saveSol = (sol) => {
        solMemory = sol;
        if (storage) { try { storage.setItem(SOL_KEY, JSON.stringify(sol)); } catch (e) { /* memory only */ } }
    };
    const balanceOf = (address) => {
        const sol = loadSol();
        if (sol[address] !== undefined) { return sol[address]; }
        if (address === DEMO_FACE_ADDRESS) { return 0; }
        return opts.broke ? 1200000 : 2500000000;
    };

    function view(rec) {
        const items = rec.items.map((it) => ({...it, status: 'queued'}));
        const out = {
            job: rec.job, state: 'quoted', created: new Date(rec.created).toISOString(), updated: new Date(now()).toISOString(),
            sender: rec.sender, solanaAddress: rec.solanaAddress, lamports: rec.lamports, items,
        };
        const payable = {relayer: MOCK_RELAYER, reference: rec.reference, lamports: rec.lamports};
        const funded = !!rec.deposited || !!rec.sponsored;
        if (funded) { out.deposited = rec.deposited; out.depositSig = rec.depositSig; out.state = 'funded'; if (rec.sponsored) { out.sponsored = true; } }
        if (!rec.lockedAt) {
            if (!funded) { out.pay = payable; }
            return out;
        }
        out.txId = rec.txId;
        const t = (now() - rec.lockedAt) * speed;
        // the service sees the Flow transaction once it is sealed and verified; until then the job stays as it was
        if (t < T_SEAL + T_VERIFY) { return out; }
        if (!funded) {
            // locked on Flow, never paid: the holder can pay to complete
            out.state = 'awaiting_payment'; out.pay = payable;
            return out;
        }
        // minting starts when both the lock and the deposit are in
        const mt = (now() - Math.max(rec.lockedAt + (T_SEAL + T_VERIFY) / speed, rec.fundedAt || 0)) * speed;
        out.state = 'minting';
        let failed = false;
        items.forEach((it, i) => {
            const start = i * T_ITEM;
            const willFail = rec.fail && i === items.length - 1;
            if (mt >= start + T_ITEM) {
                if (willFail) {
                    it.status = 'failed'; it.error = 'Demo: this item could not be created after 3 tries.'; failed = true;
                } else {
                    it.status = 'done';
                    it.asset = b58encode(seededBytes('asset:' + rec.job + ':' + kindOf(it.kind) + ':' + it.flowId, 32));
                    it.sig = mockSignature(rec.job + ':' + it.flowId);
                    it.cost = Math.round(COST_ITEM * 0.88);
                }
            } else if (mt >= start) {
                it.status = 'minting';
            }
        });
        const end = items.length * T_ITEM;
        if (mt >= end) {
            if (failed) {
                out.state = 'needs_review'; out.review = 'Demo: one item could not be created.';
            } else {
                out.spent = Math.round(rec.lamports * 0.88);
                out.refund = rec.sponsored ? 0 : rec.deposited - out.spent - MOCK_CONFIG.payment.refundFeeLamports;
                if (mt >= end + T_REFUND) { out.state = 'done'; out.refundSig = mockSignature('refund:' + rec.job); } else { out.state = 'refunding'; }
            }
        }
        return out;
    }

    return {
        isMock: true,

        /** The demo "wallet": pretends the payer sent the deposit and returns its signature. Not part of the service API. */
        deposit(jobId, payer) {
            const jobs = load();
            if (jobs[jobId]) {
                jobs[jobId].payer = payer; save(jobs);
                const sol = loadSol();
                if (sol[payer] !== undefined) { sol[payer] = Math.max(0, sol[payer] - jobs[jobId].lamports - 5000); saveSol(sol); }
            }
            return mockSignature('deposit:' + jobId);
        },

        /** The page tells the mock which job the (never sent) Flow transaction carried. Not part of the service API. */
        register(txId, jobId) {
            const jobs = load();
            if (jobs[jobId]) { jobs[jobId].txId = txId; save(jobs); }
            return txId;
        },

        config() {
            const cfg = clone(opts.rehearsal ? MOCK_REHEARSAL_CONFIG : MOCK_CONFIG);
            cfg.solana.relayer = MOCK_RELAYER;
            return wait(cfg);
        },

        quote({flowAddress, solanaAddress, flovatarIds, flobitIds, plan}) {
            if (!flovatarIds.length && !flobitIds.length && !(plan && (plan.count || plan.dust))) { return fail('bad_item_count', 400); }
            const jobs = load();
            const id = hex(seededBytes('job:' + flowAddress + ':' + now() + ':' + (serial++), 16));
            // `plan` (names and images) is a demo extra: the real service reads the items from Flow
            const items = plan ? mockItems(plan) : [
                ...flovatarIds.map((f) => ({kind: 1, flowId: String(f), name: 'Flovatar #' + f, image: ''})),
                ...flobitIds.map((b) => ({kind: 2, flowId: String(b), name: 'Flobit #' + b, image: ''})),
            ];
            const rec = {
                job: id, created: now(), sender: flowAddress, solanaAddress, items, fail: !!opts.fail,
                reference: b58encode(seededBytes('ref:' + id, 32)), lamports: 0,
            };
            // TerraKit vouchers (7/8) are sponsored by the project; everything else is paid by the holder
            const paidItems = items.filter((it) => it.kind !== 7 && it.kind !== 8).length;
            rec.lamports = paidItems ? COST_FLAT + COST_ITEM * paidItems : 0;
            if (!rec.lamports) { rec.deposited = 0; rec.sponsored = true; rec.fundedAt = now(); }
            jobs[id] = rec;
            save(jobs);
            return wait({job: id, reference: rec.reference, relayer: MOCK_RELAYER, lamports: rec.lamports, sponsored: !rec.lamports, items: items.length});
        },

        /** Read-only JSON-RPC proxy: the two calls the page makes. */
        rpc({method, params}) {
            if (method === 'getBalance') { return wait({jsonrpc: '2.0', id: 1, result: {context: {slot: 1}, value: balanceOf(String((params && params[0]) || ''))}}); }
            if (method === 'getLatestBlockhash') { return wait({jsonrpc: '2.0', id: 1, result: {context: {slot: 1}, value: {blockhash: b58encode(seededBytes('bh:' + now(), 32)), lastValidBlockHeight: 1000}}}); }
            return wait({jsonrpc: '2.0', id: 1, error: {code: -32601, message: 'method not allowed'}});
        },

        /** Devnet test SOL: brings the account up to what the job needs (the real service: once per address per 24 h). */
        faucet({address, job}) {
            if (opts.nofaucet) { return fail('faucet_empty', 503); }
            const rec = find(load(), job);
            if (!rec) { return fail('unknown job', 404); }
            const have = balanceOf(address);
            const give = Math.max(0, rec.lamports + SOL_TX_MARGIN - have);
            const sol = loadSol();
            sol[address] = have + give;
            saveSol(sol);
            return wait({ok: true, lamports: give, via: give ? 'faucet' : 'none', signature: give ? mockSignature('faucet:' + job) : undefined, balance: have, short: 0});
        },

        /** The real service broadcasts a signed deposit here; the demo never signs anything. */
        send() { return fail('send_failed', 503); },

        fund({job, signature}) {
            const jobs = load();
            const rec = find(jobs, job);
            if (!rec) { return fail('unknown job', 404); }
            if (!signature) { return fail('missing signature', 400); }
            // ?unpaid=1: the first deposit "never arrives", so the crossing ends in awaiting_payment (Pay to complete)
            const bounce = opts.unpaid && !rec.lockedAt;
            if (!rec.deposited && !bounce) {
                rec.deposited = rec.lamports; rec.depositSig = signature; rec.depositor = rec.payer || rec.solanaAddress; rec.fundedAt = now();
                save(jobs);
            }
            return wait({ok: true, state: bounce ? 'funded' : view(rec).state});
        },

        // ---- rehearsal (opts.rehearsal): account-proof nonce, proof token, claim instead of the lock transaction

        proofNonce() {
            return wait({nonce: hex(seededBytes('nonce:' + now() + ':' + (serial++), 32)), appIdentifier: 'https://solana.flovatar.com', expiresAt: now() + 600000});
        },

        proof(data) {
            const address = String((data && data.address) || '').toLowerCase();
            if (!/^0x[0-9a-f]{16}$/.test(address) || !data.signatures || !data.signatures.length) { return fail('bad_proof', 400); }
            return wait({proof: hex(seededBytes('proof:' + address + ':' + now(), 16)), flowAddress: address, expiresAt: now() + 1800000, allowed: true});
        },

        claim({job, proof}) {
            if (!proof) { return fail('proof_required', 400); }
            const jobs = load();
            const rec = find(jobs, job);
            if (!rec) { return fail('unknown_job', 400); }
            if (!rec.lockedAt) { rec.lockedAt = now(); rec.txId = mockTxId(rec.job); save(jobs); }
            return wait({job: rec.job, txId: rec.txId, state: view(rec).state});
        },

        lock({txId}) {
            const jobs = load();
            const rec = find(jobs, txId);
            if (!rec) { return fail('unknown transaction', 404); }
            if (!rec.lockedAt) { rec.lockedAt = now(); save(jobs); }
            return wait({job: rec.job, txId: rec.txId, state: view(rec).state});
        },

        job(id) {
            const rec = find(load(), id);
            if (!rec) { return fail('unknown crossing', 404); }
            return wait(view(rec));
        },

        history({flow, solana} = {}) {
            const rows = Object.values(load())
                .filter((rec) => rec.lockedAt || rec.deposited)
                .filter((rec) => (flow && String(rec.sender).toLowerCase() === String(flow).toLowerCase()) || (solana && (rec.solanaAddress === solana || rec.depositor === solana)))
                .sort((a, b) => b.created - a.created)
                .map((rec) => ({job: rec.job, txId: rec.txId || '', state: view(rec).state, created: new Date(rec.created).toISOString(), count: rec.items.length}));
            return wait(rows);
        },
    };
}

/** Demo wallet of the mock mode: the items shown when the Flow account cannot be read (offline demo, and the rehearsal demo). */
export const DEMO_FLOW_ADDRESS = '0x27407eda8e2bb47c';
export const DEMO_FLOVATARS = [
    {id: '1', name: '', metadata: {rareCount: '0', epicCount: '0', legendaryCount: '0'}, accessoryId: null, hatId: null, eyeglassesId: null, backgroundId: null},
];
/** Demo answer of GET /holdings/:flow (portal v2 kinds). */
export const DEMO_HOLDINGS = {
    counts: {flobots: 2, collectibles: 1, packs: 2},
    flobots: [{id: '1', series: '2', rarity: 'common', mint: '1', background: null}, {id: '2', series: '2', rarity: 'rare', mint: '2', background: '72094'}],
    collectibles: [{id: '1', series: '1', mint: '1', name: 'Psyche Likee'}],
    packs: [{id: '16355', name: 'TerraKit Pack', items: 3}, {id: '16356', name: 'Genesis Standard Pack', items: 4}],
    dust: '1000.00000000',
};
export const DEMO_FLOBITS = [
    {id: '72103', templateId: '592', name: 'Asteroid land', category: 'terrakit', rarity: 'common'},
    {id: '72104', templateId: '589', name: 'FUB', category: 'terrakit', rarity: 'common'},
    {id: '18', templateId: '4', name: 'Spark', category: 'spark', rarity: 'common'},
    {id: '8', templateId: '8', name: 'Accessory', category: 'accessory', rarity: 'rare'},
    {id: '6', templateId: '6', name: 'Hat', category: 'hat', rarity: 'epic'},
];

/**
 * Demo stand-in for the Privy provider (resources/portal-privy): same methods, no network, nothing real. Any email and
 * any 6-digit code work ("000000" = wrong code, an email containing "fail" = the code cannot be sent). The session is
 * kept in localStorage like Privy keeps its own, so a reload stays signed in.
 */
export function createMockPrivy(opts = {}) {
    const KEY = 'flovatar.portal.demo.face.v1';
    const storage = opts.storage || null;
    const speed = Math.max(0.1, Number(opts.speed) || 1);
    const pause = opts.latency === 0 ? () => Promise.resolve() : (ms) => new Promise((resolve) => setTimeout(resolve, ms / speed));
    let memory = null;
    let pending = '';
    const read = () => {
        if (!storage) { return memory; }
        try { return JSON.parse(storage.getItem(KEY) || 'null'); } catch (e) { return null; }
    };
    const write = (s) => {
        memory = s;
        if (storage) { try { storage.setItem(KEY, JSON.stringify(s)); } catch (e) { /* memory only */ } }
    };
    const pub = (s) => (s && s.signedIn ? {userId: 'demo', email: s.email, address: s.address || null, passkeys: s.passkeys || 0} : null);
    return {
        id: 'privy',
        isMock: true,
        loginMethods: ['email'],
        oauthPending: () => false,
        async init() { await pause(200); return true; },
        async restore() { await pause(150); return pub(read()); },
        async sendCode(email) {
            await pause(600);
            if (/fail/i.test(email)) { throw new Error('too_many_requests'); }
            pending = String(email);
        },
        async verifyCode(code) {
            await pause(600);
            if (!pending) { throw new Error('no code was sent'); }
            if (String(code) === '000000') { const err = new Error('Invalid email and code combination'); err.privyErrorCode = 'invalid_credentials'; throw err; }
            const known = read();
            const s = known && known.email === pending ? known : {email: pending, passkeys: 0, address: null};
            s.signedIn = true;
            write(s);
            return pub(s);
        },
        /** Optional "Add Face ID" (opts.passkeyFails: the prompt is cancelled, as when the holder closes it). */
        async savePasskey() {
            await pause(900);
            if (opts.passkeyFails) { const err = new Error('The operation either timed out or was not allowed.'); err.name = 'NotAllowedError'; throw err; }
            const s = read();
            if (!s || !s.signedIn) { throw new Error('not signed in'); }
            s.passkeys = (s.passkeys || 0) + 1;
            write(s);
            return pub(s);
        },
        async signInWithPasskey() {
            await pause(900);
            const s = read() || {email: 'you@example.com', passkeys: 1, address: null};
            s.passkeys = Math.max(1, s.passkeys || 0);
            s.signedIn = true;
            write(s);
            return pub(s);
        },
        async ensureWallet() {
            await pause(700);
            const s = read();
            if (!s || !s.signedIn) { throw new Error('not signed in'); }
            s.address = DEMO_FACE_ADDRESS;
            write(s);
            return s.address;
        },
        session: () => pub(read()),
        async signTransaction() { throw new Error('the demo never signs'); },
        async exportKey() { await pause(200); return {opened: false, demo: true}; },
        async fundWallet() { await pause(200); return {opened: false, demo: true}; },
        async logout() {
            const s = read();
            if (s) { s.signedIn = false; write(s); }
        },
    };
}
