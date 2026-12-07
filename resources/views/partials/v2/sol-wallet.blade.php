{{--
    Wallet of the Solana host in the v2 navigation (docs/SOLANA-SITE.md §Wallet): replaces the Flow "Sign up / Connect
    wallet" buttons and the Flow account menu there. Alpine component `solWallet` + window.FlovatarWallet come from
    public/js/sol-wallet.js (resources/js/sol-wallet), loaded by the layout on the Solana host only.
    Static-safe: the same markup for every visitor; the signed-in state is filled in by JS (the session lives behind
    /api/v2/auth/me, read only when this browser signed in before).
--}}
<div class="v2-solw" x-data="solWallet()" x-on:keydown.escape.window="close(); menu = false" data-sol-wallet>
    <button type="button" class="btn btn-sm v2-solw__connect" x-show="!snap.address" x-on:click.prevent.stop="open()" data-sol-wallet="connect"><span class="inner"><span class="v2-solw__long">Connect Solana wallet</span><span class="v2-solw__short">Connect</span></span></button>
    <div class="v2-solw__acct" x-show="snap.address" x-cloak x-on:click.outside="menu = false">
        <button type="button" class="v2-solw__chip" x-on:click="menu = !menu" x-bind:aria-expanded="menu ? 'true' : 'false'" aria-haspopup="true" data-sol-wallet="account">
            <span class="v2-solw__dot" x-bind:class="snap.signedIn ? 'is-on' : 'is-off'" aria-hidden="true"></span>
            <span class="v2-solw__addr"><span x-text="snap.address ? snap.address.slice(0, 4) : ''"></span><span class="v2-solw__tail" x-text="snap.address ? '…' + snap.address.slice(-4) : ''"></span></span>
        </button>
        <div class="v2-solw__menu" x-show="menu" x-cloak data-sol-wallet="menu">
            <dl>
                <dt>Signed in with</dt>
                <dd x-text="snap.wallet ? snap.wallet.name : 'Solana wallet'"></dd>
                <dt>Solana address</dt>
                <dd><button type="button" class="v2-solw__copy" x-on:click="copy()" x-bind:title="copied ? 'Copied' : 'Copy address'"><span x-text="snap.address"></span> <small x-text="copied ? 'Copied' : 'Copy'"></small></button></dd>
                <dt>Status</dt>
                <dd x-text="snap.signedIn ? 'Signed in' : 'Wallet connected, not verified'"></dd>
            </dl>
            <div class="v2-solw__verify" x-show="!snap.signedIn">
                <button type="button" class="btn btn-sm" x-on:click="verify()" data-sol-wallet="verify"><span class="inner">Verify wallet (free signature)</span></button>
                <p class="v2-solw__err" x-show="error && !pickerOpen" x-text="error" role="alert"></p>
            </div>
            <ul class="sub-nav">
                <li><a x-bind:href="'/collection/' + snap.address">My collection</a></li>
                <li><a x-bind:href="explorer" target="_blank" rel="noopener">View on Solana explorer</a></li>
                <li><a href="#" x-on:click.prevent="disconnect()" class="link-logout" data-sol-wallet="disconnect">Disconnect</a></li>
            </ul>
        </div>
    </div>

    <div class="v2-solw__dialog" x-show="pickerOpen" x-cloak role="dialog" aria-modal="true" aria-labelledby="v2-solw-title" data-sol-wallet="picker">
        <div class="v2-solw__backdrop" x-on:click="close()"></div>
        <div class="v2-solw__panel">
            <div class="v2-solw__head">
                <h2 id="v2-solw-title"><span class="v2-solw__glyph" aria-hidden="true">&#9670;</span> Connect to Flovatar Solana</h2>
                <button type="button" class="v2-solw__close" x-on:click="close()" aria-label="Close">&times;</button>
            </div>
            <p class="v2-solw__notice" x-show="notice" x-text="notice"></p>

            <section class="v2-solw__sec" x-show="email.can" data-sol-wallet="email">
                <h3>With your email</h3>
                <p class="v2-solw__hint">We make a Solana account for you. No extension, no seed phrase.<template x-if="MOCK"><b> Demo: nothing is sent.</b></template></p>
                <form class="v2-solw__row" x-show="email.stage === ''" x-on:submit.prevent="emailSend()">
                    <input type="email" class="v2-solw__input" x-model="email.address" placeholder="you@example.com" autocomplete="email" aria-label="Email address">
                    <button type="submit" class="btn btn-sm" x-bind:disabled="!!busy"><span class="inner">Send code</span></button>
                </form>
                <form class="v2-solw__row" x-show="email.stage === 'code'" x-on:submit.prevent="emailVerify()">
                    <input type="text" inputmode="numeric" maxlength="6" class="v2-solw__input" x-model="email.code" placeholder="6-digit code" autocomplete="one-time-code" aria-label="Code from the email">
                    <button type="submit" class="btn btn-sm" x-bind:disabled="!!busy"><span class="inner">Sign in</span></button>
                </form>
                <p class="v2-solw__hint" x-show="email.stage === 'code'">Code sent to <b x-text="email.sent"></b>. <a href="#" x-on:click.prevent="emailBack()">Use another email</a></p>
            </section>

            <section class="v2-solw__sec" data-sol-wallet="wallets">
                <h3>With a Solana wallet</h3>
                <ul class="v2-solw__list">
                    <template x-for="w in list" x-bind:key="w.id">
                        <li>
                            <button type="button" class="v2-solw__wallet" x-show="w.available" x-on:click="choose(w.id)" x-bind:disabled="!!busy" x-bind:data-wallet="w.id">
                                <img x-show="w.icon" x-bind:src="w.icon" alt="" width="28" height="28">
                                <span class="v2-solw__wname" x-text="w.name"></span>
                                <span class="v2-solw__tag">Detected</span>
                            </button>
                            <a class="v2-solw__wallet is-missing" x-show="!w.available" x-bind:href="w.deeplink || w.site" target="_blank" rel="noopener" x-bind:data-wallet="w.id">
                                <span class="v2-solw__wname" x-text="w.name"></span>
                                <span class="v2-solw__tag" x-text="w.deeplink ? 'Open in app' : 'Install'"></span>
                            </a>
                        </li>
                    </template>
                </ul>
            </section>

            <p class="v2-solw__busy" x-show="busy" x-text="busy" aria-live="polite"></p>
            <p class="v2-solw__err" x-show="error" x-text="error" role="alert"></p>
            <p class="v2-solw__foot">Signing in is free: your wallet signs a message, no transaction. Flow wallet? Use the <a href="{{ \App\Support\Chain::samePageOnFlow() }}">Flow site</a> or bring your items over with the <a href="{{ \App\Support\Chain::portalUrl() }}">Portal</a>.</p>
        </div>
    </div>
</div>
