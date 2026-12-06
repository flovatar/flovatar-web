// Local HTTP fronts for the hermetic fakes (127.0.0.1 only): fake devnet RPC + fake Desiglicious API with CORS for ONE
// studio origin. The fake Desiglicious checks grants against the REAL FUB site (/api/solfub-tools/grant, server token
// + X-Fub-Grant) and its stub "run" makes one real tool call (add a layer) on that draft. docs/SOLFUB-ASSISTANT.md.
import http from 'node:http';
import {createFakeDesiglicious} from './fake-desiglicious.mjs';
import {createFakeChain} from './fake-rpc.mjs';

const readBody = (req) => new Promise((ok) => { let s = ''; req.on('data', (c) => { s += c; }); req.on('end', () => ok(s)); });
const listen = (srv) => new Promise((ok) => srv.listen(0, '127.0.0.1', () => ok(srv.address().port)));

/** server-to-server call to the FUB site (Laravel on 127.0.0.1, Host = the Solana FUB host) */
export function fubTool({port, host, token}, method, path, grant, body) {
    return new Promise((ok, fail) => {
        const data = body === undefined ? null : JSON.stringify(body);
        const req = http.request({host: '127.0.0.1', port, method, path: '/api/solfub-tools' + path, headers: {Host: host + ':' + port, Accept: 'application/json', Authorization: 'Bearer ' + token, 'X-Fub-Grant': grant,
            ...(data ? {'Content-Type': 'application/json', 'Content-Length': Buffer.byteLength(data)} : {})}}, (res) => {
            let s = ''; res.on('data', (c) => { s += c; }); res.on('end', () => { let j = null; try { j = JSON.parse(s); } catch (e) { /* */ } ok({status: res.statusCode, json: j}); });
        });
        req.on('error', fail);
        if (data) { req.write(data); }
        req.end();
    });
}

/** opts = {studioOrigin, siwsDomain, fub: {port, host, token}} */
export async function startServers(opts) {
    const chain = createFakeChain();
    const tamper = {};
    const toolCalls = [];
    const desig = createFakeDesiglicious({
        siwsDomain: opts.siwsDomain, siwsUri: opts.studioOrigin, chain, tamper,
        verifyGrant: async (grant) => {
            const r = await fubTool(opts.fub, 'GET', '/grant', grant);
            toolCalls.push('GET /grant ' + r.status);
            return r.status === 200 ? {ok: true, ...r.json} : {ok: false};
        },
        onRun: async (c) => {
            const r = await fubTool(opts.fub, 'POST', '/layers', c.grant, {name: 'Hats by assistant', required: false});
            toolCalls.push('POST /layers ' + r.status);
            return r.status;
        },
    });

    const rpc = http.createServer(async (req, res) => {
        res.setHeader('Access-Control-Allow-Origin', '*');
        res.setHeader('Access-Control-Allow-Headers', 'Content-Type, solana-client');
        if (req.method === 'OPTIONS') { res.writeHead(204); res.end(); return; }
        const r = await chain.fetch('', {body: await readBody(req)});
        res.writeHead(200, {'Content-Type': 'application/json'});
        res.end(await r.text());
    });

    const api = http.createServer(async (req, res) => {
        const origin = req.headers.origin || '';
        if (origin === opts.studioOrigin) {
            res.setHeader('Access-Control-Allow-Origin', origin);
            res.setHeader('Access-Control-Allow-Headers', 'Authorization, Content-Type, Accept');
            res.setHeader('Access-Control-Allow-Methods', 'GET, POST, DELETE');
            res.setHeader('Vary', 'Origin');
        }
        if (req.method === 'OPTIONS') { res.writeHead(204); res.end(); return; }
        const url = new URL(req.url, 'http://x');
        if (url.pathname === '/__control' && !origin) { // test driver only (no browser Origin)
            const b = JSON.parse((await readBody(req)) || '{}');
            for (const k of Object.keys(tamper)) { delete tamper[k]; }
            if (b.tamper === 'domain') { tamper.siws = (f) => { f.domain = 'evil.example'; }; }
            res.writeHead(200, {'Content-Type': 'application/json'}); res.end(JSON.stringify({ok: true, log: desig.log, toolCalls, tokens: desig.tokens.size})); return;
        }
        if (!url.pathname.startsWith('/api/v1/')) { res.writeHead(404); res.end(); return; }
        if (origin && origin !== opts.studioOrigin) { res.writeHead(403, {'Content-Type': 'application/json'}); res.end('{"message":"origin not allowed"}'); return; }
        const raw = await readBody(req);
        const [status, body] = await desig.handle(req.method, url.pathname.slice('/api/v1'.length), req.headers, raw ? JSON.parse(raw) : {});
        res.writeHead(status, {'Content-Type': 'application/json', 'Cache-Control': 'no-store'});
        res.end(JSON.stringify(body));
    });

    const rpcPort = await listen(rpc);
    const apiPort = await listen(api);
    return {chain, desig, toolCalls, rpcPort, apiPort, close: () => { rpc.close(); api.close(); }};
}
