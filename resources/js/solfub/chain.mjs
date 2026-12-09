// Solana FUB chain access (reads + broadcast of already-signed transactions), shared by the page, the operator CLI
// (bin/solfub-operator.mjs) and the localnet harness (tools/solfub/localnet-e2e.mjs). Never signs anything: signatures
// come from the user's wallet (page) or the operator key file (CLI).
import {Connection, PublicKey, VersionedTransaction} from '@solana/web3.js';
import {Buffer} from 'buffer';
import {b58encode} from '../portal/core.mjs';
import {signSendConfirm, relayFromConnection} from '../sol-wallet/send.mjs';
import * as C from './client.mjs';
import {islandAvailability} from './attachment.mjs';

/** Mainnet is refused everywhere in this build (devnet / localnet only). */
export async function assertCluster(conn, cluster) {
    const g = await conn.getGenesisHash();
    if (g === C.MAINNET_GENESIS) { throw new Error('Refusing to run against mainnet'); }
    if (cluster === 'devnet' && g !== C.DEVNET_GENESIS) { throw new Error('The RPC endpoint is not Solana devnet'); }
    if (cluster === 'localnet' && g === C.DEVNET_GENESIS) { throw new Error('Expected a local validator, got devnet'); }
    return g;
}

/**
 * Absolute JSON-RPC URL for web3.js (it refuses relative endpoints). On the Solana host the page gets the site's proxy
 * PATH (window.SOLFUB.rpc = '/sol/rpc', App\Support\SolFub::browserRpc): resolved against the page origin, so every read
 * and send goes through the server's RPC (never a public endpoint from the browser: 429 from home IPs). Absolute URLs
 * (localnet, CLI) pass unchanged.
 */
