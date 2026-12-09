// HERMETIC stand-in for the Desiglicious devnet API (~/work/desiglicious SOLANA-DEVNET.md §2), for the assistant panel
// tests only (docs/SOLFUB-ASSISTANT.md). Same routes and answer shapes; it really checks what matters to the client:
//  - SIWS: server-made nonce + message, one use, Ed25519 signature of the exact bytes, signedMessage byte-equal;
//  - refill: the signature must be FINALIZED on the fake chain (./fake-rpc.mjs) and the tx must hold a top-level
//    refill_tank of the intent's reference/amount signed by the session wallet; idempotent per signature;
//  - conversations: the grant is checked by `verifyGrant(grant)` (the e2e calls the REAL FUB /api/solfub-tools/grant).
// Nothing here is a real Desiglicious, a real chain or a real model. Never deploy it.
import crypto from 'node:crypto';
import {PublicKey, VersionedTransaction} from '@solana/web3.js';
import {DEVNET, siwsMessage, refillTankData} from '../../../resources/js/solfub/assistant/core.mjs';

/** The devnet FUB deployment the fakes play (= the rehearsal instance); OLD_PIN = the first devnet instance (closed). */
export const PIN = Object.freeze({program: 'HbqHtr3PByc2PhFfT4GHpwQZc521RghtwKFCvPS9iaEW', config: '64HiWVTQo1jG4aZHmYda5KhKhFW3ziYQXVq9zKvubZu5',
    mint: '5Q2GN8CkjpZQo2nQJ56LRToSiwbogqhYiCf1ND7ibsiR'});
export const OLD_PIN = Object.freeze({program: '83hJbmm6erKXeBHMLk6XNDLnzFTfUzJW3KUUPkKAEXHz', config: 'AmpEcdeZ3Rm183J431EJykFJq14kTgjdSxQks6mNsuc4',
    mint: 'GoviB1iy2QY5kq9wxw7raKGoAdFc9FHHFsnZaWUpY5C5'});

const ED25519_SPKI = Buffer.from('302a300506032b6570032100', 'hex');
export function ed25519Verify(address, message, signature) {
    try {
        const key = crypto.createPublicKey({key: Buffer.concat([ED25519_SPKI, new PublicKey(address).toBuffer()]), format: 'der', type: 'spki'});
        return crypto.verify(null, Buffer.from(message), key, Buffer.from(signature));
    } catch (e) { return false; }
}

const iso = (ms) => new Date(ms).toISOString().replace(/\.(\d{3})\d*Z$/, '.$1Z');

/**
 * opts = {siwsDomain, siwsUri, chain (fake rpc state, optional), verifyGrant: async (grant) => {ok, address, draftId, expires},
 *         now?, tamper?: {siws?: (fields) => void, intent?: (out) => void, meAddress?: string}}
 */
