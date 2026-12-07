// Solana FUB page → site JSON-RPC proxy (/sol/rpc, App\Http\Controllers\Solana\RpcProxyController): the page gets the
// proxy PATH and web3.js must talk to it on the page origin, never to a public RPC.
import test from 'node:test';
import assert from 'node:assert/strict';
import {createChain, resolveRpcUrl} from '../../resources/js/solfub/chain.mjs';
import {DEVNET_GENESIS} from '../../resources/js/solfub/client.mjs';

const PROGRAM = '83hJbmm6erKXeBHMLk6XNDLnzFTfUzJW3KUUPkKAEXHz';

test('resolveRpcUrl: proxy path on the page origin, absolute URLs unchanged', () => {
    assert.equal(resolveRpcUrl('/sol/rpc', 'https://solana.flovatar.com/builder/fub/2?x=1'), 'https://solana.flovatar.com/sol/rpc');
    assert.equal(resolveRpcUrl('', 'http://127.0.0.1:8123/builder/fub'), 'http://127.0.0.1:8123/sol/rpc');
    assert.equal(resolveRpcUrl('http://127.0.0.1:8899', undefined), 'http://127.0.0.1:8899');
    assert.throws(() => resolveRpcUrl('/sol/rpc', undefined), /page origin/);
});

test('createChain: every call of the page goes to the proxy as plain JSON-RPC over HTTP', async () => {
    const seen = [];
    const fetch = async (url, init) => {
        const body = JSON.parse(init.body);
        seen.push({url: String(url), method: body.method, params: body.params});
        const result = body.method === 'getGenesisHash' ? DEVNET_GENESIS
            : body.method === 'getBalance' ? {context: {slot: 1}, value: 42}
                : body.method === 'getSignatureStatuses' ? {context: {slot: 1}, value: [{slot: 1, confirmations: null, err: null, confirmationStatus: 'confirmed'}]}
                    : body.method === 'sendTransaction' ? '5'.repeat(88) : null;
        return new Response(JSON.stringify({jsonrpc: '2.0', id: body.id, result}), {status: 200, headers: {'Content-Type': 'application/json'}});
    };
    const chain = createChain({rpc: '/sol/rpc', programId: PROGRAM, cluster: 'devnet', fetch, base: 'https://solana.flovatar.com/builder/fub'});
    await chain.assert();
    assert.equal(await chain.conn.getBalance(chain.program), 42);
    const sig = await chain.sendSigned(new Uint8Array(200));
    assert.equal(sig, '5'.repeat(88));
    assert.deepEqual(seen.map((s) => s.method), ['getGenesisHash', 'getBalance', 'sendTransaction', 'getSignatureStatuses']);
    assert.ok(seen.every((s) => s.url === 'https://solana.flovatar.com/sol/rpc'), JSON.stringify(seen.map((s) => s.url)));
    // the proxy only takes base64 transactions (RpcProxy::transaction)
    assert.equal(seen[2].params[1].encoding, 'base64');
});
