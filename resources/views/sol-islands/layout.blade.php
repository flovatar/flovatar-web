{{--
    Asteroid Islands on Solana: shared document of the /islands pages of the Solana host (config/solana_islands.php,
    docs/SOLANA-ISLANDS.md). Its own document like the Portal (Site v2 tokens, no site navigation); everything dynamic is
    Alpine (js/sol-islands.js): the wallet store `sol` + one component per page.
--}}
@php
    $faceIcon = '<svg class="si-faceicon" viewBox="0 0 48 48" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="3.2" stroke-linecap="round" stroke-linejoin="round"><path d="M6 16v-5a5 5 0 0 1 5-5h5M32 6h5a5 5 0 0 1 5 5v5M42 32v5a5 5 0 0 1-5 5h-5M16 42h-5a5 5 0 0 1-5-5v-5"/><path d="M17 19v4M31 19v4M24.5 19v8.5h-2.5M17 31.5c2 2.3 4.4 3.4 7 3.4s5-1.1 7-3.4"/></svg>';
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title', 'Asteroid Islands') · Flovatar</title>
    <meta name="description" content="Asteroid Islands of the Kaax Asteroid Belt, Sector K313: terraform your island from TerraKits and give your Flovatars a new home.">
@if($boot['testnet'])
    <meta name="robots" content="noindex, nofollow">
@endif
    <meta name="theme-color" content="#180830">
    <link rel="icon" type="image/png" sizes="32x32" href="/favicon-32x32.png">
    <meta property="og:title" content="@yield('title', 'Asteroid Islands') · Flovatar">
    <meta property="og:image" content="@yield('og', 'https://flovatar.com/images/share.png')">
    <link rel="stylesheet" href="https://use.typekit.net/dov2gwc.css">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Roboto+Condensed:wght@400;700&family=Staatliches&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="{{ mix('css/sol-islands.css') }}">
    <script>window.SOL_ISLANDS = @json($boot);</script>
