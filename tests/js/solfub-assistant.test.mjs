// node --test tests/js/solfub-assistant.test.mjs — Desiglicious assistant panel adapter (docs/SOLFUB-ASSISTANT.md):
// approved-origin rules, SIWS checks before the wallet is asked, refill plan pinning, refill_tank bytes, wallet-rewrite
// refusal, and the whole session (sign in -> grant -> one run -> refill -> finalized -> credit -> idempotent credit ->
// wallet change clears) against the hermetic fakes in tools/solfub/assistant-e2e (real web3.js Connection + chain.mjs).
import test from 'node:test';
import assert from 'node:assert/strict';
import crypto from 'node:crypto';
import {PublicKey, VersionedTransaction, ComputeBudgetProgram, TransactionMessage, SystemProgram, Keypair} from '@solana/web3.js';
import * as K from '../../resources/js/solfub/assistant/core.mjs';
import {createAssistant} from '../../resources/js/solfub/assistant/session.mjs';
import * as C from '../../resources/js/solfub/client.mjs';
import {createChain} from '../../resources/js/solfub/chain.mjs';
import {createFakeDesiglicious, PIN, OLD_PIN} from '../../tools/solfub/assistant-e2e/fake-desiglicious.mjs';
import {createFakeChain} from '../../tools/solfub/assistant-e2e/fake-rpc.mjs';

const API = 'https://desig.example.test/api/v1';
const PAGE = {origin: 'https://sol.example.test', host: 'sol.example.test', cluster: 'devnet', programId: PIN.program};
const BOOT = {apiBase: API, apiOrigin: 'https://desig.example.test', allowLoopback: false, siteHost: 'sol.example.test', cluster: 'devnet',
    program: PIN.program, dustMint: PIN.mint};
const PINNED = K.pinned(BOOT);
const OLD_PINNED = K.pinned({cluster: 'devnet', program: OLD_PIN.program, dustMint: OLD_PIN.mint});

function keyWallet(id = 'phantom', {rewrite = false} = {}) {
    const {publicKey, privateKey} = crypto.generateKeyPairSync('ed25519');
    const raw = Buffer.from(publicKey.export({format: 'jwk'}).x, 'base64url');
    const address = new PublicKey(raw).toBase58();
    const w = {id, address, signs: 0, txSigns: 0,
        async signMessage(bytes) { w.signs++; return new Uint8Array(crypto.sign(null, Buffer.from(bytes), privateKey)); },
        async signTransaction(tx) {
            w.txSigns++;
            let t = tx;
            if (rewrite) { // 'fee': a wallet that adds a priority-fee ix (Phantom-like, allowed); 'steal': adds a transfer
                const m = TransactionMessage.decompile(tx.message);
                if (rewrite === 'steal') {
                    m.instructions.push(SystemProgram.transfer({fromPubkey: new PublicKey(address), toPubkey: Keypair.generate().publicKey, lamports: 1}));
                } else {
                    m.instructions.unshift(ComputeBudgetProgram.setComputeUnitPrice({microLamports: 1}));
                }
                t = new VersionedTransaction(m.compileToV0Message([]));
            }
            t.addSignature(new PublicKey(address), new Uint8Array(crypto.sign(null, Buffer.from(t.message.serialize()), privateKey)));
            return t.serialize();
        }};
    return w;
}

