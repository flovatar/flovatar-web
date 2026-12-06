// Alpine component for the Desiglicious assistant panel (resources/views/solfub/partials/assistant.blade.php).
// Registered by resources/js/solfub/index.js with the studio's own wallet + chain accessors; it is nested inside the
// solfubStudio scope and receives the studio's wallet / session / draft through x-effect="assistantSync(...)".
// Only public state lives here; the bearer token and the grant stay inside ./session.mjs.
import {createAssistant} from './session.mjs';
import {formatDust} from './core.mjs';

let csrfToken = null;
const csrf = async () => csrfToken || (csrfToken = (await (await fetch('/csrf-token?t=' + Date.now(), {credentials: 'same-origin', cache: 'no-store', headers: {Accept: 'application/json'}})).json()).token);

/**
 * @param {object} boot  SolFubAssistant::bootstrap() (public: API base/origin, site host, cluster)
 * @param {object} deps  {walletFor, chain, mock}
 */
export function solfubAssistant(boot, deps) {
    let session = null;
    return {
        as: {ready: false, refusal: '', bootChecks: [], metaChecks: [], authed: false, address: null, balance: null, levels: [], refill: {min: 100, max: 10000000},
            grantActive: false, grantExpires: null, runUsed: false, run: null, plan: null, planChecks: [], simulated: false, signature: null, refillStatus: '', credit: null},
        asBusy: '', asError: '', asNote: '', asPrompt: '', asLevel: '', asAmount: 100, asAck: false, asOpen: false,
        formatDust,

        init() {
            if (deps.mock) { this.as.refusal = 'The assistant is not available in the demo.'; return; }
            session = createAssistant({
                boot, walletFor: deps.walletFor, chain: deps.chain, csrf,
                page: {origin: window.location.origin, host: window.location.host, cluster: (window.SOLFUB || {}).cluster, programId: (window.SOLFUB || {}).programId},
                onState: (s) => { this.as = s; if (!this.asLevel && s.levels.length) { this.asLevel = s.levels[0].key; } if (s.refill && this.asAmount < s.refill.min) { this.asAmount = s.refill.min; } },
            });
            session.start();
        },
        /** The draft view went away (wallet change, sign-out): drop the token + grant and end both server-side. */
        destroy() { if (session) { session.signOut(); session = null; } },
        /** x-effect hook: the studio's wallet, server session and open draft. */
        assistantSync(wallet, signedIn, draftId) {
            if (!session) { return; }
            const r = session.bind({walletId: wallet ? wallet.id : null, address: wallet ? wallet.address : null, signedIn: signedIn || null, draftId});
            if (r === 'cleared') { this.asAck = false; this.asNote = 'Your wallet changed: the assistant signed out and its draft access was dropped.'; }
            if (r === 'grant-cleared') { this.asNote = 'Another draft is open: the assistant access was dropped.'; }
        },
        async asDo(label, fn) {
            this.asBusy = label; this.asError = ''; this.asNote = '';
            try { return await fn(); } catch (e) { this.asError = (e && e.message ? e.message : 'Something went wrong').slice(0, 400); return null; } finally { this.asBusy = ''; }
        },
        asSignIn() { return this.asDo('Sign the message in your wallet (free, no transaction)…', () => session.signIn()); },
        asSignOut() { this.asAck = false; return session.signOut(); },
        asAllow() { return this.asDo('Allowing the assistant on this draft…', () => session.allowDraft()); },
        asRevoke() { return this.asDo('Revoking…', () => session.revokeDraft()); },
        asRun() {
            return this.asDo('The assistant is working…', async () => {
                await session.runOnce(this.asPrompt, this.asLevel);
                this.$dispatch('solfub-assistant-done');
            });
        },
        asPrepare() { this.asAck = false; return this.asDo('Preparing the refill…', () => session.prepareRefill(Number(this.asAmount))); },
        asCancel() { this.asAck = false; session.cancelRefill(); },
        asApprove() { const ok = this.asAck === true; this.asAck = false; return this.asDo('Refilling…', () => session.approveRefill(ok)); },
        asCreditAgain() { return this.asDo('Asking again…', () => session.creditAgain()); },
        asWhen(t) { return t ? new Date(t * 1000).toLocaleString() : ''; },
        asShort(a) { return a ? String(a).slice(0, 4) + '…' + String(a).slice(-4) : ''; },
    };
}