export function resolveRpcUrl(rpc, base) {
    const u = String(rpc || '');
    if (/^https?:\/\//i.test(u)) { return u; }
    if (!base) { throw new Error('A relative RPC endpoint needs the page origin'); }
    return new URL(u || '/sol/rpc', base).href;
}

/**
 * opts = {rpc, programId, cluster: 'devnet'|'localnet', fetch?, commitment?, base?}
 * No subscriptions (WebSocket) anywhere: confirmations poll getSignatureStatuses, so a plain HTTP proxy is enough.
 */
export function createChain(opts) {
    const program = new PublicKey(opts.programId);
    const commitment = opts.commitment || 'confirmed';
    const base = opts.base || (typeof window !== 'undefined' && window.location ? window.location.href : undefined);
    const conn = opts.connection || new Connection(resolveRpcUrl(opts.rpc, base), {commitment, fetch: opts.fetch});
    let cfgCache = null;
    let islandsCache = null;
    const relay = relayFromConnection(conn);

    const chain = {
        conn, program, cluster: opts.cluster,
        assert: () => assertCluster(conn, opts.cluster),

        async config(force = false) {
            if (cfgCache && !force) { return cfgCache; }
            const a = await conn.getAccountInfo(C.configPda(program));
            if (!a || !a.owner.equals(program)) { throw new Error('The FUB program is not initialized on this cluster'); }
            cfgCache = C.decodeConfig(a.data);
            return cfgCache;
        },
        async islandsConfig(force = false) {
            if (islandsCache && !force) { return islandsCache; }
            const cfg = await chain.config();
            const a = await conn.getAccountInfo(C.islandsConfigPda(cfg.islandProgram));
            islandsCache = a && a.owner.equals(cfg.islandProgram) ? C.decodeIslandsConfig(a.data) : null;
            return islandsCache;
        },
        txCfg(cfg) { return {program, flobitCollection: cfg.flobitCollection, dustMint: cfg.dustMint, treasury: cfg.treasury}; },

        /** {fub, f, records, chunks} or null */
        async fub(address) {
            const key = new PublicKey(address);
            const a = await conn.getAccountInfo(key);
            if (!a) { return null; }
            if (!a.owner.equals(program)) { throw new Error('Not a FUB of this program'); }
            const f = C.decodeFub(a.data);
            const n = Math.ceil((f.nextItem + 1) / C.ITEMS_PER_CHUNK);
            const accs = n ? await conn.getMultipleAccountsInfo([...Array(n).keys()].map((c) => C.chunkPda(key, c, program))) : [];
            const records = [];
            let chunks = 0;
            for (const acc of accs) {
                if (!acc || !acc.owner.equals(program)) { break; }
                chunks++;
                records.push(...C.decodeChunk(acc.data));
            }
            return {fub: key.toBase58(), f, records, chunks};
        },
        /** FUB address by its number (#id), or null */
        async fubAddressById(id) {
            const idb = Buffer.alloc(8); idb.writeBigUInt64LE(BigInt(id));
            const list = await conn.getProgramAccounts(program, {dataSlice: {offset: 0, length: 0}, filters: [
                {memcmp: {offset: 0, bytes: b58encode(C.accountDisc('FubState'))}}, {memcmp: {offset: 16, bytes: b58encode(idb)}}]});
            return list.length ? list[0].pubkey.toBase58() : null;
        },
        /** every FUB of the program (header fields only), newest first */
        async listFubs() {
            const list = await conn.getProgramAccounts(program, {filters: [{memcmp: {offset: 0, bytes: b58encode(C.accountDisc('FubState'))}}]});
            return list.map(({pubkey, account}) => {
                const f = C.decodeFub(account.data);
                return {address: pubkey.toBase58(), id: Number(f.id), name: f.name, status: f.status, suspended: f.suspended, tier: f.tier, minted: f.minted, maxSupply: f.maxSupply,
                    creator: f.creator.toBase58(), island: f.island.toBase58(), items: f.items, layers: f.layerCount};
            }).sort((a, b) => b.id - a.id);
        },
        /** ManifestOp events of a FUB in chain order (oldest first), read from its transactions' logs. */
        async manifestEvents(address, {limit = 1000, concurrency = 4} = {}) {
            const key = new PublicKey(address);
            const sigs = [];
            let before;
            while (sigs.length < limit) {
                const page = await conn.getSignaturesForAddress(key, {before, limit: 1000});
                sigs.push(...page.filter((s) => !s.err));
                if (page.length < 1000) { break; }
                before = page[page.length - 1].signature;
            }
            sigs.reverse();
            const out = new Array(sigs.length);
            let next = 0;
            const worker = async () => {
                while (next < sigs.length) {
                    const i = next++;
                    const t = await conn.getTransaction(sigs[i].signature, {commitment, maxSupportedTransactionVersion: 0});
                    out[i] = t && t.meta && !t.meta.err ? C.manifestOpsFromLogs(t.meta.logMessages || [], program).filter((e) => e.fub.equals(key)) : [];
                }
            };
            await Promise.all([...Array(Math.min(concurrency, sigs.length))].map(worker));
            return out.flat().sort((a, b) => a.seq - b.seq);
        },
        /** vouchers + islands (Core assets) of a wallet, SOL and ĐUST balances */
        async walletAssets(wallet) {
            const owner = new PublicKey(wallet);
            const cfg = await chain.config();
            const isl = await chain.islandsConfig();
            const [assets, lamports, dustAcc] = await Promise.all([
                conn.getProgramAccounts(C.MPL_CORE_ID, {filters: [{memcmp: {offset: 0, bytes: b58encode(Buffer.from([1]))}}, {memcmp: {offset: 1, bytes: owner.toBase58()}}]}),
                conn.getBalance(owner),
                conn.getAccountInfo(C.ata(owner, cfg.dustMint)),
            ]);
            const templates = cfg.voucherTemplates.map(String);
            const vouchers = [];
            const islandAssets = [];
            for (const {pubkey, account} of assets) {
                const a = C.decodeCoreAsset(account.data);
                if (!a || !a.owner.equals(owner)) { continue; }
                if (a.collection && a.collection.equals(cfg.flobitCollection)) {
                    const t = C.templateIdOf(a);
                    const k = t === null ? -1 : templates.indexOf(String(t));
                    if (k >= 0) { vouchers.push({address: pubkey.toBase58(), templateId: Number(t), rarity: C.TIER[k], name: a.name, flowId: a.attributes.flow_id || null}); }
                } else if (isl && a.collection && a.collection.equals(isl.islandCollection)) {
                    islandAssets.push({address: pubkey.toBase58(), name: a.name});
                }
            }
            // islands: their state account must exist (owner = islands program) and no FUB may stand there yet
            if (islandAssets.length) {
                const keys = islandAssets.flatMap((i) => [C.islandStatePda(i.address, cfg.islandProgram), C.fubPda(i.address, program)]);
                const accs = await conn.getMultipleAccountsInfo(keys);
                islandAssets.forEach((i, k) => {
                    const st = accs[2 * k], fub = accs[2 * k + 1];
                    i.state = C.islandStatePda(i.address, cfg.islandProgram).toBase58();
                    Object.assign(i, islandAvailability(cfg.islandProgram, i.address, st, fub));
                    i.fub = fub ? C.fubPda(i.address, program).toBase58() : null;
                });
            }
            const dust = dustAcc && dustAcc.data.length >= 72 ? dustAcc.data.readBigUInt64LE(64) : 0n;
            return {vouchers, islands: islandAssets, lamports, dust, dustAccount: !!dustAcc};
        },
        /** ĐUST base units of an owner (0n without an account), and whether the account exists */
        async dustOf(owner) {
            const cfg = await chain.config();
            const a = await conn.getAccountInfo(C.ata(owner, cfg.dustMint));
            return {amount: a && a.data.length >= 72 ? a.data.readBigUInt64LE(64) : 0n, exists: !!a};
        },
        async blockhash() { return (await conn.getLatestBlockhash(commitment)).blockhash; },
        /** read-only dry run of an unsigned tx (signatures not checked); returns {err, logs, unitsConsumed} */
        async simulate(tx) {
            const r = await conn.simulateTransaction(tx, {sigVerify: false, replaceRecentBlockhash: true, commitment});
            return {err: r.value.err, logs: r.value.logs || [], unitsConsumed: r.value.unitsConsumed};
        },
        /**
         * A browser wallet signs, this page broadcasts, waits for confirmation (../sol-wallet/send.mjs signSendConfirm):
         * blockhash fetched right before the wallet, our compute-unit price added when the tx has none, ONE wallet
         * request, skipPreflight + re-broadcast of the same bytes until confirmed or provably expired. `sign(VersionedTransaction)`
         * -> wire bytes (always the bytes send.mjs prepared); `tx` (prebuilt, its blockhash is refreshed) or
         * `build({blockhash, lastValidBlockHeight})`.
         * Resolves with the signature; chain failures carry `err` (+ `chainError`) and `signature`.
         */
        async sendWithWallet({tx = null, build = null, sign, check = null, onStatus, onSent, timers = {}}) {
            try {
                const out = await signSendConfirm({
                    rpc: relay, broadcast: (w) => relay.broadcast(w), ...(build ? {build} : {tx}), check, commitment, ...timers,
                    sign: (wire) => sign(VersionedTransaction.deserialize(wire)),
                    onStatus, onSent,
                });
                return out.signature;
            } catch (e) {
                if (e && e.chainError) { e.err = e.chainError; }
                throw e;
            }
        },
        /** broadcast signed wire bytes and wait for confirmation (CLI / operator: signed by a key file, no wallet) */
        async sendSigned(wire, {timeoutMs = 60000} = {}) {
            const sig = await conn.sendRawTransaction(wire, {skipPreflight: false, preflightCommitment: commitment});
            const t0 = Date.now();
            for (;;) {
                const st = (await conn.getSignatureStatuses([sig])).value[0];
                if (st && st.err) { const e = new Error('Transaction failed'); e.err = st.err; e.signature = sig; throw e; }
                if (st && (st.confirmationStatus === 'confirmed' || st.confirmationStatus === 'finalized')) { return sig; }
                if (Date.now() - t0 > timeoutMs) { const e = new Error('Not confirmed in time'); e.signature = sig; throw e; }
                await new Promise((r) => setTimeout(r, 800));
            }
        },
        async logsOf(sig) {
            const t = await conn.getTransaction(sig, {commitment, maxSupportedTransactionVersion: 0});
            return t && t.meta ? t.meta.logMessages || [] : [];
        },
    };
    return chain;
}
