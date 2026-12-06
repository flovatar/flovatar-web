{{--
    Desiglicious assistant panel (docs/SOLFUB-ASSISTANT.md). Include inside the solfubStudio scope, within the open-draft
    template:  @include('solfub.partials.assistant')
    Renders NOTHING unless App\Support\SolFubAssistant::visible() (devnet, this host, grants on, approved API URL).
    Uses the studio's already connected wallet; the Desiglicious token and the draft grant never reach the DOM.
--}}
@if (\App\Support\SolFubAssistant::visible())
@once
<style>
    /* a bounded, scrollable item of the studio's flex column (.fub-shell_options); static below 1024 px like the column */
    .fub-shell .sf-assistant { position: relative; flex: 0 1 auto; min-height: 0; max-height: 55%; height: auto; display: flex; }
    .fub-shell .sf-assistant .widget-content { height: auto; overflow-y: auto; overscroll-behavior: contain; padding: 10px 14px; width: 100%; }
    .fub-shell .sf-assistant_head { display: flex; align-items: center; justify-content: space-between; gap: 8px; width: 100%; background: none; border: 0; padding: 0; color: inherit; cursor: pointer; text-align: left; }
    .fub-shell .sf-assistant_head h3 { margin: 0; }
    .fub-shell .sf-assistant_block { margin-top: 12px; }
    .fub-shell .sf-assistant textarea { width: 100%; min-height: 64px; }
    .fub-shell .sf-assistant dl { display: grid; grid-template-columns: max-content minmax(0, 1fr); gap: 2px 10px; margin: 8px 0; font-size: 13px; }
    .fub-shell .sf-assistant dd { margin: 0; overflow-wrap: anywhere; }
    @media (max-width: 1023px) { .fub-shell .sf-assistant { max-height: none; margin: 7px 0; } }
