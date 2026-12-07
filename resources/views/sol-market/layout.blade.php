{{--
    Flovatar market on Solana: shared document of /market, /market/item/{asset}, /market/me, /market/activity and
    /get-dust (config/solana_market.php, docs/SOLANA-MARKET.md). Same look as the Islands / Portal v2 pages (it loads
    the islands stylesheet + a small market sheet); everything dynamic is Alpine (js/sol-market.js).
--}}
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title', 'Market') · Flovatar</title>
    <meta name="description" content="Buy and sell Flovatars, Flobits and every Flovatar item on Solana, in ĐUST or SOL.">
@if($boot['testnet'])
    <meta name="robots" content="noindex, nofollow">
@endif
    <meta name="theme-color" content="#180830">
    <link rel="icon" type="image/png" sizes="32x32" href="/favicon-32x32.png">
    <meta property="og:title" content="@yield('title', 'Market') · Flovatar">
    <meta property="og:image" content="https://flovatar.com/images/share.png">
    <link rel="stylesheet" href="https://use.typekit.net/dov2gwc.css">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Roboto+Condensed:wght@400;700&family=Staatliches&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="{{ mix('css/sol-islands.css') }}">
    <link rel="stylesheet" href="{{ mix('css/sol-market.css') }}">
    <script>window.SOL_MARKET = @json($boot);</script>
    <script src="{{ mix('js/sol-market.js') }}" defer></script>
</head>
<body class="si-body sm-body" x-data :class="{'is-sheet': $store.sol.open}">
@if($boot['testnet'])
    <div class="si-banner" role="note">TEST · Solana devnet · nothing here is real</div>
@endif
<div class="si-mock" x-cloak x-show="$store.sol.mock" role="note">Demo mode: nothing is signed or sent. <a href="?">Leave the demo</a></div>

<header class="si-top">
    <a class="si-brand" href="/market" aria-label="Flovatar market home">
        <span class="si-brand-mark" aria-hidden="true"></span>
        <span class="si-brand-text"><b>Flovatar Market</b><small>ĐUST · SOL · on Solana</small></span>
    </a>
    <nav class="si-nav" aria-label="Market">
        <a href="/market" @class(['is-on' => in_array($boot['page'] ?? '', ['market', 'item'])])>Market</a>
        <a href="/market/me" @class(['is-on' => ($boot['page'] ?? '') === 'me'])>My items</a>
        <a href="/market/activity" @class(['is-on' => ($boot['page'] ?? '') === 'activity'])>Activity</a>
        <a href="/get-dust" @class(['is-on' => ($boot['page'] ?? '') === 'get-dust'])>Get ĐUST</a>
        <a href="{{ $boot['portalUrl'] }}">The Portal</a>
    </nav>
    <div class="si-who">
        <template x-if="!$store.sol.connected">
            <button type="button" class="si-btn si-btn--cta" @click="$store.sol.open = true" @mouseenter="$store.sol.faceWarm()" data-test="connect">Connect</button>
        </template>
        <template x-if="$store.sol.connected">
            <div class="si-acct">
                <button type="button" class="si-acct-btn" @click="$store.sol.open = true" :title="$store.sol.address">
                    <span class="si-dot" aria-hidden="true"></span>
                    <span x-text="$store.sol.isFace ? 'Solana account' : ($store.sol.wallet && $store.sol.wallet.name)"></span>
                    <code x-text="$store.sol.short()"></code>
                </button>
            </div>
        </template>
    </div>
</header>

<main class="si-main">
    @yield('content')
    <p class="sm-foot si-muted si-small">Trades run on Tensor's open-source, audited Marketplace program (<a href="https://github.com/tensor-foundation/marketplace" target="_blank" rel="noopener">source</a>): a listed item waits in its escrow until it is sold or you delist it. Listings made here also show on Tensor. Buyers pay the price + the 5% creator royalty + a 2% marketplace fee; the seller receives the full price.</p>
</main>