/** fake site (same-origin grant endpoint) + fake Desiglicious + fake chain, wired into one fetch */
function world({tamper, chainConfig, signedInAs} = {}) {
    const chain = createFakeChain({config: chainConfig});
    const grants = new Map();
    const site = {revoked: 0, minted: 0, owner: signedInAs || null};
    const desig = createFakeDesiglicious({siwsDomain: PAGE.host, siwsUri: PAGE.origin, chain, tamper,
        verifyGrant: async (g) => grants.get(g) || {ok: false}});
    const json = (status, body) => new Response(JSON.stringify(body), {status, headers: {'Content-Type': 'application/json'}});
    const fetchImpl = async (url, init = {}) => {
        if (url.startsWith(API)) {
            assert.equal(init.credentials, 'omit'); assert.equal(init.redirect, 'error'); assert.equal(init.referrerPolicy, 'no-referrer');
            assert.ok(!/token|grant|sfg1_/.test(url.slice(API.length)), 'no secret in a URL');
            const [s, b] = await desig.handle(init.method, url.slice(API.length), init.headers || {}, init.body ? JSON.parse(init.body) : {});
            return json(s, b);
        }
        const m = /^\/api\/solfub\/tool-grant\/(\d+)$/.exec(url);
        if (m) {
            assert.equal(init.credentials, 'same-origin');
            if (init.method === 'DELETE') { site.revoked++; return json(200, {revoked: 1}); }
            if (!site.owner) { return json(401, {message: 'Sign in with your Solana wallet first'}); }
            site.minted++;
            const grant = 'sfg1_' + crypto.randomBytes(32).toString('base64url');
            const g = {grant, expires: Math.floor(Date.now() / 1000) + 43200, draftId: Number(m[1]), address: site.owner, toolUrl: 'https://sol.example.test/api/solfub-tools', ttl: 43200};
            grants.set(grant, {ok: true, address: site.owner, draftId: Number(m[1]), expires: g.expires});
            return json(201, site.mintOverride ? site.mintOverride(g) : g);
        }
        throw new Error('unexpected fetch ' + url);
    };
    const studioChain = createChain({rpc: 'http://fake.invalid', programId: PIN.program, cluster: 'devnet', fetch: chain.fetch});
    return {chain, desig, site, grants, fetchImpl, studioChain};
}

function session(w, wallets, extra = {}) {
    let snapshot = null;
    const s = createAssistant({boot: BOOT, page: PAGE, walletFor: (id) => wallets[id], chain: () => w.studioChain, fetch: w.fetchImpl, csrf: async () => 'csrf', sleep: async () => {},
        onState: (st) => { snapshot = st; }, ...extra});
    return {s, last: () => snapshot};
}

// ------------------------------------------------------------------ pure checks
test('approved API: https or loopback-in-local only, no credentials/query, origin pinned', () => {
    assert.equal(K.approvedApi(BOOT).ok, true);
    assert.equal(K.approvedApi({...BOOT, apiBase: 'http://desig.example.test/api/v1', apiOrigin: 'http://desig.example.test'}).ok, false);
    assert.equal(K.approvedApi({...BOOT, apiBase: 'http://127.0.0.1:9/api/v1', apiOrigin: 'http://127.0.0.1:9'}).ok, false);
    assert.equal(K.approvedApi({...BOOT, apiBase: 'http://127.0.0.1:9/api/v1', apiOrigin: 'http://127.0.0.1:9', allowLoopback: true}).ok, true);
    assert.equal(K.approvedApi({...BOOT, apiBase: 'http://10.0.0.1/api', apiOrigin: 'http://10.0.0.1', allowLoopback: true}).ok, false);
    assert.equal(K.approvedApi({...BOOT, apiBase: 'https://u:p@desig.example.test/api/v1'}).ok, false);
    assert.equal(K.approvedApi({...BOOT, apiBase: API + '?x=1'}).ok, false);
    assert.equal(K.approvedApi({...BOOT, apiOrigin: 'https://evil.example'}).ok, false);
    assert.equal(K.approvedApi({}).ok, false);
});

test('boot checks refuse other clusters, programs and hosts', () => {
    assert.ok(K.allPass(K.checkBoot(BOOT, PAGE)));
    assert.ok(!K.allPass(K.checkBoot(BOOT, {...PAGE, cluster: 'localnet'})));
    assert.ok(!K.allPass(K.checkBoot({...BOOT, cluster: 'mainnet'}, PAGE)));
    assert.ok(!K.allPass(K.checkBoot(BOOT, {...PAGE, programId: '11111111111111111111111111111111'})));
    assert.ok(!K.allPass(K.checkBoot(BOOT, {...PAGE, host: 'other.example.test'})));
    assert.ok(!K.allPass(K.checkBoot({...BOOT, program: undefined}, PAGE)), 'server pinned no program');
    assert.ok(!K.allPass(K.checkBoot({...BOOT, program: OLD_PIN.program}, PAGE)), 'studio program != pinned program');
    assert.ok(!K.allPass(K.checkBoot({...BOOT, dustMint: 'nope'}, PAGE)), 'bad mint');
});

