/**
 * Minimal Solana JSON-RPC for the page wallet (./core.mjs): broadcast signed wire bytes and wait for confirmation.
 * No web3.js: the wallet bundle stays small. `fetchImpl` is injectable for tests (tests/js/sol-wallet.test.mjs).
 */
import {toBase64, firstSignature} from './core.mjs';

export function createRpc(url, {fetchImpl = (...a) => fetch(...a), sleep = (ms) => new Promise((r) => setTimeout(r, ms)), timeoutMs = 60000, pollMs = 1000} = {}) {
    let id = 0;
    async function call(method, params) {
        const res = await fetchImpl(url, {method: 'POST', headers: {'Content-Type': 'application/json'}, body: JSON.stringify({jsonrpc: '2.0', id: ++id, method, params})});
        let data = null;
        try { data = await res.json(); } catch (e) { data = null; }
        if (!data) { throw new Error('Solana RPC did not answer (' + (res && res.status) + ').'); }
        if (data.error) {
            const logs = data.error.data && data.error.data.logs;
            const e = new Error(data.error.message || 'Solana RPC error');
            e.code = data.error.code;
            e.logs = Array.isArray(logs) ? logs : [];
            throw e;
        }
        return data.result;
    }
    return {
        call,
        /** Broadcasts signed wire bytes (preflight on); resolves with the signature. */
        async send(wire) {
            const sig = await call('sendTransaction', [toBase64(wire), {encoding: 'base64', preflightCommitment: 'confirmed', maxRetries: 5}]);
            const expected = firstSignature(wire);
            return sig || expected;
        },
        /** Polls until `signature` is confirmed (or finalized); throws on a failed transaction or after `timeoutMs`. */
        async confirm(signature) {
            const start = Date.now();
            for (;;) {
                const r = await call('getSignatureStatuses', [[signature], {searchTransactionHistory: false}]);
                const s = r && r.value && r.value[0];
                if (s && s.err) { const e = new Error('The transaction failed on chain: ' + JSON.stringify(s.err)); e.chainError = s.err; throw e; }
                if (s && (s.confirmationStatus === 'confirmed' || s.confirmationStatus === 'finalized')) { return s; }
                if (Date.now() - start > timeoutMs) { throw new Error('Block height exceeded: the transaction was not confirmed in time.'); }
                await sleep(pollMs);
            }
        },
        async simulate(wire) {
            return call('simulateTransaction', [toBase64(wire), {encoding: 'base64', sigVerify: false, replaceRecentBlockhash: true, commitment: 'confirmed'}]);
        },
    };
}