{{-- connect / account sheet (same accounts as the Portal, Islands and FUB) --}}
<div class="si-sheet" x-cloak x-show="$store.sol.open" @keydown.escape.window="$store.sol.open = false" role="dialog" aria-modal="true" aria-labelledby="si-sheet-title">
    <div class="si-sheet-back" @click="$store.sol.open = false"></div>
    <div class="si-sheet-card">
        <button type="button" class="si-x" @click="$store.sol.open = false" aria-label="Close">×</button>
        <template x-if="$store.sol.connected">
            <div>
                <h2 id="si-sheet-title" class="si-h2">Your account</h2>
                <div class="si-offer" x-show="$store.sol.isFace && ($store.sol.face.offer || $store.sol.face.offerDone)">
                    <template x-if="$store.sol.face.offer">
                        <div class="si-stack">
                            <p><b>Add Face ID for faster sign-in next time</b></p>
                            <div class="si-row">
                                <button type="button" class="si-btn si-btn--cta" @click="$store.sol.faceSave()" :disabled="$store.sol.face.offerBusy" x-text="$store.sol.face.offerBusy ? 'Waiting for Face ID…' : 'Add Face ID'"></button>
                                <button type="button" class="si-link" @click="$store.sol.faceSkip()" :disabled="$store.sol.face.offerBusy">Skip</button>
                            </div>
                            <p class="si-error" x-show="$store.sol.face.offerError" x-text="$store.sol.face.offerError"></p>
                        </div>
                    </template>
                    <p class="si-muted" x-show="$store.sol.face.offerDone" role="status">Face ID added.</p>
                </div>
                <p class="si-muted" x-text="$store.sol.isFace ? 'Your Solana account' + ($store.sol.accountEmail ? ' · ' + $store.sol.accountEmail : '') : ($store.sol.wallet && $store.sol.wallet.name)"></p>
                <p class="si-addr"><code x-text="$store.sol.address"></code> <button type="button" class="si-link" @click="$store.sol.copy()">Copy</button></p>
                <p class="si-muted" x-show="$store.sol.balance !== null">Balance: <b x-text="($store.sol.balance / 1e9).toFixed(4) + ' SOL'"></b> · <b data-test="dust-balance" x-text="$store.sol.dust !== null ? (Number($store.sol.dust) / 1e8).toLocaleString('en-US', {maximumFractionDigits: 8}) + ' ĐUST' : ''"></b>@if($boot['testnet']) (devnet)@endif</p>
                <div class="si-row">
                    <a class="si-btn" :href="'{{ $boot['explorer'] }}/address/' + $store.sol.address + '{{ $boot['explorerSuffix'] }}'" target="_blank" rel="noopener">View on Solana</a>
                    <a class="si-btn" href="/get-dust">Get ĐUST</a>
                    <button type="button" class="si-btn si-btn--ghost" @click="$store.sol.disconnect(); $store.sol.open = false">Sign out</button>
                </div>
            </div>
        </template>
        <template x-if="!$store.sol.connected">
            <div>
                <h2 id="si-sheet-title" class="si-h2">Connect your Solana account</h2>
                <p class="si-muted">The account that holds your Flovatars on the other side of the Portal.</p>
                <div class="si-face" x-show="$store.sol.faceOn" :data-face-stage="$store.sol.face.stage">
                    <template x-if="$store.sol.face.stage === 'idle'">
                        <form class="si-stack" @submit.prevent="$store.sol.faceSendCode()" data-test="face-email-form">
                            <p class="si-face-title"><b>Your Solana account with email</b></p>
                            <label class="si-label" for="si-email">Your email (we send you a 6-digit code)</label>
                            <input id="si-email" class="si-input" type="email" autocomplete="email" x-model="$store.sol.face.email" placeholder="you@example.com" @focus="$store.sol.faceWarm()">
                            <button class="si-btn si-btn--cta" :disabled="$store.sol.face.busy" x-text="$store.sol.face.busy ? 'Sending…' : 'Send code'"></button>
                            <p class="si-muted si-small" x-show="$store.sol.face.passkey">Already registered? <button type="button" class="si-link" @click="$store.sol.faceSignIn()" :disabled="$store.sol.face.busy">Sign in with Face ID / passkey</button></p>
                        </form>
                    </template>
                    <template x-if="$store.sol.face.stage === 'code'">
                        <form class="si-stack" @submit.prevent="$store.sol.faceVerify()">
                            <label class="si-label" for="si-code">Code sent to <b x-text="$store.sol.face.sent"></b></label>
                            <input id="si-code" class="si-input si-input--code" inputmode="numeric" autocomplete="one-time-code" maxlength="6" x-model="$store.sol.face.code" placeholder="000000">
                            <button class="si-btn si-btn--cta" :disabled="$store.sol.face.busy" x-text="$store.sol.face.busy ? 'Checking…' : 'Continue'"></button>
                            <p class="si-small"><button type="button" class="si-link" @click="$store.sol.faceSendCode()" :disabled="$store.sol.face.busy">Send a new code</button> · <button type="button" class="si-link" @click="$store.sol.faceStart()" :disabled="$store.sol.face.busy">Use another email</button></p>
                        </form>
                    </template>
                    <template x-if="$store.sol.face.stage === 'wallet' || $store.sol.face.stage === 'restoring'">
                        <p class="si-muted">Opening your Solana account…</p>
                    </template>
                    <p class="si-error" x-show="$store.sol.face.error" x-text="$store.sol.face.error" role="alert"></p>
                </div>
                <details class="si-wallets" :open="!$store.sol.faceOn">
                    <summary>I already have a Solana wallet</summary>
                    <div class="si-wallet-list">
                        <template x-for="w in $store.sol.wallets" :key="w.id">
                            <button type="button" class="si-btn si-wallet" :data-wallet="w.id" @click="$store.sol.connect(w.id)">
                                <span x-text="w.name"></span><small x-text="$store.sol.installed(w.id) ? 'Connect' : 'Get it'"></small>
                            </button>
                        </template>
                        <button type="button" class="si-btn si-wallet" x-show="$store.sol.mock" @click="$store.sol.useDemo()" data-test="use-demo"><span>Use a demo account</span><small>Demo</small></button>
                    </div>
@if($boot['testnet'])
                    <p class="si-muted si-small">Phantom: Settings → Developer Settings → Testnet Mode → Solana Devnet.</p>
@endif
                </details>
                <p class="si-error" x-show="$store.sol.error" x-text="$store.sol.error"></p>
            </div>
        </template>
    </div>
</div>
</body>
</html>