test('rehearsal FUB program: pins derive the live fub_config PDA and accept its Desiglicious /meta', () => {
    // values of https://desiglicious-testnet.flovatar.com/api/v1/meta on 8 Dec 2026 (devnet rehearsal)
    const boot = {...BOOT, program: 'HbqHtr3PByc2PhFfT4GHpwQZc521RghtwKFCvPS9iaEW', dustMint: '5Q2GN8CkjpZQo2nQJ56LRToSiwbogqhYiCf1ND7ibsiR'};
    const page = {...PAGE, programId: boot.program};
    const pin = K.pinned(boot);
    assert.equal(pin.config, '64HiWVTQo1jG4aZHmYda5KhKhFW3ziYQXVq9zKvubZu5');
    assert.equal(pin.cluster, 'devnet');
    assert.ok(K.allPass(K.checkBoot(boot, page)));
    const meta = {login: {chains: ['flow', 'solana'], solana: {cluster: 'devnet', program: boot.program, config: pin.config, mint: boot.dustMint,
        tokenProgram: 'TokenzQdBNbLqP5VEhdkAS6EPFLC1PHnBqCXEpPxuEb', decimals: 8, siwsDomain: page.host}}};
    assert.ok(K.allPass(K.checkMeta(meta, page, pin)));
    assert.ok(!K.allPass(K.checkMeta(meta, page, OLD_PINNED)), 'old devnet pins refuse the rehearsal API');
    assert.ok(!K.allPass(K.checkMeta(meta, page, null)), 'no pin -> refused');
    assert.equal(K.pinned({...boot, program: 'x'}), null);
    assert.equal(K.pinned({...boot, cluster: 'mainnet-beta'}), null, 'never off devnet');
});

function nonceFor(address, now, patch = (f) => f) {
    const f = patch({domain: PAGE.host, address, statement: 'Sign in to Desiglicious. This is free and sends no transaction.', uri: PAGE.origin, version: '1', chainId: 'devnet',
        nonce: 'ab'.repeat(32), issuedAt: new Date(now).toISOString(), expirationTime: new Date(now + 600000).toISOString()});
    return {chain: 'solana', nonce: 'ab'.repeat(32), message: K.siwsMessage(f), siws: f};
}

test('SIWS: a good nonce passes; every tampered field is refused', () => {
    const address = keyWallet().address;
    const now = Date.now();
    const ctx = {address, origin: PAGE.origin, host: PAGE.host, siwsDomain: PAGE.host, now};
    assert.ok(K.allPass(K.checkSiws(nonceFor(address, now), ctx)));
    const bad = {
        domain: (f) => ({...f, domain: 'evil.example'}),
        uri: (f) => ({...f, uri: 'https://evil.example'}),
        chainId: (f) => ({...f, chainId: 'mainnet'}),
        version: (f) => ({...f, version: '2'}),
        address: (f) => ({...f, address: keyWallet().address}),
        expired: (f) => ({...f, expirationTime: new Date(now + 10000).toISOString()}),
        issued: (f) => ({...f, issuedAt: new Date(now - 300000).toISOString()}),
        ttl: (f) => ({...f, expirationTime: new Date(now + 3600000).toISOString()}),
    };
    for (const [k, p] of Object.entries(bad)) { assert.ok(!K.allPass(K.checkSiws(nonceFor(address, now, p), ctx)), k); }
    const n = nonceFor(address, now);
    assert.ok(!K.allPass(K.checkSiws({...n, nonce: 'cd'.repeat(32)}, ctx)), 'nonce mismatch');
    assert.ok(!K.allPass(K.checkSiws({...n, message: n.message + ' '}, ctx)), 'message rewritten');
    assert.ok(!K.allPass(K.checkSiws({...n, chain: 'flow'}, ctx)), 'chain');
    assert.ok(!K.allPass(K.checkSiws(n, {...ctx, host: 'localhost:8000'})), 'page on another host');
    assert.ok(!K.allPass(K.checkSiws(n, {...ctx, siwsDomain: 'other.example'})), 'API SIWS domain differs');
});

