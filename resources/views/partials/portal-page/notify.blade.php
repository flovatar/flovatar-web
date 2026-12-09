{{-- "Get notified" form of flovatar.com/portal (tease, paused): POST /portal/notify through resources/js/portal-page.js
     (axios: CSRF token from /csrf-token, the page itself carries none: it is edge-cached). Honeypot `hp`. --}}
@php($inPair = $inPair ?? false)
@if(! $inPair)
    <section class="pp-sec pp-sec--band pp-sec--tight">
        <div class="pp-wrap pp-notify-solo">
@endif
            <div class="pp-panel pp-notify" id="notify">
                <h3 class="pp-h3 pp-h3--lg">Get a ping when it opens</h3>
                <form class="pp-form" data-pp-notify action="{{ route('portal.notify') }}" method="post"
                      data-msg-done="Done. Check your inbox to confirm, then we'll ping you the moment the portal opens."
                      data-msg-already="You're already on the list. We'll ping you."
                      data-msg-invalid="That doesn't look like an email address."
                      data-msg-busy="Something went wrong. Try again in a minute.">
                    <label class="pp-label" for="pp-email">Email</label>
                    <div class="pp-form__row">
                        <input class="pp-input" id="pp-email" type="email" name="email" placeholder="you@example.com" autocomplete="email" inputmode="email" maxlength="255" required>
                        <button class="pp-btn pp-btn--sm" type="submit" data-pp-submit>Notify me</button>
                    </div>
                    <div class="pp-hp" aria-hidden="true">
                        <label>Leave this empty <input type="text" name="hp" tabindex="-1" autocomplete="off"></label>
                    </div>
                    <label class="pp-consent">
                        <input type="checkbox" name="consent" value="1" required>
                        <span>Email me when the Portal opens. I also get the Flovatar newsletter. One click to unsubscribe.</span>
                    </label>
                    <p class="pp-form__msg" data-pp-msg role="status" aria-live="polite" hidden></p>
                </form>
                <div class="pp-notify__done" data-pp-done tabindex="-1" hidden>
                    <svg class="pp-ico pp-ico--lg" aria-hidden="true"><use href="#pp-i-check"/></svg>
                    <p data-pp-done-text></p>
                </div>
            </div>
@if(! $inPair)
        </div>
    </section>
@endif
