{{--
    Design assistant (Desiglicious) access for ONE draft (docs/SOLFUB-GRANTS.md). Include inside the studio's Alpine scope:
        @include('solfub.partials.tool-grant', ['draftExpr' => 'd && d.id', 'desigliciousUrl' => 'https://desiglicious.example/solana'])
    draftExpr       Alpine expression for the open draft's id (evaluated in the including scope)
    desigliciousUrl optional https URL of the Desiglicious studio page; without it the owner copies the grant by hand

    Secret handling: the grant comes from a same-origin POST body (no-store), sits only in this component's memory and a
    read-only field until "Done", is never logged or put in a query string, and reaches Desiglicious only as a URL
    FRAGMENT (#fub_draft=..&fub_grant=..; fragments are not sent to servers or in Referer) via window.open with
    noopener,noreferrer.
--}}
@php
    $toolGrantUrl = isset($desigliciousUrl) && is_string($desigliciousUrl) && preg_match('#^https://[^\s\#?]+$#', $desigliciousUrl) ? $desigliciousUrl : '';
@endphp
@once
<script>
window.solfubToolGrant = function (draftId, desigliciousUrl) {
    let csrf = null;
    const token = async () => csrf || (csrf = (await (await fetch('/csrf-token?t=' + Date.now(), {credentials: 'same-origin', cache: 'no-store', headers: {Accept: 'application/json'}})).json()).token);
    const call = async (method, path) => {
        const id = Number(draftId());
        if (!Number.isSafeInteger(id) || id < 1) { throw new Error('Open a draft first'); }
        const headers = {Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest'};
        if (method !== 'GET') { headers['X-CSRF-TOKEN'] = await token(); }
        const r = await fetch('/api/solfub/tool-grant/' + id + path, {method, headers, credentials: 'same-origin', cache: 'no-store', referrerPolicy: 'no-referrer'});
        const j = await r.json().catch(() => ({}));
        if (!r.ok) { throw new Error(j.message || ('Refused (' + r.status + ')')); }
        return j;
    };
    return {
        tg: {open: false, busy: false, error: '', active: false, expires: null, grant: '', draftId: null},
        tgUrl: desigliciousUrl || '',
        tgWhen(t) { return t ? new Date(t * 1000).toLocaleString() : ''; },
        async tgRun(fn) {
            this.tg.busy = true; this.tg.error = '';
            try { await fn(); } catch (e) { this.tg.error = (e && e.message) || 'Something went wrong'; } finally { this.tg.busy = false; }
        },
        tgStatus() { return this.tgRun(async () => { const j = await call('GET', ''); this.tg.active = !!j.active; this.tg.expires = j.expires; }); },
        tgShow() { this.tg.open = true; this.tg.grant = ''; this.tgStatus(); },
        tgClose() { this.tg.grant = ''; this.tg.open = false; },
        tgMint(refresh) {
            return this.tgRun(async () => {
                const j = await call('POST', refresh ? '/refresh' : '');
                this.tg.grant = j.grant; this.tg.draftId = j.draftId; this.tg.expires = j.expires; this.tg.active = true;
            });
        },
        tgRevoke() { return this.tgRun(async () => { const j = await call('DELETE', ''); this.tg.grant = ''; this.tg.active = !!j.active; this.tg.expires = j.expires; }); },
        async tgCopy() { try { await navigator.clipboard.writeText(this.tg.grant); } catch (e) { this.tg.error = 'Copy failed: select the field and copy it'; } },
        tgOpen() {
            if (!this.tgUrl || !this.tg.grant) { return; }
            const frag = new URLSearchParams({fub_chain: 'solana', fub_draft: String(this.tg.draftId), fub_grant: this.tg.grant}).toString();
            window.open(this.tgUrl + '#' + frag, '_blank', 'noopener,noreferrer');
        },
    };
};
</script>
@endonce
<div class="sf-tool-grant" x-data="solfubToolGrant(() => ({{ $draftExpr ?? 'null' }}), @js($toolGrantUrl))" data-solfub="tool-grant">
    <button type="button" class="fub-btn alt" @click="tgShow()" data-solfub="tool-grant-open">Design assistant access</button>
    <template x-if="tg.open">
        <div class="fub-modal" @keydown.escape.window="tgClose()">
            <div class="fub-modal_back" @click="tgClose()" aria-hidden="true"></div>
            <div class="fub-modal_box" role="dialog" aria-modal="true" aria-labelledby="sf-tg-title">
                <h3 id="sf-tg-title">Design assistant access</h3>
                <p class="muted">Lets Desiglicious edit layers and items of this draft only, while it is a sketch, for 12 hours. It can never commit, publish, mint or spend. Revoke any time.</p>
                <p x-show="tg.active && !tg.grant" x-text="'Access is on until ' + tgWhen(tg.expires) + '.'"></p>
                <p x-show="!tg.active && !tg.grant">Access is off.</p>
                <template x-if="tg.grant">
                    <div>
                        <p>Copy this into Desiglicious now: it is shown only once.</p>
                        <label class="muted">Draft <span x-text="tg.draftId"></span>, grant
                            <input type="text" class="fub-input" readonly autocomplete="off" spellcheck="false" :value="tg.grant" @focus="$event.target.select()" aria-label="Draft grant">
                        </label>
                        <div class="fub-row">
                            <button type="button" class="fub-btn alt" @click="tgCopy()">Copy grant</button>
                            <template x-if="tgUrl"><button type="button" class="fub-btn" @click="tgOpen()" data-solfub="tool-grant-handoff">Open in Desiglicious</button></template>
                        </div>
                    </div>
                </template>
                <p class="isl-error" x-show="tg.error" x-text="tg.error" role="alert"></p>
                <div class="fub-modal_actions">
                    <button type="button" class="fub-btn" x-show="!tg.active" :disabled="tg.busy" @click="tgMint(false)" data-solfub="tool-grant-create">Allow access</button>
                    <button type="button" class="fub-btn alt" x-show="tg.active" :disabled="tg.busy" @click="tgMint(true)">New grant (old one stops)</button>
                    <button type="button" class="fub-btn alt" x-show="tg.active" :disabled="tg.busy" @click="tgRevoke()" data-solfub="tool-grant-revoke">Revoke</button>
                    <button type="button" class="fub-btn alt" @click="tgClose()">Done</button>
                </div>
            </div>
        </div>
    </template>
</div>