test('refill_tank: discriminator, data layout and accounts match the program', () => {
    assert.deepEqual([...K.REFILL_TANK_DISCRIMINATOR], [...C.ixDisc('refill_tank')]);
    assert.deepEqual([...K.REFILL_TANK_DISCRIMINATOR], [...crypto.createHash('sha256').update('global:refill_tank').digest().subarray(0, 8)]);
    const d = K.refillTankData('200000000000', 'dg-abcdefghijklmnopqrstuvwx');
    assert.equal(d.readBigUInt64LE(8), 200000000000n);
    assert.equal(d.readUInt32LE(16), 27);
    assert.equal(d.subarray(20).toString(), 'dg-abcdefghijklmnopqrstuvwx');
    assert.equal(d.length, 47);
    const owner = keyWallet().address;
    const plan = {owner, program: PIN.program, config: PIN.config, mint: PIN.mint, tokenProgram: K.DEVNET.tokenProgram, tokenAccount: C.ata(owner, PIN.mint).toBase58(), baseUnits: '200000000000', ref: 'dg-abcdefghijklmnopqrstuvwx'};
    const ix = K.refillTankIx(plan);
    assert.deepEqual(ix.keys.map((k) => [k.pubkey.toBase58(), k.isSigner, k.isWritable]), [[owner, true, true], [PIN.config, false, false], [PIN.mint, false, true], [plan.tokenAccount, false, true], [K.DEVNET.tokenProgram, false, false]]);
    const tx = K.buildRefillTx(plan, '11111111111111111111111111111111');
    assert.equal(tx.version, 0);
    assert.equal(tx.message.addressTableLookups.length, 0);
    const keys = tx.message.staticAccountKeys.map((k) => k.toBase58());
    assert.deepEqual(tx.message.compiledInstructions.map((x) => keys[x.programIdIndex]), [PIN.program, 'ComputeBudget111111111111111111111111111111'],
        'the refill is instruction 0 (Desiglicious matches the FUB ix + its burn by index); our compute-unit price is appended last');
    const price = tx.message.compiledInstructions[1].data;
    assert.equal(price[0], 3, 'SetComputeUnitPrice (Phantom then adds nothing and skips its fee estimate)');
    assert.equal(Buffer.from(price).readBigUInt64LE(1), 10000n);
    assert.equal(C.configPda(PIN.program).toBase58(), PIN.config);
    assert.equal(K.dustToBaseUnits(2000), '200000000000');
    assert.throws(() => K.refillTankData('1', 'bad ref!'));
});

test('refill plan: good intent passes, every tampered field is refused', () => {
    const now = Date.now();
    const good = {ref: 'dg-abcdefghijklmnopqrstuvwx', amount: 2000, expiresAt: new Date(now + 1800000).toISOString(),
        solana: {cluster: 'devnet', program: PIN.program, config: PIN.config, mint: PIN.mint, tokenProgram: K.DEVNET.tokenProgram, decimals: 8, baseUnits: '200000000000', reference: 'dg-abcdefghijklmnopqrstuvwx'}};
    assert.ok(K.allPass(K.checkPlan(good, 2000, {now, pin: PINNED})));
    const mut = (f) => { const c = structuredClone(good); f(c); return c; };
    const cases = {
        amount: [mut((c) => { c.amount = 3000; }), 2000],
        typedTooSmall: [mut((c) => { c.amount = 50; c.solana.baseUnits = '5000000000'; }), 50],
        baseUnits: [mut((c) => { c.solana.baseUnits = '200000000001'; }), 2000],
        mint: [mut((c) => { c.solana.mint = PIN.program; }), 2000],
        program: [mut((c) => { c.solana.program = PIN.mint; }), 2000],
        cluster: [mut((c) => { c.solana.cluster = 'mainnet-beta'; }), 2000],
        reference: [mut((c) => { c.solana.reference = 'dg-zzzzzzzzzzzzzzzzzzzzzzzz'; }), 2000],
        refShape: [mut((c) => { c.ref = c.solana.reference = 'x'; }), 2000],
        expired: [mut((c) => { c.expiresAt = new Date(now + 10000).toISOString(); }), 2000],
        decimals: [mut((c) => { c.solana.decimals = 9; }), 2000],
    };
    for (const [k, [intent, amount]] of Object.entries(cases)) { assert.ok(!K.allPass(K.checkPlan(intent, amount, {now, pin: PINNED})), k); }
    assert.ok(!K.allPass(K.checkPlan(good, 2000, {now})), 'no pin -> refused');
    assert.ok(!K.allPass(K.checkPlan(good, 2000, {now, pin: OLD_PINNED})), 'other pinned program -> refused');
});

