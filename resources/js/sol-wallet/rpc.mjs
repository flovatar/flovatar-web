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

/**
 * The site's server relay (routes/solana-site.php, App\Http\Controllers\Solana\ApiController): POST {tx} to
 * `relay.send` broadcasts through the server's RPC (Helius; the key never reaches the browser), POST {method, params}
 * to `relay.rpc` is the read-only allowlisted RPC (confirmation polling). Public RPCs rate-limit browsers: a "Too many
 * requests" there could hide a transaction that DID land, so the page never broadcasts to them.
 * If the relay answer is lost (network / 5xx / 429), the transaction's own signature (first signature of the wire) is
 * looked up before reporting a failure: a landed transaction is never reported as failed.
 */
export function createRelayRpc(relay, {fetchImpl = (...a) => fetch(...a), sleep = (ms) => new Promise((r) => setTimeout(r, ms)), timeoutMs = 60000, pollMs = 1500, lostMs = 20000} = {}) {
    const post = async (url, body) => {
        const res = await fetchImpl(url, {method: 'POST', headers: {'Content-Type': 'application/json', 'Accept': 'application/json'}, credentials: 'same-origin', body: JSON.stringify(body)});
        let data = null;
        try { data = await res.json(); } catch (e) { data = null; }
        return {status: (res && res.status) || 0, data};
    };
    async function call(method, params) {
        const {status, data} = await post(relay.rpc, {method, params});
        if (!data || (status >= 500 && !data.error)) { const e = new Error('The Solana relay did not answer (' + status + ').'); e.transient = true; throw e; }
        if (data.error) {
            const err = typeof data.error === 'object' ? data.error : {message: String(data.error)};
            const e = new Error(err.message || 'Solana RPC error');
            e.code = err.code;
            e.logs = err.data && Array.isArray(err.data.logs) ? err.data.logs : [];
            e.transient = status === 429 || status >= 500;
            throw e;
        }
        return data.result;
    }
    const statusOf = async (signature) => {
        const r = await call('getSignatureStatuses', [[signature], {searchTransactionHistory: false}]);
        return r && r.value && r.value[0];
    };
    const api = {
        call,
        async send(wire) {
            const expected = firstSignature(wire);
            let answer = null;
            try { answer = await post(relay.send, {tx: toBase64(wire)}); } catch (e) { answer = null; }
            const data = answer && answer.data;
            if (answer && answer.status >= 200 && answer.status < 300 && data && data.signature) { return data.signature; }
            if (answer && answer.status === 422 && data) {
                // refused by the server's guard or by the preflight simulation: nothing was sent
                const e = new Error(data.error || 'The transaction was refused.');
                e.logs = data.data && Array.isArray(data.data.logs) ? data.data.logs : [];
                throw e;
            }
            // lost answer (network, 429, 5xx): did it land anyway?
            const start = Date.now();
            while (expected && Date.now() - start <= lostMs) {
                try { const s = await statusOf(expected); if (s) { return expected; } } catch (e) { /* keep looking */ }
                await sleep(pollMs);
            }
            const e = new Error(answer && answer.status === 429 ? 'Too many transactions from this browser: wait a minute and try again.' : 'The transaction could not be sent. Nothing was taken: try again.');
            e.transient = true;
            throw e;
        },
        /**
         * One broadcast for ./send.mjs (signSendConfirm): skipPreflight (the page simulated before the wallet), the
         * server adds maxRetries. Resolves with the signature; a 422 = refused by the server (`refused`, nothing sent);
         * anything else = transient (the caller polls the status and broadcasts again).
         */
        async broadcast(wire) {
            const answer = await post(relay.send, {tx: toBase64(wire), skipPreflight: true});
            const data = answer.data;
            if (answer.status >= 200 && answer.status < 300 && data && data.signature) { return data.signature; }
            const e = new Error((data && data.error) || ('The Solana relay answered ' + answer.status + '.'));
            e.logs = data && data.data && Array.isArray(data.data.logs) ? data.data.logs : [];
            if (answer.status === 422) { e.refused = true; } else { e.transient = true; }
            throw e;
        },
        async confirm(signature) {
            const start = Date.now();
            for (;;) {
                let s = null;
                try { s = await statusOf(signature); } catch (e) { if (!e.transient) { throw e; } }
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
    return api;
}

/** No relay on this page (Solana data pages off): signing works, sending is refused (never the public RPC). */
export function createNoSendRpc() {
    const off = async () => { throw new Error('Sending Solana transactions is not available on this page.'); };
    return {call: off, send: off, broadcast: off, confirm: off, simulate: off};
}
