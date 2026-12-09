{{--
    Wallet of the Solana host in the v2 navigation (docs/SOLANA-SITE.md §Wallet, §Account menu): replaces the Flow "Sign up /
    Connect wallet" buttons and the Flow account menu there, with the SAME account menu as the Flow v2 nav (.user-menu:
    avatar button, info list, links; partials/v2/navigation.blade.php): wallet + copy, signed in with, status, SOL / ĐUST
    balances, then My collection, My transactions, Wallet, Add SOL, explorer, Logout. Alpine component `solWallet` +
    window.FlovatarWallet come from public/js/sol-wallet.js (resources/js/sol-wallet), loaded by the layout on the Solana
    host only. Static-safe: the same markup for every visitor; the signed-in state and balances are filled in by JS.
    Also holds the wallet picker and the "Add SOL" dialog (FlovatarWallet.addSol(), Privy funding / devnet test SOL).
--}}
@php($solKit = \App\Chain\Solana\WalletKit::boot())
<div class="v2-solw" x-data="solWallet()" x-on:keydown.escape.window="escape()" data-sol-wallet>
    <button type="button" class="btn btn-sm v2-solw__connect" x-show="!snap.address" x-on:click.prevent.stop="open()" data-sol-wallet="connect"><span class="inner"><span class="v2-solw__long">Connect Solana wallet</span><span class="v2-solw__short">Connect</span></span></button>
    <div class="user-menu v2-solw__acct" x-show="snap.address" x-cloak x-bind:class="{'is-open': menu}" x-on:click.outside="menu = false" x-on:mouseenter="loadBalances()" x-on:focusin="loadBalances()">
        <button type="button" class="menu-opener v2-solw__avatar" x-on:click="toggleMenu()" x-bind:aria-expanded="menu ? 'true' : 'false'" aria-haspopup="true" aria-label="Account" x-bind:title="snap.address" data-sol-wallet="account"><i class="icon-user" aria-hidden="true"></i><span class="v2-solw__dot" x-bind:class="snap.signedIn ? 'is-on' : 'is-off'" aria-hidden="true"></span></button>
        <div class="menu-drop v2-solw__drop" data-sol-wallet="menu">
            <dl class="user-info">
                <dt>Wallet</dt>
                <dd><button type="button" class="v2-solw__copy" x-on:click="copy()" x-bind:title="copied ? 'Copied' : 'Copy address'" data-sol-wallet="copy"><span class="v2-solw__addr" x-text="shortAddr"></span> <small x-text="copied ? 'Copied' : 'Copy'"></small></button></dd>
                <dt>Signed in with</dt>
                <dd class="auth-type" x-text="snap.wallet ? snap.wallet.name : 'Solana wallet'"></dd>
                <dt x-show="!snap.signedIn">Status</dt>
                <dd x-show="!snap.signedIn">Not verified</dd>
                <dt>Balance</dt>
                <dd data-sol-wallet="sol" x-text="bal.loading && !bal.sol ? '…' : (bal.error && !bal.sol ? '—' : solText + ' SOL')"></dd>
                <template x-for="t in bal.dust" x-bind:key="t.mint">
                    <div class="v2-solw__dl-row"><dt>&nbsp;</dt><dd x-bind:data-mint="t.mint" x-text="t.text + ' ' + t.label"></dd></div>
                </template>
            </dl>
            <div class="v2-solw__verify" x-show="!snap.signedIn">
                <button type="button" class="btn btn-sm" x-on:click="verify()" data-sol-wallet="verify"><span class="inner">Verify wallet (free signature)</span></button>
                <p class="v2-solw__err" x-show="error && !pickerOpen" x-text="error" role="alert"></p>
            </div>
            <ul class="sub-nav">
                <li class="{{ request()->is('collection/*') ? 'active ' : '' }}"><a x-bind:href="'/collection/' + snap.address">My collection</a></li>
@if($solKit['transactions'])
                <li class="{{ request()->is('transactions/*') ? 'active ' : '' }}"><a x-bind:href="'/transactions/' + snap.address" data-sol-wallet="transactions">My transactions</a></li>
@endif
@if($solKit['page'])
                <li class="{{ request()->is('wallet') ? 'active ' : '' }}"><a href="/wallet" data-sol-wallet="wallet-page">Wallet</a></li>
@endif
@if($solKit['funding']['mode'] !== 'off')
                <li><a href="#" x-on:click.prevent="openFund()" data-sol-wallet="add-sol">Add SOL</a></li>
@endif
                <li><a x-bind:href="explorer" target="_blank" rel="noopener" data-sol-wallet="explorer">View on Solana explorer</a></li>
                <li><a href="#" x-on:click.prevent="disconnect()" class="link-logout" data-sol-wallet="disconnect">Logout <i class="icon-arrow-circle" aria-hidden="true"></i></a></li>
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