// ------------------------------------------------------------------ session
test('session: full flow — SIWS, grant, one run, refill, finalized, credit, idempotent, wallet change clears', async () => {
    const wallet = keyWallet();
    const w = world({signedInAs: wallet.address});
    w.chain.fund(wallet.address, 500000000000n); // 5,000 Đ
    const wallets = {phantom: wallet};
    const {s, last} = session(w, wallets);

    assert.equal(await s.start(), true);
    s.bind({walletId: 'phantom', address: wallet.address, signedIn: wallet.address, draftId: 7});
    await s.signIn();
    assert.equal(wallet.signs, 1);
    assert.equal(s.hasToken(), true);
    assert.equal(last().authed, true);
    assert.ok(!JSON.stringify(last()).includes('|'), 'no bearer token in public state');

    await s.allowDraft();
    assert.equal(s.hasGrant(), true);
    assert.ok(!JSON.stringify(last()).includes('sfg1_'), 'no grant in public state');
    const run = await s.runOnce('Add a hat layer', 'sip');
    assert.match(run.reply, /draft 7/);
    assert.equal(w.desig.conversations[0].draftId, 7);
    await assert.rejects(s.runOnce('again', 'sip'), /already had its run/);

    await assert.rejects(s.approveRefill(true), /Prepare the refill first/);
    const plan = await s.prepareRefill(2000);
    assert.equal(plan.baseUnits, '200000000000');
    assert.equal(plan.tokenAccount, C.ata(wallet.address, PIN.mint).toBase58());
    assert.equal(last().simulated, true);
    assert.equal(wallet.txSigns, 0, 'nothing signed before the confirmation');
    await assert.rejects(s.approveRefill(false), /Tick the confirmation/);
    const credit = await s.approveRefill(true);
    assert.deepEqual([credit.credited, credit.already], [2000, false]);
    assert.equal(w.chain.balanceOf(wallet.address), 300000000000n);
    assert.equal(w.chain.txs.size, 1);
    assert.equal([...w.chain.txs.values()][0].status, 'finalized');
    const again = await s.creditAgain();
    assert.deepEqual([again.already, again.balance], [true, 2000]);

    // the studio switches account: Desiglicious session + grant are gone, old token is logged out server-side
    const tokensBefore = w.desig.tokens.size;
    const other = keyWallet();
    wallets.phantom = other;
    assert.equal(s.bind({walletId: 'phantom', address: other.address, signedIn: wallet.address, draftId: 7}), 'cleared');
    assert.equal(s.hasToken(), false);
    assert.equal(s.hasGrant(), false);
    assert.equal(last().authed, false);
    await new Promise((r) => setTimeout(r, 10));
    assert.equal(w.desig.tokens.size, tokensBefore - 1);
});