export function createFakeDesiglicious(opts) {
    const now = opts.now || Date.now;
    const nonces = new Map();
    const tokens = new Map();
    const intents = new Map();
    const credited = new Map();
    const conversations = [];
    const balances = new Map();
    const log = [];
    let seq = 0;
    const tamper = opts.tamper || {};

    const err = (status, message, errors) => [status, errors ? {message, errors} : {message}];
    const userOf = (headers) => {
        const m = /^Bearer (.+)$/.exec(headers.authorization || headers.Authorization || '');
        return m ? tokens.get(m[1]) || null : null;
    };

    async function handle(method, path, headers = {}, body = {}) {
        log.push(method + ' ' + path);
        if (method === 'GET' && path === '/meta') {
            return [200, {name: 'Desiglicious (fake)', login: {chains: ['flow', 'solana'], default: 'flow', solana: {cluster: 'devnet', program: PIN.program, config: PIN.config, mint: PIN.mint,
                tokenProgram: DEVNET.tokenProgram, decimals: 8, siwsDomain: opts.siwsDomain}}, levels: [{key: 'sip', name: 'Sip'}, {key: 'gulp', name: 'Gulp'}], refill: {min: 100, max: 10000000, chips: [500, 2000]}}];
        }
        if (method === 'POST' && path === '/auth/nonce') {
            if (body.chain !== 'solana') { return err(422, 'solana only here'); }
            const nonce = crypto.randomBytes(32).toString('hex');
            const t = now();
            const siws = {domain: opts.siwsDomain, address: body.address, statement: 'Sign in to Desiglicious. This is free and sends no transaction.', uri: opts.siwsUri,
                version: '1', chainId: 'devnet', nonce, issuedAt: iso(t), expirationTime: iso(t + 600000)};
            if (tamper.siws) { tamper.siws(siws); }
            const message = siwsMessage(siws);
            nonces.set(nonce, {address: body.address, message, expires: t + 600000});
            return [200, {chain: 'solana', nonce, message: tamper.message ? tamper.message(message) : message, siws, expiresIn: 600}];
        }
        if (method === 'POST' && path === '/auth/verify') {
            const n = nonces.get(body.nonce);
            nonces.delete(body.nonce); // spent on the first attempt
            if (!n || n.address !== body.address || n.expires < now()) { return err(422, 'bad nonce', {nonce: ['bad nonce']}); }
            const sig = Buffer.from(String(body.signature), 'base64');
            if (body.signedMessage !== undefined && Buffer.from(String(body.signedMessage), 'base64').toString('utf8') !== n.message) { return err(422, 'signed message differs', {signature: ['signed message differs']}); }
            if (sig.length !== 64 || !ed25519Verify(body.address, Buffer.from(n.message, 'utf8'), sig)) { return err(422, 'bad signature', {signature: ['bad signature']}); }
            const token = (++seq) + '|' + crypto.randomBytes(20).toString('hex');
            tokens.set(token, {address: body.address});
            if (!balances.has(body.address)) { balances.set(body.address, 0); }
            return [200, {token, chain: 'solana', address: body.address, expiresAt: iso(now() + 43200000)}];
        }
        const u = userOf(headers);
        if (!u) { return err(401, 'Unauthenticated.'); }
        if (method === 'POST' && path === '/auth/logout') {
            for (const [k, v] of tokens) { if (v === u) { tokens.delete(k); } }
            return [200, {ok: true}];
        }
        if (method === 'GET' && path === '/me') { return [200, {chain: 'solana', address: tamper.meAddress || u.address, balance: balances.get(u.address), admin: false}]; }
        if (method === 'GET' && path === '/tank') { return [200, {balance: balances.get(u.address), refill: {min: 100, max: 10000000}}]; }
        if (method === 'POST' && path === '/tank/refills/intent') {
            const amount = body.amount;
            if (!Number.isSafeInteger(amount) || amount < 100 || amount > 10000000) { return err(422, 'bad amount', {amount: ['bad amount']}); }
            const ref = 'dg-' + crypto.randomBytes(12).toString('hex').slice(0, 24);
            const out = {ref, amount, expiresAt: new Date(now() + 1800000).toISOString(), solana: {cluster: 'devnet', program: PIN.program, config: PIN.config, mint: PIN.mint,
                tokenProgram: DEVNET.tokenProgram, decimals: 8, baseUnits: (BigInt(amount) * 100000000n).toString(), reference: ref}};
            if (tamper.intent) { tamper.intent(out); }
            intents.set(ref, {address: u.address, amount, used: false});
            return [201, out];
        }
        if (method === 'POST' && path === '/tank/refills') {
            const sig = String(body.tx || '');
            if (credited.has(sig)) { return [200, {balance: balances.get(u.address), credited: credited.get(sig), already: true}]; }
            const tx = opts.chain && opts.chain.txs.get(sig);
            if (!tx) { return err(422, 'Transaction not found or not finalized yet', {tx: ['not finalized yet']}); }
            if (tx.status !== 'finalized') { return err(422, 'not finalized yet', {tx: ['not finalized yet']}); }
            const vt = VersionedTransaction.deserialize(tx.wire);
            const keys = vt.message.staticAccountKeys.map((k) => k.toBase58());
            if (keys[0] !== u.address) { return err(422, 'The refill was not signed by your wallet', {tx: ['wrong owner']}); }
            for (const ix of vt.message.compiledInstructions) {
                if (keys[ix.programIdIndex] !== PIN.program) { continue; }
                const data = Buffer.from(ix.data);
                for (const [ref, i] of intents) {
                    if (i.used || i.address !== u.address) { continue; }
                    if (data.equals(refillTankData((BigInt(i.amount) * 100000000n).toString(), ref)) && keys[ix.accountKeyIndexes[0]] === u.address) {
                        i.used = true;
                        balances.set(u.address, balances.get(u.address) + i.amount);
                        credited.set(sig, i.amount);
                        return [200, {balance: balances.get(u.address), credited: i.amount, already: false}];
                    }
                }
            }
            return err(422, 'No refill of one of your intents in this transaction', {tx: ['no matching refill']});
        }
        if (method === 'POST' && path === '/conversations') {
            const g = await opts.verifyGrant(String(body.grant || ''));
            if (!g || !g.ok || g.address !== u.address || Number(g.draftId) !== Number(body.draft_id)) {
                return err(422, 'This studio link is not valid for your wallet.', {grant: ['This studio link is not valid for your wallet. Reopen the assistant from your studio.']});
            }
            const c = {id: conversations.length + 1, draftId: Number(body.draft_id), grant: String(body.grant), address: u.address};
            conversations.push(c);
            return [201, {id: c.id, draftId: c.draftId}];
        }
        let m = /^\/conversations\/(\d+)\/messages$/.exec(path);
        if (method === 'POST' && m) {
            const c = conversations[Number(m[1]) - 1];
            if (!c || c.address !== u.address) { return err(404, 'Not found'); }
            const result = opts.onRun ? await opts.onRun(c, body) : null;
            return [202, {run: {id: c.id, status: 'running'}, pendingResult: result}];
        }
        m = /^\/runs\/(\d+)$/.exec(path);
        if (method === 'GET' && m) {
            const c = conversations[Number(m[1]) - 1];
            if (!c || c.address !== u.address) { return err(404, 'Not found'); }
            return [200, {run: {id: c.id, status: 'done', burned: 0}, message: {role: 'assistant', content: 'Test mode (stub engine): added a layer to draft ' + c.draftId + '.', receipt: {status: 'done', charged: 0}}}];
        }
        return err(404, 'Not found');
    }

    return {handle, log, tokens, balances, conversations};
}