@if($solKit['funding']['mode'] !== 'off')
    {{-- "Add SOL": Privy funding (mainnet: card / Apple Pay / exchange), free test SOL (devnet), or the address + wallet-app guidance --}}
    <div class="v2-solw__dialog v2-solw__fund" x-show="fund.open" x-cloak role="dialog" aria-modal="true" aria-labelledby="v2-solw-fund-title" data-sol-wallet="fund">
        <div class="v2-solw__backdrop" x-on:click="fundClose()"></div>
        <div class="v2-solw__panel">
            <div class="v2-solw__head">
                <h2 id="v2-solw-fund-title"><span class="v2-solw__glyph" aria-hidden="true">&#9670;</span> Add SOL</h2>
                <button type="button" class="v2-solw__close" x-on:click="fundClose()" aria-label="Close">&times;</button>
            </div>
            <p class="v2-solw__notice" x-show="fund.reason" x-text="fund.reason"></p>
            <p class="v2-solw__hint v2-solw__fund-lede">SOL pays the network fees and the storage of new items on Solana. <span x-show="fund.balance !== null">This wallet holds <b x-text="fundBalanceText + ' SOL'"></b>.</span></p>

@if($solKit['funding']['mode'] === 'faucet')
            <section class="v2-solw__sec" x-show="fund.action === 'faucet'" data-sol-fund="faucet">
                <p class="v2-solw__testnet" data-sol-fund="test-label"><b>Test network: free test SOL.</b> On mainnet this opens card / Apple Pay purchase.</p>
                <div x-show="!snap.signedIn">
                    <p class="v2-solw__hint">Verify your wallet first (a free signature) so the test SOL goes to the right address.</p>
                    <button type="button" class="btn btn-sm" x-on:click="verify()" x-bind:disabled="!!fund.busy"><span class="inner">Verify wallet (free signature)</span></button>
                </div>
                <button type="button" class="btn v2-solw__fund-go" x-show="snap.signedIn" x-on:click="getTestSol()" x-bind:disabled="!!fund.busy" data-sol-fund="faucet-go"><span class="inner" x-text="'Get ' + fundAmountText + ' test SOL (free)'"></span></button>
            </section>
@endif
@if($solKit['funding']['mode'] === 'privy')
            <section class="v2-solw__sec" x-show="fund.action === 'privy'" data-sol-fund="privy">
                <button type="button" class="btn v2-solw__fund-go" x-on:click="buySol()" x-bind:disabled="!!fund.busy" data-sol-fund="privy-go"><span class="inner">Add SOL with card or Apple Pay</span></button>
                <p class="v2-solw__hint">Opens the payment window (card, Apple Pay, or a transfer from an exchange) for <b x-text="fundAmountText + ' SOL'"></b>; you can change the amount there. Purchases can take a few minutes to arrive.</p>
            </section>
@endif

            <section class="v2-solw__sec" x-show="fund.action === 'wallet-app' || fund.action === 'manual'" data-sol-fund="manual">
                <p class="v2-solw__hint" x-text="fund.action === 'wallet-app' ? walletAppHint : 'Send SOL from an exchange or another wallet to the address below.'"></p>
            </section>

            <section class="v2-solw__sec" data-sol-fund="address">
                <h3>Your address</h3>
                <div class="v2-solw__addrbox">
@if($solKit['qr'])
                    <img class="v2-solw__qr" x-bind:src="fund.open && snap.address ? '{{ $solKit['qr'] }}' + snap.address + '.svg' : ''" alt="QR code of your Solana address" width="112" height="112" loading="lazy">
@endif
                    <div>
                        <code class="v2-solw__full" x-text="snap.address"></code>
                        <button type="button" class="btn btn-sm btn-gray" x-on:click="copy()" data-sol-fund="copy"><span class="inner" x-text="copied ? 'Copied' : 'Copy address'"></span></button>
                    </div>
                </div>
@if($solKit['funding']['mode'] === 'faucet')
                <p class="v2-solw__hint">More test SOL: <a href="{{ $solKit['funding']['faucetSite'] }}" target="_blank" rel="noopener" data-sol-fund="faucet-site">faucet.solana.com</a> (paste your address, pick devnet).</p>
@endif
            </section>

            <p class="v2-solw__busy" x-show="fund.busy" x-text="fund.busy" aria-live="polite"></p>
            <p class="v2-solw__ok" x-show="fund.note" x-text="fund.note" role="status"></p>
            <p class="v2-solw__err" x-show="fund.error" x-text="fund.error" role="alert"></p>
        </div>
    </div>
@endif
</div>