test('session: the vending machine reaches only its own endpoints (path allowlist), token stays inside', async () => {
    const wallet = keyWallet();
    const w = world({signedInAs: wallet.address});
    w.chain.fund(wallet.address, 500000000000n);
    const {s, last} = session(w, {phantom: wallet});
    await assert.rejects(s.request('GET', '/tank'), /Sign in to the assistant first/);
    assert.equal(await s.start(), true);
    s.bind({walletId: 'phantom', address: wallet.address, signedIn: wallet.address, draftId: 9});
    await s.signIn();
    const c = await s.openConversation();
    assert.equal(s.hasGrant(), true);
    assert.equal(w.desig.conversations[0].draftId, 9);
    const sent = await s.request('POST', '/conversations/' + c.id + '/messages', {content: 'hello', size: 'sip'});
    assert.equal(sent.status, 202);
    const run = await s.request('GET', '/runs/' + c.id);
    assert.match(run.json.message.content, /draft 9/);
    const tank = await s.request('GET', '/tank');
    assert.equal(tank.json.balance, last().balance);
    for (const [m, p] of [['DELETE', '/tank'], ['GET', '/auth/logout'], ['POST', '/tank/refills'], ['GET', '/tank?x=1'], ['GET', '/conversations/1/../../me'],
        ['GET', 'https://evil.example/tank'], ['PUT', '/conversations/1'], ['GET', '/conversations/abc']]) {
        await assert.rejects(s.request(m, p), /Refusing this assistant request/, m + ' ' + p);
    }
    assert.ok(!JSON.stringify(last()).includes('|') && !JSON.stringify(last()).includes('sfg1_'), 'no token or grant in public state');
    assert.equal(typeof s.publicMeta(), 'object');
});

test('session: wallet change during sign-in aborts (no token kept)', async () => {
    const wallet = keyWallet();
    const w = world();
    const wallets = {phantom: wallet};
    const {s} = session(w, wallets);
    await s.start();
    s.bind({walletId: 'phantom', address: wallet.address, draftId: 1});
    const orig = wallet.signMessage;
    wallet.signMessage = async (b) => { const sig = await orig(b); s.bind({walletId: 'solflare', address: keyWallet().address, draftId: 1}); return sig; };
    await assert.rejects(s.signIn(), /wallet changed/);
    assert.equal(s.hasToken(), false);
});

test('session: origin / domain mismatch is refused before the wallet is asked', async () => {
    for (const tamper of [{siws: (f) => { f.domain = 'evil.example'; }}, {siws: (f) => { f.uri = 'https://evil.example'; }}, {siws: (f) => { f.chainId = 'mainnet'; }}, {message: (m) => m.replace('Desiglicious', 'Desig1icious')}]) {
        const wallet = keyWallet();
        const w = world({tamper});
        const {s} = session(w, {phantom: wallet});
        await s.start();
        s.bind({walletId: 'phantom', address: wallet.address, draftId: 1});
        await assert.rejects(s.signIn(), /Not asking your wallet/);
        assert.equal(wallet.signs, 0);
        assert.equal(s.hasToken(), false);
    }
});

test('session: /me naming another account is refused', async () => {
    const wallet = keyWallet();
    const w = world({tamper: {meAddress: keyWallet().address}});
    const {s} = session(w, {phantom: wallet});
    await s.start();
    s.bind({walletId: 'phantom', address: wallet.address, draftId: 1});
    await assert.rejects(s.signIn(), /another account/);
    assert.equal(s.hasToken(), false);
});

test('session: an API with other ids / SIWS domain is not used at all', async () => {
    const wallet = keyWallet();
    const w = world();
    const orig = w.desig.handle;
    w.desig.handle = async (...a) => { const [st, b] = await orig(...a); if (a[1] === '/meta') { b.login.solana.mint = PIN.program; } return [st, b]; };
    const {s, last} = session(w, {phantom: wallet});
    assert.equal(await s.start(), false);
    assert.match(last().refusal, /mint/);
    s.bind({walletId: 'phantom', address: wallet.address, draftId: 1});
    await assert.rejects(s.signIn(), /mint/);
    assert.equal(wallet.signs, 0);
});

test('session: refused boot never calls the API', async () => {
    const w = world();
    const {s, last} = session(w, {}, {boot: {...BOOT, apiBase: 'http://desig.example.test/api/v1', apiOrigin: 'http://desig.example.test'}});
    assert.equal(await s.start(), false);
    assert.match(last().refusal, /origin/);
    assert.equal(w.desig.log.length, 0);
});