@if(\App\Support\Chain::isSolana())
    {{-- Solana site host: the site's wallet is the only wallet here (window.FlovatarWallet, docs/SOLANA-SITE.md §Wallet); before the islands bundle --}}
    <link rel="stylesheet" href="{{ \App\Support\SolanaLogin::asset('css/sol-wallet-islands.css') }}">
    <script>window.SOL_WALLET = @json(\App\Support\SolanaLogin::bootstrap());</script>
    <script src="{{ \App\Support\SolanaLogin::scriptUrl() }}" defer></script>
@endif
    <script src="{{ mix('js/sol-islands.js') }}" defer></script>
</head>
<body class="si-body" x-data :class="{'is-sheet': $store.sol.open}">
@if($boot['testnet'])
    <div class="si-banner" role="note">TEST · Solana devnet · nothing here is real</div>
@endif
<div class="si-mock" x-cloak x-show="$store.sol.mock" role="note">Demo mode: nothing is signed or sent. <a href="?">Leave the demo</a></div>

<header class="si-top">
    <a class="si-brand" href="/islands" aria-label="Asteroid Islands home">
        <span class="si-brand-mark" aria-hidden="true"></span>
        <span class="si-brand-text"><b>Asteroid Islands</b><small>Kaax Belt · Sector K313</small></span>
    </a>
    <nav class="si-nav" aria-label="Islands">
@if(\App\Support\Chain::isSolana())
        <a href="/" class="si-site" data-sol-nav="site">Flovatar</a>
@endif
        <a href="/islands" @class(['is-on' => ($boot['page'] ?? '') === 'home'])>Islands</a>
        <a href="/islands/terraform" @class(['is-on' => ($boot['page'] ?? '') === 'terraform'])>Terraform</a>
        <a href="{{ $boot['portalUrl'] }}">The Portal</a>
    </nav>
    <div class="si-who">
        <template x-if="!$store.sol.connected">
            <button type="button" class="si-btn si-btn--cta" @click="$store.sol.open = true" @mouseenter="$store.sol.faceWarm()">Connect</button>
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
@if(\App\Support\Chain::showPill())
    @include('partials.v2.chain-pill')
@endif
</header>
@if(\App\Support\CrossChain::welcome())
@include('partials.v2.chain-welcome')
@endif

<main class="si-main">
    @yield('content')
</main>
@if(\App\Support\Chain::isSolana())
<div class="site-v2 chain-solana si-solw">
@include('partials.v2.sol-wallet')
</div>
@endif

{{-- connect / account sheet --}}
<div class="si-sheet" x-cloak x-show="$store.sol.open" @keydown.escape.window="$store.sol.open = false" role="dialog" aria-modal="true" aria-labelledby="si-sheet-title">
    <div class="si-sheet-back" @click="$store.sol.open = false"></div>
    <div class="si-sheet-card">
        <button type="button" class="si-x" @click="$store.sol.open = false" aria-label="Close">×</button>
        <template x-if="$store.sol.connected">
            <div>
                <h2 id="si-sheet-title" class="si-h2">Your account</h2>
                {{-- optional, after an email sign-in only: never blocks, Skip is remembered on this device --}}
                <div class="si-offer" x-show="$store.sol.isFace && ($store.sol.face.offer || $store.sol.face.offerDone)" data-test="face-offer">
                    <template x-if="$store.sol.face.offer">
                        <div class="si-stack">
                            <p><b>Add Face ID for faster sign-in next time</b></p>
                            <p class="si-muted si-small">Your device unlocks your account with your face, fingerprint or PIN. Optional: your email code always works.</p>
                            <div class="si-row">
                                <button type="button" class="si-btn si-btn--cta" data-test="face-save" @click="$store.sol.faceSave()" :disabled="$store.sol.face.offerBusy">{!! $faceIcon !!} <span x-text="$store.sol.face.offerBusy ? 'Waiting for Face ID…' : 'Add Face ID'"></span></button>
                                <button type="button" class="si-link" data-test="face-skip" @click="$store.sol.faceSkip()" :disabled="$store.sol.face.offerBusy">Skip</button>
                            </div>
                            <p class="si-error" x-show="$store.sol.face.offerError" x-text="$store.sol.face.offerError"></p>
                        </div>
                    </template>
                    <p class="si-muted" x-show="$store.sol.face.offerDone" role="status">Face ID added. Next time, sign in with one tap.</p>
                </div>
                <p class="si-muted" x-text="$store.sol.isFace ? 'Your Solana account' + ($store.sol.accountEmail ? ' · ' + $store.sol.accountEmail : '') : ($store.sol.wallet && $store.sol.wallet.name)"></p>
                <p class="si-addr"><code x-text="$store.sol.address"></code> <button type="button" class="si-link" @click="$store.sol.copy()">Copy</button></p>
                <p class="si-muted" x-show="$store.sol.balance !== null">Balance: <b x-text="($store.sol.balance / 1e9).toFixed(4) + ' SOL'"></b> (devnet)</p>
                <p class="si-note" x-show="$store.sol.balance !== null && $store.sol.balance < 10000000">Terraforming and placing residents need a little SOL for the network fee and the storage (about 0.005 SOL per island). Send some devnet SOL to this address.</p>
                <div class="si-row">
                    <a class="si-btn" :href="'{{ $boot['explorer'] }}/address/' + $store.sol.address + '{{ $boot['explorerSuffix'] }}'" target="_blank" rel="noopener">View on Solana</a>
                    <button type="button" class="si-btn si-btn--ghost" @click="$store.sol.disconnect(); $store.sol.open = false">Sign out</button>
                </div>
            </div>
        </template>
        <template x-if="!$store.sol.connected">
            <div>
                <h2 id="si-sheet-title" class="si-h2">Connect your Solana account</h2>
                <p class="si-muted">The account that holds your TerraKits and Flovatars on the other side of the Portal.</p>
                {{-- the Solana account (Privy), the Portal's default destination: email -> code -> done --}}
                <div class="si-face" x-show="$store.sol.faceOn" :data-face-stage="$store.sol.face.stage">
                    <template x-if="$store.sol.face.stage === 'idle'">
                        <form class="si-stack" @submit.prevent="$store.sol.faceSendCode()" data-test="face-email-form">
                            <p class="si-face-title"><b>Create your Solana account with email</b></p>
                            <label class="si-label" for="si-email">Your email (we send you a 6-digit code)</label>
                            <input id="si-email" class="si-input" type="email" autocomplete="email" x-model="$store.sol.face.email" placeholder="you@example.com" @focus="$store.sol.faceWarm()">
                            <button class="si-btn si-btn--cta" data-test="face-send" :disabled="$store.sol.face.busy" x-text="$store.sol.face.busy ? 'Sending…' : 'Send code'"></button>
                            <p class="si-muted si-small" x-show="$store.sol.face.passkey">Already registered? <button type="button" class="si-link" data-test="face-signin" @click="$store.sol.faceSignIn()" :disabled="$store.sol.face.busy">Sign in with Face ID / passkey</button></p>
                        </form>
                    </template>
                    <template x-if="$store.sol.face.stage === 'code'">
                        <form class="si-stack" @submit.prevent="$store.sol.faceVerify()" data-test="face-code-form">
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
                        <button type="button" class="si-btn si-wallet" x-show="$store.sol.mock" @click="$store.sol.useDemo()"><span>Use a demo account</span><small>Demo</small></button>
                    </div>
                    <p class="si-muted si-small">Phantom: Settings → Developer Settings → Testnet Mode → Solana Devnet.</p>
                </details>
                <p class="si-error" x-show="$store.sol.error" x-text="$store.sol.error"></p>
            </div>
        </template>
    </div>
</div>
</body>
</html>
