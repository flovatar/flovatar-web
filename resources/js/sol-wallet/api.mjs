/**
 * /api/v2/auth/* on the Solana host (App\Http\Controllers\Api\V2\SolanaAuthController): SIWS nonce, login, me, logout.
 * Pages are edge-cacheable and carry no session or CSRF token: like resources/js/bootstrap.js, the first write fetches
 * a token from /csrf-token (which starts the session); a 419 refetches it and retries once.
 */
export function createAuthApi(base = '/api/v2/auth', {fetchImpl = (...a) => fetch(...a)} = {}) {
    let tokenPromise = null;
    const csrf = (force = false) => {
        if (force || !tokenPromise) {
            tokenPromise = fetchImpl('/csrf-token?t=' + Date.now(), {credentials: 'same-origin', headers: {Accept: 'application/json'}})
                .then((r) => r.json()).then((d) => (d && d.token) || '').catch(() => { tokenPromise = null; return ''; });
        }
        return tokenPromise;
    };
    async function call(method, url, body, retried = false) {
        const write = method !== 'GET';
        const opts = {method, credentials: 'same-origin', headers: {Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest'}};
        if (write) {
            opts.headers['X-CSRF-TOKEN'] = await csrf(retried);
            opts.headers['Content-Type'] = 'application/json';
            opts.body = JSON.stringify(body || {});
        }
        const res = await fetchImpl(url, opts);
        if (res.status === 419 && write && !retried) { return call(method, url, body, true); }
        let data = null;
        try { data = await res.json(); } catch (e) { data = null; }
        if (!res.ok) {
            const msg = data && data.errors ? Object.values(data.errors).flat().join(' ') : (data && data.message) || ('Request failed (' + res.status + ')');
            const e = new Error(msg);
            e.status = res.status;
            e.data = data;
            throw e;
        }
        return data;
    }
    return {
        nonce: (address) => call('GET', base + '/nonce?address=' + encodeURIComponent(address)),
        login: (address, signature) => call('POST', base + '/login', {address, signature}),
        me: () => call('GET', base + '/me'),
        logout: () => call('POST', base + '/logout', {}),
    };
}