test('session: grant for another draft/wallet is refused and not kept', async () => {
    const wallet = keyWallet();
    const w = world({signedInAs: wallet.address});
    const {s} = session(w, {phantom: wallet});
    await s.start();
    s.bind({walletId: 'phantom', address: wallet.address, signedIn: wallet.address, draftId: 3});
    await s.signIn();
    w.site.mintOverride = (g) => ({...g, draftId: 4});
    await assert.rejects(s.allowDraft(), /draft/);
    assert.equal(s.hasGrant(), false);
    w.site.mintOverride = (g) => ({...g, address: keyWallet().address});
    await assert.rejects(s.allowDraft(), /wallet/);
    assert.equal(s.hasGrant(), false);
    // studio session of another wallet: refused before asking the site
    s.bind({walletId: 'phantom', address: wallet.address, signedIn: keyWallet().address, draftId: 3});
    const minted = w.site.minted;
    await assert.rejects(s.allowDraft(), /Sign in to Desiglicious|studio/);
    assert.equal(w.site.minted, minted);
});

test('session: opening another draft drops the grant', async () => {
    const wallet = keyWallet();
    const w = world({signedInAs: wallet.address});
    const {s} = session(w, {phantom: wallet});
    await s.start();
    s.bind({walletId: 'phantom', address: wallet.address, signedIn: wallet.address, draftId: 3});
    await s.signIn();
    await s.allowDraft();
    assert.equal(s.bind({walletId: 'phantom', address: wallet.address, signedIn: wallet.address, draftId: 5}), 'grant-cleared');
    assert.equal(s.hasGrant(), false);
    assert.equal(s.hasToken(), true);
});

test('session: tampered intent or paused tank is refused before signing', async () => {
    for (const [tamper, chainConfig, re] of [
        [{intent: (o) => { o.solana.baseUnits = '999'; }}, undefined, /base units/],
        [{intent: (o) => { o.solana.reference = 'dg-000000000000000000000000'; }}, undefined, /reference/],
        [undefined, {paused: C.PAUSE.TANK}, /paused/],
        [undefined, {dustMint: PIN.program}, /mint/],
    ]) {
        const wallet = keyWallet();
        const w = world({tamper, chainConfig});
        w.chain.fund(wallet.address, 500000000000n);
        const {s} = session(w, {phantom: wallet});
        await s.start();
        s.bind({walletId: 'phantom', address: wallet.address, draftId: 1});
        await s.signIn();
        await assert.rejects(s.prepareRefill(2000), re);
        assert.equal(wallet.txSigns, 0);
        assert.equal(w.chain.txs.size, 0);
    }
});

test('session: not enough ĐUST is refused before signing', async () => {
    const wallet = keyWallet();
    const w = world();
    w.chain.fund(wallet.address, 100000000000n); // 1,000 Đ
    const {s} = session(w, {phantom: wallet});
    await s.start();
    s.bind({walletId: 'phantom', address: wallet.address, draftId: 1});
    await s.signIn();
    await assert.rejects(s.prepareRefill(2000), /holds at least/);
});

test('session: a wallet that adds a non-guard instruction is refused, nothing is sent', async () => {
    const wallet = keyWallet('phantom', {rewrite: 'steal'});
    const w = world();
    w.chain.fund(wallet.address, 500000000000n);
    const {s} = session(w, {phantom: wallet});
    await s.start();
    s.bind({walletId: 'phantom', address: wallet.address, draftId: 1});
    await s.signIn();
    await s.prepareRefill(500);
    await assert.rejects(s.approveRefill(true), /changed the transaction/);
    assert.equal(w.chain.txs.size, 0);
    assert.equal(w.chain.balanceOf(wallet.address), 500000000000n);
});

test('API client: a redirected answer is refused', async () => {
    const call = K.createDesigApi(API, async () => { const r = new Response('{}', {status: 200}); Object.defineProperty(r, 'url', {value: 'https://evil.example/x'}); return r; });
    await assert.rejects(call('GET', '/meta'), /another URL/);
    await assert.rejects(K.createDesigApi(API, async () => new Response('{}'))('GET', 'https://evil.example'), /bad API path/);
});
