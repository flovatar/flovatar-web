// The site's Solana FUB studio API (routes/solfub.php) for the signed-in wallet. Same method names as the demo
// backend in ./mock.mjs so the page code is identical in ?mock=1.
const csrf = () => (document.querySelector('meta[name="csrf-token"]') || {}).content || '';

async function call(method, url, body, isForm = false) {
    const opts = {method, credentials: 'same-origin', headers: {Accept: 'application/json', 'X-CSRF-TOKEN': csrf(), 'X-Requested-With': 'XMLHttpRequest'}};
    if (body !== undefined && body !== null) {
        if (isForm) { opts.body = body; } else { opts.headers['Content-Type'] = 'application/json'; opts.body = JSON.stringify(body); }
    }
    const res = await fetch(url, opts);
    let data = null;
    try { data = await res.json(); } catch (e) { data = null; }
    if (!res.ok) {
        const msg = data && data.errors ? Object.values(data.errors).flat().join(' ') : (data && data.message) || ('Request failed (' + res.status + ')');
        const e = new Error(msg);
        e.status = res.status;
        throw e;
    }
    return data;
}

export function createApi(base = '/api/solfub') {
    const d = (id) => base + '/drafts/' + id;
    return {
        me: () => call('GET', base + '/auth/me'),
        challenge: (address) => call('POST', base + '/auth/challenge', {address}),
        verify: (address, signature) => call('POST', base + '/auth/verify', {address, signature}),
        logout: () => call('POST', base + '/auth/logout', {}),
        drafts: () => call('GET', base + '/drafts'),
        create: (name) => call('POST', base + '/drafts', {name}),
        show: (id) => call('GET', d(id)),
        patch: (id, patch) => call('PATCH', d(id), patch),
        addLayer: (id, l) => call('POST', d(id) + '/layers', l),
        reorder: (id, keys) => call('POST', d(id) + '/layers/reorder', {keys}),
        updateLayer: (id, key, patch) => call('PATCH', d(id) + '/layers/' + encodeURIComponent(key), patch),
        deleteLayer: (id, key) => call('DELETE', d(id) + '/layers/' + encodeURIComponent(key) + '?confirm=1'),
        async saveItem(id, form, file) {
            const fields = {layer: form.layer, name: form.name, description: form.description || '', rarity: form.rarity || 'common', price: Number(form.price),
                max_mint: Number(form.max_mint || 0), curve_bps: Number(form.curve_bps || 0), price_cap: Number(form.price_cap || 0), large: form.large ? 1 : 0};
            if (form.id) {
                let snap = await call('PATCH', d(id) + '/items/' + form.id, fields);
                if (file) { const fd = new FormData(); fd.append('file', file); fd.append('large', form.large ? '1' : '0'); snap = (await call('POST', d(id) + '/items/' + form.id + '/svg', fd, true)).draft; }
                return snap;
            }
            const fd = new FormData();
            Object.entries(fields).forEach(([k, v]) => fd.append(k, String(v)));
            if (file) { fd.append('file', file); }
            return (await call('POST', d(id) + '/items', fd, true)).draft;
        },
        deleteItem: (id, itemId) => call('DELETE', d(id) + '/items/' + itemId + '?confirm=1'),
        destroy: (id) => call('DELETE', d(id) + '?confirm=1'),
        linkCommit: (id, {fub, signature}) => call('POST', d(id) + '/commit', {fub, signature}),
        requestSync: (id) => call('POST', d(id) + '/sync', {}),
        linkPublish: (id, {signature}) => call('POST', d(id) + '/published', {signature}),
        linkAdditions: (id) => call('POST', d(id) + '/additions', {}),
        meta: (fub) => fetch('/api/solfub/meta/' + fub, {headers: {Accept: 'application/json'}}).then((r) => (r.ok ? r.json() : null)).catch(() => null),
    };
}
