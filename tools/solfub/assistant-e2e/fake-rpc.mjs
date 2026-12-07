// HERMETIC fake Solana devnet JSON-RPC for the assistant panel tests (docs/SOLFUB-ASSISTANT.md). Answers the devnet
// genesis hash ON PURPOSE (so the page's devnet guards run) and must only ever listen on 127.0.0.1. It serves the
// FubConfig PDA and one Token-2022 ĐUST account per funded owner, checks the real Ed25519 signature of sent txs, plays
// refill_tank (burns from the owner's account) and walks each signature processed -> confirmed -> finalized.
import crypto from 'node:crypto';
import {PublicKey, VersionedTransaction} from '@solana/web3.js';
import * as C from '../../../resources/js/solfub/client.mjs';
import {DEVNET, REFILL_TANK_DISCRIMINATOR} from '../../../resources/js/solfub/assistant/core.mjs';
import {ed25519Verify} from './fake-desiglicious.mjs';

export function encodeFubConfig({dustMint = DEVNET.mint, paused = 0, tankMin = 10000000000n, tankMax = 1000000000000000n} = {}) {
    const k = (s) => new PublicKey(s).toBuffer();
    const q = (v) => { const b = Buffer.alloc(8); b.writeBigUInt64LE(BigInt(v)); return b; };
    const zero = Buffer.alloc(32);
    const uri = Buffer.from('https://example.invalid/fub/');
    const len = Buffer.alloc(4); len.writeUInt32LE(uri.length);
    return Buffer.concat([C.accountDisc('FubConfig'), Buffer.from([1, 0, 0, paused, 8]), zero, zero, k(dustMint), zero, q(1), q(2), q(3), zero, Buffer.alloc(8),
        Buffer.from([0, 0, 0, 0, 0, 0]), zero, zero, zero, zero, q(tankMin), q(tankMax), q(0), len, uri]);
}

function tokenAccount(owner, amount) {
    const d = Buffer.alloc(170);
    new PublicKey(DEVNET.mint).toBuffer().copy(d, 0);
    new PublicKey(owner).toBuffer().copy(d, 32);
    d.writeBigUInt64LE(BigInt(amount), 64);
    return d;
}