</style>
@endonce
<div class="widget-frame sf-assistant" x-data="solfubAssistant(@js(\App\Support\SolFubAssistant::bootstrap()))"
     x-effect="assistantSync(wallet, signedIn, d && d.id)" @solfub-assistant-done="load()" data-solfub="assistant">
    <div class="widget-content">
        <button type="button" class="sf-assistant_head" @click="asOpen = !asOpen" :aria-expanded="asOpen" data-solfub="assistant-toggle">
            <h3>Design assistant <span class="fub-badge">Desiglicious · devnet</span></h3><span aria-hidden="true" x-text="asOpen ? '▾' : '▸'"></span>
        </button>
        <p class="isl-error" x-show="as.refusal" x-text="as.refusal" role="alert" data-solfub="assistant-refusal"></p>

        <template x-if="as.ready">
            <div x-show="asOpen">
                <div x-show="!as.authed">
                    <p class="muted">Sign in to Desiglicious with the wallet you are using here (a free signature, no transaction).</p>
                    <button type="button" class="fub-btn" @click="asSignIn()" :disabled="!!asBusy || !wallet" data-solfub="assistant-sign-in">Sign in to the assistant</button>
                </div>

                <div x-show="as.authed" data-solfub="assistant-authed">
                    <p>
                        <span x-text="'Signed in as ' + asShort(as.address)"></span>
                        · Tank <strong x-text="as.balance === null ? '—' : as.balance + ' Đ'" data-solfub="assistant-balance"></strong>
                        <button type="button" class="isl-link" @click="asSignOut()">Sign out</button>
                    </p>

                    {{-- draft access + one run --}}
                    <div class="sf-assistant_block">
                        <p x-show="!as.grantActive" class="muted">Let the assistant edit layers and items of this draft (sketch only; it can never commit, publish, mint or spend).</p>
                        <button type="button" class="fub-btn alt" x-show="!as.grantActive" @click="asAllow()" :disabled="!!asBusy" data-solfub="assistant-allow">Allow on this draft</button>
                        <template x-if="as.grantActive">
                            <div>
                                <p class="muted" x-text="'Access to this draft until ' + asWhen(as.grantExpires) + '.'"></p>
                                <label>What should it do?
                                    <textarea maxlength="2000" x-model="asPrompt" :disabled="as.runUsed" data-solfub="assistant-prompt"></textarea>
                                </label>
                                <div class="fub-row">
                                    <select x-model="asLevel" :disabled="as.runUsed" aria-label="Level"><template x-for="l in as.levels" :key="l.key"><option :value="l.key" x-text="l.name"></option></template></select>
                                    <button type="button" class="fub-btn" @click="asRun()" :disabled="!!asBusy || as.runUsed || !asPrompt.trim()" data-solfub="assistant-run">Run once</button>
                                    <button type="button" class="fub-btn alt" @click="asRevoke()" :disabled="!!asBusy" data-solfub="assistant-revoke">Revoke</button>
                                </div>
                                <p class="muted" x-show="as.runUsed && !asBusy">One run per access. Allow again for another run.</p>
                            </div>
                        </template>
                        <template x-if="as.run">
                            <div data-solfub="assistant-run-result">
                                <p x-text="'Run: ' + as.run.status + (as.run.charged !== undefined ? ', burned ' + as.run.charged + ' Đ' : '')"></p>
                                <p class="muted" x-show="as.run.reply" x-text="as.run.reply"></p>
                            </div>
                        </template>
                    </div>

                    {{-- tank refill: burn ĐUST on devnet --}}
                    <div class="sf-assistant_block">
                        <h4>Refill the tank</h4>
                        <div class="fub-row" x-show="!as.plan">
                            <input type="number" class="fub-input" step="1" :min="as.refill.min" :max="as.refill.max" x-model.number="asAmount" aria-label="ĐUST to burn" data-solfub="assistant-amount">
                            <button type="button" class="fub-btn alt" @click="asPrepare()" :disabled="!!asBusy" data-solfub="assistant-prepare">Prepare refill</button>
                        </div>
                        <template x-if="as.plan && as.simulated">
                            <div class="sf-assistant_confirm" data-solfub="assistant-confirm">
                                <dl>
                                    <dt>Burn</dt><dd x-text="as.plan.amount + ' ĐUST (' + as.plan.baseUnits + ' base units)'"></dd>
                                    <dt>Wallet</dt><dd x-text="as.plan.owner"></dd>
                                    <dt>ĐUST account</dt><dd x-text="as.plan.tokenAccount"></dd>
                                    <dt>Program</dt><dd x-text="as.plan.program"></dd>
                                    <dt>Mint</dt><dd x-text="as.plan.mint"></dd>
                                    <dt>Reference</dt><dd x-text="as.plan.ref"></dd>
                                    <dt>Expires</dt><dd x-text="new Date(as.plan.expiresAt).toLocaleString()"></dd>
                                </dl>
                                <label><input type="checkbox" x-model="asAck" data-solfub="assistant-ack"> <span x-text="'I want to burn ' + as.plan.amount + ' ĐUST on Solana devnet to refill my Desiglicious tank. Burns are final.'"></span></label>
                                <div class="fub-row">
                                    <button type="button" class="fub-btn" @click="asApprove()" :disabled="!!asBusy || !asAck" data-solfub="assistant-approve">Approve in wallet</button>
                                    <button type="button" class="fub-btn alt" @click="asCancel()" :disabled="!!asBusy">Cancel</button>
                                </div>
                            </div>
                        </template>
                        <ul class="sf-assistant_checks muted" x-show="as.planChecks.some((c) => !c.ok)">
                            <template x-for="c in as.planChecks.filter((c) => !c.ok)" :key="c.name"><li x-text="'✗ ' + c.name"></li></template>
                        </ul>
                        <p class="muted" x-show="as.refillStatus" x-text="as.refillStatus" data-solfub="assistant-refill-status"></p>
                        <button type="button" class="fub-btn alt" x-show="as.signature && !asBusy" @click="asCreditAgain()" data-solfub="assistant-credit-again">Credit again (same signature)</button>
                    </div>
                </div>
            </div>
        </template>

        <p class="muted" x-show="asBusy" x-text="asBusy"></p>
        <p class="muted" x-show="asNote" x-text="asNote" data-solfub="assistant-note"></p>
        <p class="isl-error" x-show="asError" x-text="asError" role="alert" data-solfub="assistant-error"></p>
    </div>
</div>
@endif
