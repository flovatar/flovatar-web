{{--
    Flow host → Solana links (App\Support\FlowCrosslinks, SOLANA_FLOW_CROSSLINKS; docs/SOLANA-SITE.md §Flow host). Only
    included on the Flow host with the flag on (layouts/guest), so with it off every Flow page is byte-identical.
     - showroom pages: cards of items that crossed get "Moved to Solana →" and link to the Solana item page (one batched
       /api/crosslinks/moved call per render, from the sol_assets index; no per-card chain read);
     - collection pages: "On Solana: N items → see them" for the Solana wallets this Flow address sent items to through
       the Portal (/api/crosslinks/linked/{0x…}).
--}}
<style>
    .xc-card { position: relative; }
    .xc-moved { position: absolute; top: 8px; left: 8px; z-index: 2; padding: 4px 10px 3px; background: #9945ff; color: #fff; font: 700 12px/1.2 system-ui, sans-serif; letter-spacing: .02em; border-radius: 999px; box-shadow: 0 2px 0 rgba(0, 0, 0, .35); pointer-events: none; }
    .xc-card.xc-card--moved img { opacity: .72; }
    .xc-wrap { max-width: 1280px; margin: 18px auto 0; padding: 0 30px; box-sizing: border-box; }
    .xc-box { display: flex; flex-wrap: wrap; align-items: center; gap: 8px 18px; padding: 14px 18px; border: 2px solid #9945ff; border-radius: 10px; background: rgba(153, 69, 255, .1); font-size: 16px; }
    .xc-box b { font-weight: 700; }
    .xc-box .xc-addr { font-family: ui-monospace, SFMono-Regular, Menlo, monospace; font-size: 14px; }
    .xc-box a { font-weight: 700; color: #b98aff; text-decoration: underline; }
    @media (max-width: 767px) { .xc-wrap { padding: 0 14px; } }
</style>
<script>
    (function () {
        var KINDS = {flovatars: 'flovatar', flobots: 'flobot', components: 'flobit', collectibles: 'collectible'};
        var ITEM = /^\/(flovatars|flobots|components|collectibles)\/(\d{1,20})(\/|$)/;
        var seen = {}; // kind:id -> url | false
        var pending = {};
        var queued = false;

        function cards() {
            return document.querySelectorAll('a[href].card, .flovatar-card-list a[href], [data-xc-cards] a[href]');
        }
        function decorate() {
            var list = cards();
            for (var i = 0; i < list.length; i++) {
                var a = list[i];
                if (a.hasAttribute('data-xc-moved')) { continue; }
                var m = ITEM.exec(a.pathname || '');
                if (!m || a.host !== location.host) { continue; }
                var key = KINDS[m[1]] + ':' + m[2];
                var url = seen[key];
                if (url) {
                    a.setAttribute('data-xc-moved', '');
                    a.classList.add('xc-card', 'xc-card--moved');
                    a.href = url;
                    var b = document.createElement('span');
                    b.className = 'xc-moved';
                    b.textContent = 'Moved to Solana \u2192';
                    a.appendChild(b);
                } else if (url === undefined) {
                    (pending[KINDS[m[1]]] = pending[KINDS[m[1]]] || {})[m[2]] = 1;
                }
            }
            Object.keys(pending).forEach(function (kind) {
                var ids = Object.keys(pending[kind]).slice(0, 200);
                delete pending[kind];
                ids.forEach(function (id) { seen[kind + ':' + id] = null; }); // in flight
                fetch('/api/crosslinks/moved?kind=' + kind + '&ids=' + ids.join(','), {headers: {Accept: 'application/json'}})
                    .then(function (r) { return r.ok ? r.json() : {moved: {}}; })
                    .then(function (d) {
                        ids.forEach(function (id) { seen[kind + ':' + id] = (d.moved && d.moved[id]) || false; });
                        decorate();
                    })
                    .catch(function () { ids.forEach(function (id) { seen[kind + ':' + id] = false; }); });
            });
        }
        function schedule() {
            if (queued) { return; }
            queued = true;
            Promise.resolve().then(function () { queued = false; decorate(); });
        }

        function flowAddress() {
            if (window.HEADLESS_ROUTE && /^0x[0-9a-f]{16}$/i.test(window.HEADLESS_ROUTE.address || '')) { return window.HEADLESS_ROUTE.address.toLowerCase(); }
            var el = document.querySelector('[x-data^="collectionData("]');
            var m = el && /collectionData\('(0x[0-9a-fA-F]{16})'/.exec(el.getAttribute('x-data'));
            return m ? m[1].toLowerCase() : null;
        }
        function collectionBox() {
            var host = document.querySelector('[x-data^="collectionData("]');
            var flow = host && flowAddress();
            if (!flow) { return; }
            fetch('/api/crosslinks/linked/' + flow, {headers: {Accept: 'application/json'}})
                .then(function (r) { return r.ok ? r.json() : {wallets: []}; })
                .then(function (d) {
                    var ws = d.wallets || [];
                    if (!ws.length) { return; }
                    var wrap = document.createElement('div');
                    wrap.className = 'xc-wrap';
                    var box = document.createElement('div');
                    box.className = 'xc-box';
                    box.setAttribute('data-xc-linked', ws.length);
                    var total = ws.reduce(function (a, w) { return a + w.items; }, 0);
                    var head = document.createElement('span');
                    head.innerHTML = '<span aria-hidden="true">\u25C6</span> On Solana: <b></b>';
                    head.querySelector('b').textContent = total + (total === 1 ? ' item' : ' items');
                    box.appendChild(head);
                    ws.forEach(function (w) {
                        var a = document.createElement('a');
                        a.href = w.url;
                        a.title = w.address;
                        a.setAttribute('data-xc-wallet', w.address);
                        a.innerHTML = '<span class="xc-addr"></span> <span class="xc-n"></span> \u2192';
                        a.querySelector('.xc-addr').textContent = w.address.slice(0, 4) + '\u2026' + w.address.slice(-4);
                        a.querySelector('.xc-n').textContent = ws.length > 1 ? '(' + w.items + ')' : 'see them';
                        box.appendChild(a);
                    });
                    wrap.appendChild(box);
                    host.parentNode.insertBefore(wrap, host);
                })
                .catch(function () {});
        }

        function start() {
            if (/^\/(showroom|explore)(\/|$)/.test(location.pathname)) {
                new MutationObserver(schedule).observe(document.body, {childList: true, subtree: true});
                schedule();
            }
            if (/^\/collection\//.test(location.pathname)) { collectionBox(); }
        }
        if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', start); } else { start(); }
    })();
</script>