export function createFakeChain({config = {}} = {}) {
    const accounts = new Map(); // address -> {owner, data, lamports}
    const txs = new Map();      // signature -> {wire, status, polls}
    const calls = [];
    let slot = 1000;
    accounts.set(C.configPda(DEVNET.program).toBase58(), {owner: DEVNET.program, data: encodeFubConfig(config), lamports: 5e6});

    const fund = (owner, baseUnits) => { accounts.set(C.ata(owner, DEVNET.mint).toBase58(), {owner: DEVNET.tokenProgram, data: tokenAccount(owner, baseUnits), lamports: 2e6}); };
    const balanceOf = (owner) => { const a = accounts.get(C.ata(owner, DEVNET.mint).toBase58()); return a ? a.data.readBigUInt64LE(64) : null; };
    const ctx = () => ({slot: ++slot});
    const info = (a) => (a ? {data: [a.data.toString('base64'), 'base64'], executable: false, lamports: a.lamports, owner: a.owner, rentEpoch: 0, space: a.data.length} : null);

    function refillOf(vt) {
        const keys = vt.message.staticAccountKeys.map((x) => x.toBase58());
        for (const ix of vt.message.compiledInstructions) {
            if (keys[ix.programIdIndex] !== DEVNET.program) { continue; }
            const d = Buffer.from(ix.data);
            if (!d.subarray(0, 8).equals(Buffer.from(REFILL_TANK_DISCRIMINATOR))) { continue; }
            const a = ix.accountKeyIndexes.map((i) => keys[i]);
            return {owner: a[0], config: a[1], mint: a[2], tokenAccount: a[3], tokenProgram: a[4], amount: d.readBigUInt64LE(8)};
        }
        return null;
    }
    function run(vt, apply) {
        const r = refillOf(vt);
        if (!r) { return {err: {InstructionError: [0, 'InvalidInstructionData']}, logs: ['no refill_tank']}; }
        const acct = accounts.get(r.tokenAccount);
        if (r.config !== C.configPda(DEVNET.program).toBase58() || r.mint !== DEVNET.mint || r.tokenProgram !== DEVNET.tokenProgram || !acct || acct.owner !== DEVNET.tokenProgram) {
            return {err: {InstructionError: [0, {Custom: 3012}]}, logs: ['bad accounts']};
        }
        const have = acct.data.readBigUInt64LE(64);
        if (have < r.amount) { return {err: {InstructionError: [0, {Custom: 1}]}, logs: ['Program log: insufficient funds']}; }
        if (apply) { acct.data.writeBigUInt64LE(have - r.amount, 64); }
        return {err: null, logs: ['Program ' + DEVNET.program + ' invoke [1]', 'Program log: Instruction: RefillTank', 'Program ' + DEVNET.program + ' success']};
    }

    async function handle(method, params = []) {
        calls.push(method);
        switch (method) {
        case 'getGenesisHash': return DEVNET.genesis;
        case 'getSlot': return slot;
        case 'getBlockHeight': return slot; // (block height = slot here: lastValidBlockHeight = slot + 150)
        case 'isBlockhashValid': return {context: ctx(), value: true};
        case 'getLatestBlockhash': return {context: ctx(), value: {blockhash: new PublicKey(crypto.randomBytes(32)).toBase58(), lastValidBlockHeight: slot + 150}};
        case 'getAccountInfo': return {context: ctx(), value: info(accounts.get(params[0]))};
        case 'getBalance': return {context: ctx(), value: 1e9};
        case 'simulateTransaction': {
            const vt = VersionedTransaction.deserialize(Buffer.from(params[0], 'base64'));
            const r = run(vt, false);
            return {context: ctx(), value: {err: r.err, logs: r.logs, accounts: null, unitsConsumed: 9000, returnData: null}};
        }
        case 'sendTransaction': {
            const wire = Buffer.from(params[0], 'base64');
            const vt = VersionedTransaction.deserialize(wire);
            const msg = vt.message.serialize();
            const signer = vt.message.staticAccountKeys[0].toBase58();
            if (!ed25519Verify(signer, msg, vt.signatures[0])) { throw Object.assign(new Error('Transaction signature verification failure'), {code: -32003}); }
            const sig = bs58(vt.signatures[0]);
            if (txs.has(sig)) { return sig; }
            const r = run(vt, true);
            if (r.err) { throw Object.assign(new Error('Transaction simulation failed: ' + JSON.stringify(r.err)), {code: -32002}); }
            txs.set(sig, {wire, status: 'processed', polls: 0});
            return sig;
        }
        case 'getSignatureStatuses': {
            return {context: ctx(), value: params[0].map((s) => {
                const t = txs.get(s);
                if (!t) { return null; }
                t.polls++;
                t.status = t.polls >= 3 ? 'finalized' : t.polls >= 1 ? 'confirmed' : 'processed';
                return {slot, confirmations: t.status === 'finalized' ? null : 1, err: null, status: {Ok: null}, confirmationStatus: t.status};
            })};
        }
        default: throw Object.assign(new Error('fake rpc: method not supported: ' + method), {code: -32601});
        }
    }

    /** a fetch() that answers JSON-RPC (for web3.js Connection({fetch})) */
    const fetchImpl = async (url, init) => {
        const req = JSON.parse(init.body);
        const one = async (r) => { try { return {jsonrpc: '2.0', id: r.id, result: await handle(r.method, r.params)}; } catch (e) { return {jsonrpc: '2.0', id: r.id, error: {code: e.code || -32000, message: e.message}}; } };
        const out = Array.isArray(req) ? await Promise.all(req.map(one)) : await one(req);
        return new Response(JSON.stringify(out), {status: 200, headers: {'Content-Type': 'application/json'}});
    };

    return {handle, fetch: fetchImpl, fund, balanceOf, txs, calls, accounts};
}

const ALPHABET = '123456789ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz';
function bs58(bytes) {
    const digits = [];
    for (const byte of bytes) {
        let carry = byte;
        for (let i = 0; i < digits.length; i++) { carry += digits[i] << 8; digits[i] = carry % 58; carry = (carry / 58) | 0; }
        while (carry) { digits.push(carry % 58); carry = (carry / 58) | 0; }
    }
    let out = '';
    for (const b of bytes) { if (b !== 0) { break; } out += '1'; }
    for (let i = digits.length - 1; i >= 0; i--) { out += ALPHABET[digits[i]]; }
    return out;
}
