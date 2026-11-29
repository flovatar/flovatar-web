// Avatar overlay tool (App\Support\Takeover, PFP_TOOL_MODE). Standalone script /fx/j.js loaded only by the tool page.
// Pick a Flovatar by id (or one of the connected wallet's — read only, never a wallet prompt), compose its on-chain SVG
// (same-origin /api/image/{id}) with the overlay image from the runtime config on a <canvas>, download PNGs.
// Nothing is uploaded or stored; no server work besides the two cached GETs.
import { composeLayout, withSize } from './pfp-core.mjs';

(function () {
    const mount = document.querySelector('[data-pfp-tool]');
    if (!mount || mount.__ready) return;
    mount.__ready = true;
    const cfgUrl = mount.getAttribute('data-config') || '/api/v2/takeover';
    const $ = (s) => mount.querySelector(s);
    const ui = {
        title: $('[data-title]'), intro: $('[data-intro]'), form: $('form'), input: $('input[name=id]'), status: $('[data-status]'),
        canvas: $('canvas'), dl1: $('[data-dl="square"]'), dl2: $('[data-dl="portrait"]'), mine: $('[data-mine]'), list: $('[data-mine-list]'),
        note: $('[data-placeholder]'),
    };
    let tool = null;
    let avatar = null; // HTMLImageElement of the current Flovatar
    let overlay = null; // HTMLImageElement of the overlay (or null = placeholder)
    let currentId = null;

    const say = (t, err) => { ui.status.textContent = t || ''; ui.status.classList.toggle('err', !!err); };

    function loadImage(url) {
        return new Promise((resolve, reject) => {
            const img = new Image();
            img.decoding = 'async';
            img.onload = () => resolve(img);
            img.onerror = () => reject(new Error('image'));
            img.src = url;
        });
    }

    // SVG text → same-origin blob image (no canvas taint; <img> sandbox: no scripts, no external loads)
    async function svgImage(url) {
        const r = await fetch(url, { credentials: 'same-origin' });
        if (!r.ok) throw new Error(r.status === 404 ? 'notfound' : 'http');
        const text = await r.text();
        const blob = new Blob([withSize(text, 3000)], { type: 'image/svg+xml' });
        const obj = URL.createObjectURL(blob);
        try { return await loadImage(obj); } finally { setTimeout(() => URL.revokeObjectURL(obj), 1000); }
    }

    async function blobImage(url) {
        if (/\.svg(\?|$)/.test(url)) return svgImage(url);
        const r = await fetch(url, { credentials: 'same-origin' });
        if (!r.ok) throw new Error('http');
        const obj = URL.createObjectURL(await r.blob());
        try { return await loadImage(obj); } finally { setTimeout(() => URL.revokeObjectURL(obj), 1000); }
    }

    function drawPlaceholderOverlay(ctx, x, y, s) {
        // clearly a placeholder: dashed outline + label (replaced by the real overlay from the runtime config)
        const u = s / 3000;
        ctx.save();
        ctx.translate(x, y);
        ctx.fillStyle = 'rgba(255,255,255,.55)';
        ctx.strokeStyle = '#EF2AC1';
        ctx.lineWidth = 14 * u;
        ctx.setLineDash([40 * u, 28 * u]);
        ctx.beginPath();
        ctx.ellipse(1500 * u, 1330 * u, 560 * u, 660 * u, 0, 0, Math.PI * 2);
        ctx.fill();
        ctx.stroke();
        ctx.setLineDash([]);
        ctx.fillStyle = '#180830';
        ctx.font = `${Math.round(110 * u)}px Staatliches, 'Arial Narrow', sans-serif`;
        ctx.textAlign = 'center';
        ctx.fillText('PLACEHOLDER', 1500 * u, 1360 * u);
        ctx.restore();
    }

    function draw(canvas, w, h) {
        const ctx = canvas.getContext('2d');
        canvas.width = w;
        canvas.height = h;
        const L = composeLayout(w, h);
        ctx.fillStyle = '#180830';
        ctx.fillRect(0, 0, w, h);
        if (L.scanlines) {
            ctx.fillStyle = 'rgba(255,255,255,.035)';
            for (let yy = 0; yy < h; yy += 6) ctx.fillRect(0, yy, w, 2);
        }
        if (avatar) ctx.drawImage(avatar, L.ax, L.ay, L.as, L.as);
        if (overlay) ctx.drawImage(overlay, L.ax, L.ay, L.as, L.as);
        else if (avatar) drawPlaceholderOverlay(ctx, L.ax, L.ay, L.as);
        const tag = (tool && tool.tag) || (location.host + location.pathname.replace(/\/+$/, ''));
        ctx.textBaseline = 'middle';
        if (L.band) {
            ctx.fillStyle = '#FCEB4F';
            ctx.font = `${L.tagSize}px Staatliches, 'Arial Narrow', sans-serif`;
            ctx.textAlign = 'center';
            ctx.fillText(tag, w / 2, L.tagY);
        } else {
            ctx.font = `${L.tagSize}px Staatliches, 'Arial Narrow', sans-serif`;
            const tw = ctx.measureText(tag).width;
            const padX = L.tagSize * 0.6;
            const bw = tw + padX * 2;
            const bh = L.tagSize * 1.5;
            const bx = w - bw - L.margin;
            const by = h - bh - L.margin;
            ctx.fillStyle = 'rgba(24,8,48,.78)';
            if (ctx.roundRect) { ctx.beginPath(); ctx.roundRect(bx, by, bw, bh, bh / 2); ctx.fill(); } else ctx.fillRect(bx, by, bw, bh);
            ctx.fillStyle = '#FCEB4F';
            ctx.textAlign = 'center';
            ctx.fillText(tag, bx + bw / 2, by + bh / 2 + 1);
        }
    }

    function refresh() {
        draw(ui.canvas, 1080, 1080);
        const ready = !!avatar;
        ui.dl1.disabled = !ready;
        ui.dl2.disabled = !ready;
    }

    function download(kind) {
        if (!avatar) return;
        const c = document.createElement('canvas');
        const [w, h] = kind === 'portrait' ? [1080, 1350] : [1080, 1080];
        draw(c, w, h);
        c.toBlob((blob) => {
            if (!blob) { say('Your browser could not create the image.', true); return; }
            const a = document.createElement('a');
            a.href = URL.createObjectURL(blob);
            a.download = `flovatar-${currentId}-${w}x${h}.png`;
            document.body.appendChild(a);
            a.click();
            setTimeout(() => { URL.revokeObjectURL(a.href); a.remove(); }, 2000);
        }, 'image/png');
    }

    async function show(id) {
        id = String(id || '').trim().replace(/^#/, '');
        if (!/^\d{1,6}$/.test(id)) { say((tool && tool.labels && tool.labels.invalid) || 'Enter a Flovatar number.', true); return; }
        say((tool && tool.labels && tool.labels.loading) || 'Loading…');
        try {
            avatar = await svgImage('/api/image/' + id);
            currentId = id;
            say('');
            refresh();
            if (history.replaceState) history.replaceState(null, '', '#' + id);
        } catch (e) {
            avatar = null;
            refresh();
            say(e.message === 'notfound' ? ((tool && tool.labels && tool.labels.notfound) || 'No Flovatar with this number.') : 'Could not load this Flovatar. Try again.', true);
        }
    }

    // connected wallet (read only): FCL's stored session, never a prompt
    async function mine() {
        try {
            if (!window.fcl || !window.fcl.currentUser) return;
            const u = await window.fcl.currentUser().snapshot();
            const addr = u && u.loggedIn && u.addr;
            if (!addr || !/^0x[0-9a-f]{16}$/.test(addr) || ui.list.getAttribute('data-addr') === addr) return;
            ui.list.setAttribute('data-addr', addr);
            const r = await fetch('/api/flovatars/' + addr, { credentials: 'same-origin', headers: { Accept: 'application/json' } });
            if (!r.ok) return;
            const page = await r.json();
            const ids = ((page && page.data) || []).map((f) => f.flow_id).filter((x) => x != null).slice(0, 60);
            ui.list.textContent = '';
            ids.forEach((fid) => {
                const b = document.createElement('button');
                b.type = 'button';
                b.className = 'pfp-chip';
                b.textContent = '#' + fid;
                b.addEventListener('click', () => { ui.input.value = fid; show(fid); });
                ui.list.appendChild(b);
            });
            ui.mine.hidden = ids.length === 0;
        } catch (e) { /* optional */ }
    }

    async function init() {
        try {
            const at = new URLSearchParams(location.search).get('tk_at'); // preview (stealth testers only, server side)
            const url = cfgUrl + (at && /^[0-9TZ:.+-]{10,30}$/.test(at) ? (cfgUrl.includes('?') ? '&' : '?') + 'at=' + encodeURIComponent(at) : '');
            const r = await fetch(url, { credentials: 'same-origin', headers: { Accept: 'application/json' } });
            const data = r.ok ? await r.json() : null;
            tool = data && data.tool;
        } catch (e) { tool = null; }
        if (!tool) { say('Not available right now.', true); return; }
        if (tool.title) ui.title.textContent = tool.title;
        if (tool.intro) ui.intro.textContent = tool.intro;
        const lb = tool.labels || {};
        if (lb.square) ui.dl1.textContent = lb.square;
        if (lb.portrait) ui.dl2.textContent = lb.portrait;
        if (lb.show) ui.form.querySelector('button').textContent = lb.show;
        if (tool.overlay) {
            try { overlay = await blobImage(tool.overlay); } catch (e) { overlay = null; }
        }
        ui.note.hidden = !!overlay;
        try { await document.fonts.load('60px Staatliches'); } catch (e) { /* fallback font */ }
        ui.form.addEventListener('submit', (e) => { e.preventDefault(); show(ui.input.value); });
        ui.dl1.addEventListener('click', () => download('square'));
        ui.dl2.addEventListener('click', () => download('portrait'));
        const fromHash = (location.hash || '').replace('#', '');
        const start = /^\d{1,6}$/.test(fromHash) ? fromHash : (ui.input.value || '');
        if (start) { ui.input.value = start; show(start); } else refresh();
        mine();
        setTimeout(mine, 2500);
        window.addEventListener('user-loaded', () => setTimeout(mine, 300));
    }

    init();
})();
