{{--
    The Portal: one-way Flow -> Solana migration (config/portal.php, docs/PORTAL.md, resources/js/portal).
    A page of its own (no site navigation): four numbered steps on the left, the portal on the right.
    Everything dynamic is the Alpine component `portal` (js/portal.js, loaded before app.js which brings Alpine + FCL).
--}}
@php
    // The swirl inside the ring: logarithmic spiral arms as flat-colour bands (drawn once here, spun by CSS).
    $arm = function (float $phase, float $width, float $twist = 2.6, float $r0 = 3, float $r1 = 100, int $n = 120): string {
        $edge = function (float $offset) use ($phase, $twist, $r0, $r1, $n): array {
            $pts = [];
            for ($i = 0; $i <= $n; $i++) {
                $r = $r0 * pow($r1 / $r0, $i / $n);
                $a = $phase + $offset + $twist * log($r / $r1);
                $pts[] = round($r * cos($a), 2).' '.round($r * sin($a), 2);
            }
            return $pts;
        };
        return 'M'.implode('L', $edge(0)).'L'.implode('L', array_reverse($edge($width))).'Z';
    };
    $arms = [];
    $colors = ['#EF2AC1', '#6657D3', '#91E3F9', '#411793', '#FCEB4F', '#6657D3'];
    foreach ($colors as $i => $c) {
        $arms[] = ['d' => $arm($i * (2 * M_PI / count($colors)), (2 * M_PI / count($colors)) * ($c === '#FCEB4F' ? 0.34 : ($c === '#91E3F9' ? 0.5 : 0.72))), 'fill' => $c];
    }
    $testnet = config('services.flow.network') !== 'mainnet';
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>The Portal · Flovatar: Flow to Solana</title>
    <meta name="description" content="Step through the portal: move your Flovatars and Flobits from Flow to Solana. One way, four simple steps.">
@if($testnet)
    <meta name="robots" content="noindex, nofollow">
@endif
    <meta name="theme-color" content="#180830">
    <link rel="apple-touch-icon" sizes="180x180" href="/apple-touch-icon.png">
    <link rel="icon" type="image/png" sizes="32x32" href="/favicon-32x32.png">
    <link rel="icon" type="image/png" sizes="16x16" href="/favicon-16x16.png">
    <meta property="og:type" content="website">
    <meta property="og:title" content="The Portal · Flovatar: Flow to Solana">
    <meta property="og:description" content="Step through the portal: move your Flovatars and Flobits from Flow to Solana.">
    <meta property="og:image" content="https://flovatar.com/images/share.png">
    <meta name="twitter:card" content="summary_large_image">
    <meta name="twitter:site" content="@flovatar">

    {{-- fonts: the ones the site already ships (Typekit korolev-condensed, local korolev-compressed, Google Staatliches / Roboto Condensed) --}}
    <link rel="stylesheet" href="https://use.typekit.net/dov2gwc.css">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Roboto+Condensed:wght@400;700&family=Staatliches&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="{{ mix('css/portal.css') }}">

    <script>
        window.PORTAL = @json($boot);
        // the site bundle expects these globals of the main layout
        var svgOpen = '', svgOpenFlobot = '', svgOpenAsteroid = '', svgClose = '', packPrice = 0, packPrice2 = 0, vipCookieVal = '';
        var dustEnabled = {{ config('flovatar.dustEnabled') ? 'true' : 'false' }};
    </script>
    <script src="{{ mix('js/portal.js') }}" defer></script>
    <script src="{{ mix('js/app.js') }}" defer></script>
</head>
<body class="pt-body{{ config('app.banner') ? ' has-env-banner' : '' }}">
@include('partials.env-banner')

<div class="pt" x-data="portal" x-init="start()" x-bind:data-phase="phase" x-bind:class="{'is-ready': ready, 'is-mock': mock, 'is-compact': step > 1}">
    <div class="pt-sky" aria-hidden="true"><i></i><i></i><i></i></div>

    <header class="pt-top">
        <a class="pt-logo" href="https://flovatar.com" aria-label="Flovatar">
            <img src="/images/flovatar-logo.svg" alt="Flovatar" width="150" height="38">
        </a>
        <div class="pt-route" aria-label="From Flow to Solana">
            <span class="pt-chain pt-chain--flow">Flow</span>
            <svg viewBox="0 0 40 12" width="40" height="12" aria-hidden="true"><path d="M0 6h34M29 1l6 5-6 5" fill="none" stroke="currentColor" stroke-width="2"/></svg>
            <span class="pt-chain pt-chain--sol">Solana</span>
        </div>
        <a class="pt-top__link" href="#crossings">Your crossings</a>
    </header>

    <div class="pt-demo" x-show="mock" x-cloak role="status">
        <strong>Demo mode</strong>
        <span>Nothing is signed, paid or sent.</span>
        <a x-bind:href="exitDemoUrl()">Exit demo</a>
    </div>

    <main class="pt-main">

        <div class="pt-hero">
            <p class="pt-kicker">The Meta Highway · Flow to Solana</p>
            <h1 class="pt-title">Step through the portal</h1>
            <p class="pt-lede">A new porthole has opened on the Meta Highway. Take your Flovatars and Flobits through it, from Flow to their new home on Solana. It is a one-way trip.</p>
        </div>

        {{-- ============================================================ the portal (decorative) --}}
        <section class="pt-stage" aria-hidden="true" x-ref="stage">
            <div class="pt-stage__inner">
                <div class="pt-gate">
                    <div class="pt-world pt-world--flow"><b>Flow</b><span>where they are</span></div>
                    <div class="pt-world pt-world--sol"><b>Solana</b><span>where they go</span></div>
                    <div class="pt-gate__glow"></div>
                    <div class="pt-gate__disc">
                        <svg class="pt-swirl pt-swirl--a" viewBox="-100 -100 200 200">
                            <circle r="100" fill="#1B0D49"/>
@foreach($arms as $a)
                            <path d="{{ $a['d'] }}" fill="{{ $a['fill'] }}"/>
@endforeach
                        </svg>
                        <svg class="pt-swirl pt-swirl--b" viewBox="-100 -100 200 200">
                            <circle r="100" fill="#180830"/>
@foreach($arms as $i => $a)
@if($i % 2 === 0)
                            <path d="{{ $a['d'] }}" fill="{{ $a['fill'] }}"/>
@endif
@endforeach
                        </svg>
                        <svg class="pt-swirl pt-swirl--c" viewBox="-100 -100 200 200">
                            <circle r="100" fill="#0E041F"/>
@foreach($arms as $i => $a)
@if($i % 2 === 1)
                            <path d="{{ $a['d'] }}" fill="{{ $a['fill'] }}"/>
@endif
@endforeach
                        </svg>
                        <div class="pt-gate__core"></div>
                    </div>
                    <div class="pt-gate__ring"></div>
                    <div class="pt-gate__ring pt-gate__ring--dash"></div>
                    <canvas class="pt-gate__sparks" x-ref="sparks"></canvas>

                    <div class="pt-orbit">
                        <template x-for="o in orbiters" x-bind:key="o.key">
                            <div class="pt-orbiter" x-bind:class="'is-' + o.state" x-bind:style="'--a:' + o.angle + 'deg;--b:' + o.out + 'deg;--i:' + o.index">
                                <div class="pt-orbiter__chip" x-bind:class="'is-' + o.kind"><img x-bind:src="o.image" alt="" loading="lazy"></div>
                            </div>
                        </template>
                    </div>
                    <div class="pt-gate__more" x-show="orbitExtra > 0" x-cloak x-text="'+' + orbitExtra"></div>
                </div>

                <div class="pt-stage__info">
                    <p class="pt-stage__status"><span x-text="phaseText">The portal is waiting for a destination</span></p>
                    <p class="pt-stage__dest" x-show="destination" x-cloak>
                        <span>Destination</span> <b x-text="short(destination)"></b>
                    </p>
                </div>
            </div>
        </section>

        {{-- ============================================================ the four steps --}}
        <section class="pt-flow">
            <div class="pt-note pt-note--warn" x-show="!mock && apiState === 'down'" x-cloak role="status">
                <b>The portal is closed for a moment.</b>
                <span>You can get ready (steps 1 and 2), but nobody can cross until it reopens. This page keeps checking.</span>
                <span class="pt-note__actions">
                    <button type="button" class="pt-link" x-on:click="loadConfig()">Check again</button>
                    <a class="pt-link" x-bind:href="demoUrl()">See how it works (demo)</a>
                </span>
            </div>

            <ol class="pt-steps">

                {{-- ---------------------------------------------------- 1 destination --}}
                <li class="pt-step" data-step="1" x-bind:class="'is-' + stepState(1)">
                    <button type="button" class="pt-step__head" x-on:click="goto(1)" x-bind:disabled="step === 1 || !canGoto(1)" x-bind:aria-expanded="step === 1">
                        <span class="pt-step__num"><span>1</span></span>
                        <span class="pt-step__text">
                            <span class="pt-step__title">Choose your destination</span>
                            <span class="pt-step__sum" x-show="step !== 1 && sol.payer" x-cloak x-text="'Landing at ' + short(destination)"></span>
                        </span>
                        <span class="pt-step__edit" x-show="step !== 1 && canGoto(1)" x-cloak>Change</span>
                    </button>
                    <div class="pt-step__body" x-show="step === 1">
                        <div x-show="!sol.payer">
                            <p class="pt-p">Connect the Solana wallet that will welcome your Flovatars. It also pays the small Solana cost of the trip, in SOL.</p>
                            <p class="pt-small" x-show="touch && !anyWallet" x-cloak>On a phone, open this page inside your wallet app:</p>
                            <div class="pt-wallets">
                                <template x-for="w in wallets" x-bind:key="w.id">
                                    <div class="pt-wallet-slot">
                                        <button type="button" class="pt-wallet" x-show="!w.deeplink" x-bind:class="{'is-on': w.installed, 'is-busy': w.busy}" x-on:click="connectSolana(w.id)" x-bind:disabled="w.busy">
                                            <span class="pt-wallet__mark" x-bind:class="'is-' + w.id" x-text="w.name.charAt(0)"></span>
                                            <span class="pt-wallet__name" x-text="w.busy ? 'Opening…' : 'Connect ' + w.name"></span>
                                            <span class="pt-wallet__state" x-text="w.installed ? 'Ready' : 'Not installed'"></span>
                                        </button>
                                        <a class="pt-wallet is-on" x-show="w.deeplink" x-bind:href="w.deeplink">
                                            <span class="pt-wallet__mark" x-bind:class="'is-' + w.id" x-text="w.name.charAt(0)"></span>
                                            <span class="pt-wallet__name" x-text="'Open in ' + w.name"></span>
                                            <span class="pt-wallet__state">App</span>
                                        </a>
                                        <a class="pt-link pt-wallet__get" x-show="!w.installed && !w.deeplink" x-bind:href="w.site" target="_blank" rel="noopener" x-text="'Get ' + w.name"></a>
                                    </div>
                                </template>
                            </div>
                            <button type="button" class="pt-btn pt-btn--ghost pt-btn--wide" x-show="mock" x-cloak x-on:click="useDemoSolana()">Use a demo Solana wallet</button>
                            <p class="pt-error" x-show="sol.error" x-cloak x-text="sol.error" role="alert"></p>
                            <p class="pt-small">Connecting only shares your address. The one thing your Solana wallet will be asked to approve is a single SOL payment in step 3.</p>
                        </div>

                        <div x-show="sol.payer" x-cloak>
                            <div class="pt-id">
                                <span class="pt-wallet__mark" x-bind:class="'is-' + sol.wallet" x-text="solWalletName.charAt(0)"></span>
                                <span class="pt-id__text">
                                    <b x-text="solWalletName + ' connected'"></b>
                                    <span class="pt-mono" x-text="sol.payer"></span>
                                </span>
                                <button type="button" class="pt-link" x-on:click="disconnectSolana()">Disconnect</button>
                            </div>
                            <p class="pt-p" x-show="!sol.useOther">Your Flovatars and Flobits will land in this wallet.</p>

                            <button type="button" class="pt-link pt-other__toggle" x-on:click="toggleOther()" x-bind:aria-expanded="sol.useOther"
                                    x-text="sol.useOther ? 'Send them to this wallet instead' : 'Send them to a different Solana address'"></button>
                            <div class="pt-other" x-show="sol.useOther" x-cloak>
                                <label class="pt-label" for="pt-other">Solana wallet address that receives your items</label>
                                <input id="pt-other" class="pt-input pt-mono" type="text" x-ref="otherInput" x-model="sol.other" x-on:input="sol.otherError = ''" x-on:keydown.enter.prevent="confirmDestination()"
                                       placeholder="Paste a Solana wallet address" autocomplete="off" autocapitalize="off" spellcheck="false">
                                <p class="pt-error" x-show="sol.otherError" x-cloak x-text="sol.otherError" role="alert"></p>
                                <p class="pt-small">Your connected wallet still pays the Solana cost. Check this address twice: it cannot be changed after the crossing.</p>
                            </div>

                            <button type="button" class="pt-btn pt-btn--wide" x-on:click="confirmDestination()">Continue</button>
                        </div>
                    </div>
                </li>

                {{-- ---------------------------------------------------- 2 travellers --}}
                <li class="pt-step" data-step="2" x-bind:class="'is-' + stepState(2)">
                    <button type="button" class="pt-step__head" x-on:click="goto(2)" x-bind:disabled="step === 2 || !canGoto(2)" x-bind:aria-expanded="step === 2">
                        <span class="pt-step__num"><span>2</span></span>
                        <span class="pt-step__text">
                            <span class="pt-step__title">Step into the portal</span>
                            <span class="pt-step__sum" x-show="step > 2 && plan.count" x-cloak x-text="plan.count + (plan.count === 1 ? ' traveller' : ' travellers') + (plan.riders ? ' + ' + plan.riders + ' equipped' : '')"></span>
                        </span>
                        <span class="pt-step__edit" x-show="step > 2 && canGoto(2)" x-cloak>Change</span>
                    </button>
                    <div class="pt-step__body" x-show="step === 2" x-cloak>

                        <div x-show="!flow.addr">
                            <p class="pt-p">Connect your Flow wallet to see who can travel.</p>
                            <button type="button" class="pt-btn pt-btn--wide" x-on:click="connectFlow()" x-bind:disabled="flow.busy" x-text="flow.busy ? 'Opening your wallet…' : 'Connect Flow wallet'"></button>
                            <button type="button" class="pt-btn pt-btn--ghost pt-btn--wide" x-show="mock" x-on:click="useDemoWallet()">Use a demo Flow wallet</button>
                            <p class="pt-error" x-show="flow.error" x-cloak x-text="flow.error" role="alert"></p>
                        </div>

                        <div x-show="flow.addr">
                            <div class="pt-id pt-id--slim">
                                <span class="pt-wallet__mark is-flow">F</span>
                                <span class="pt-id__text">
                                    <b x-text="flow.wallet === 'demo' ? 'Demo Flow wallet' : 'Flow wallet connected'"></b>
                                    <span class="pt-mono" x-text="flow.addr"></span>
                                </span>
                                <button type="button" class="pt-link" x-on:click="disconnectFlow()">Switch</button>
                            </div>

                            <div class="pt-note pt-note--warn" x-show="isDapper" x-cloak>
                                <b>This portal works with Flow Wallet.</b>
                                <span>Dapper Wallet cannot send this kind of transaction. Switch to a Flow Wallet account to travel.</span>
                            </div>

                            <div class="pt-loading" x-show="items.loading && !items.loaded" x-cloak>
                                <span class="pt-spin"></span> Looking for your Flovatars and Flobits…
                            </div>

                            <div class="pt-note" x-show="items.error" x-cloak>
                                <span x-text="items.error"></span>
                                <span class="pt-note__actions"><button type="button" class="pt-link" x-on:click="loadItems()">Try again</button></span>
                            </div>

                            <div class="pt-empty" x-show="items.loaded && !items.flovatars.length && !items.flobits.length" x-cloak>
                                <b>No Flovatars or Flobits in this wallet.</b>
                                <span>Items listed for sale stay in the marketplace: remove the listing first. Or switch to another wallet.</span>
                            </div>

                            <div x-show="items.loaded && (items.flovatars.length || items.flobits.length) && !isDapper" x-cloak>
                                <p class="pt-p">Pick who travels: up to <b x-text="maxItems"></b> per crossing. Flobits worn by a Flovatar travel with it.</p>

                                <div class="pt-tabs" role="tablist">
                                    <button type="button" role="tab" class="pt-tab" x-bind:class="{'is-on': tab === 'flovatars'}" x-bind:aria-selected="tab === 'flovatars'" x-on:click="tab = 'flovatars'">
                                        Flovatars <span x-text="items.flovatars.length"></span>
                                    </button>
                                    <button type="button" role="tab" class="pt-tab" x-bind:class="{'is-on': tab === 'flobits'}" x-bind:aria-selected="tab === 'flobits'" x-on:click="tab = 'flobits'">
                                        Flobits <span x-text="items.flobits.length"></span>
                                    </button>
                                    <span class="pt-tabs__tools">
                                        <button type="button" class="pt-link" x-on:click="pickAll()">Select all</button>
                                        <button type="button" class="pt-link" x-show="plan.count" x-on:click="clearPicks()">Clear</button>
                                    </span>
                                </div>

                                <div class="pt-grid" x-show="tab === 'flovatars'">
                                    <template x-for="f in items.flovatars" x-bind:key="f.id">
                                        <button type="button" class="pt-card" x-bind:class="{'is-picked': isPicked('flovatars', f.id)}" x-bind:aria-pressed="isPicked('flovatars', f.id)" x-on:click="toggle('flovatars', f.id)">
                                            <span class="pt-card__art"><img x-bind:src="f.image" x-bind:alt="f.name" loading="lazy"></span>
                                            <span class="pt-card__name" x-text="f.name"></span>
                                            <span class="pt-card__sub" x-text="f.named ? '#' + f.id : 'Flovatar'"></span>
                                            <span class="pt-card__riders" x-show="f.equipped.length">
                                                <template x-for="e in f.equipped" x-bind:key="e.slot">
                                                    <span class="pt-rider" x-bind:title="e.slot"><img x-bind:src="e.image" x-bind:alt="e.slot" loading="lazy"></span>
                                                </template>
                                                <span class="pt-card__ridertext" x-text="'+' + f.equipped.length + (f.equipped.length === 1 ? ' Flobit' : ' Flobits')"></span>
                                            </span>
                                            <span class="pt-card__tick" aria-hidden="true"></span>
                                        </button>
                                    </template>
                                    <p class="pt-grid__empty" x-show="!items.flovatars.length">No Flovatars in this wallet.</p>
                                </div>

                                <div class="pt-grid pt-grid--small" x-show="tab === 'flobits'" x-cloak>
                                    <template x-for="b in items.flobits" x-bind:key="b.id">
                                        <button type="button" class="pt-card pt-card--flobit" x-bind:class="[isPicked('flobits', b.id) ? 'is-picked' : '', 'is-' + b.rarity]" x-bind:aria-pressed="isPicked('flobits', b.id)" x-on:click="toggle('flobits', b.id)">
                                            <span class="pt-card__art"><img x-bind:src="b.image" x-bind:alt="b.name" loading="lazy"></span>
                                            <span class="pt-card__name" x-text="b.name"></span>
                                            <span class="pt-card__sub" x-text="b.category + ' #' + b.id"></span>
                                            <span class="pt-card__tick" aria-hidden="true"></span>
                                        </button>
                                    </template>
                                    <p class="pt-grid__empty" x-show="!items.flobits.length">No loose Flobits in this wallet.</p>
                                </div>

                                <p class="pt-hint" x-show="limitHint" x-cloak role="status"><b x-text="maxItems"></b> is the limit for one crossing. You can cross again right after.</p>

                                <div class="pt-bar">
                                    <span class="pt-bar__count"><b x-text="plan.count"></b> / <span x-text="maxItems"></span> selected</span>
                                    <button type="button" class="pt-btn" x-on:click="toSummary()" x-bind:disabled="!plan.count"
                                            x-text="plan.count ? 'Continue with ' + plan.count + (plan.count === 1 ? ' traveller' : ' travellers') : 'Pick at least one'"></button>
                                </div>
                            </div>
                        </div>
                    </div>
                </li>

                {{-- ---------------------------------------------------- 3 cross --}}
                <li class="pt-step" data-step="3" x-bind:class="'is-' + stepState(3)">
                    <button type="button" class="pt-step__head" x-on:click="goto(3)" x-bind:disabled="step === 3 || !canGoto(3)" x-bind:aria-expanded="step === 3">
                        <span class="pt-step__num"><span>3</span></span>
                        <span class="pt-step__text">
                            <span class="pt-step__title">Cross</span>
                            <span class="pt-step__sum" x-show="step > 3" x-cloak>Sent through the portal</span>
                        </span>
                    </button>
                    <div class="pt-step__body" x-show="step === 3" x-cloak>

                        <div class="pt-thumbs">
                            <template x-for="c in [...plan.flovatars, ...plan.flobits]" x-bind:key="c.kind + c.id">
                                <span class="pt-thumb" x-bind:class="'is-' + c.kind" x-bind:title="c.name"><img x-bind:src="c.image" x-bind:alt="c.name" loading="lazy"></span>
                            </template>
                        </div>

                        <dl class="pt-sum">
                            <div><dt>Travelling</dt><dd><b x-text="plan.count + (plan.count === 1 ? ' item' : ' items')"></b><span x-show="plan.riders" x-text="' + ' + plan.riders + (plan.riders === 1 ? ' equipped Flobit' : ' equipped Flobits')"></span></dd></div>
                            <div><dt>From</dt><dd>Flow wallet <span class="pt-mono" x-text="flow.addr"></span></dd></div>
                            <div><dt>To</dt><dd>Solana address <span class="pt-mono pt-break" x-text="destination"></span><em x-show="destinationIsOther"> (not your connected wallet)</em></dd></div>
                            <div>
                                <dt>Solana cost</dt>
                                <dd>
                                    <span x-show="pay.status === 'quoting'"><span class="pt-spin pt-spin--s"></span> Working out the price…</span>
                                    <span x-show="priceText"><b x-text="priceText + ' SOL'"></b>, paid by <span x-text="solWalletName"></span> <span class="pt-mono" x-text="short(sol.payer)"></span></span>
                                    <span x-show="pay.status === 'error'" x-text="pay.error"></span>
                                    <button type="button" class="pt-link" x-show="pay.status === 'error'" x-on:click="requestQuote()">Try again</button>
                                </dd>
                            </div>
                        </dl>
                        <p class="pt-small" x-show="priceText">It pays for creating your items on Solana. Whatever is not used comes back to the paying wallet automatically.</p>
                        <p class="pt-small" x-show="isTestSol && !mock && !paid" x-cloak>Test run on Solana <span x-text="cluster"></span>: switch your Solana wallet to <b x-text="cluster"></b> before you pay (Phantom: Settings, Developer settings, Testnet mode, Solana Devnet).</p>

                        <div class="pt-oneway" role="note">
                            <b>One way. Forever.</b>
                            <span>Once they cross, your items live on Solana. They leave Flow for good and can never come back. Check the Solana address above: it cannot be changed afterwards.</span>
                        </div>

                        <label class="pt-check" x-bind:class="{'is-locked': locked}">
                            <input type="checkbox" x-model="agree" x-bind:disabled="locked">
                            <span>I understand: this is one-way and permanent.</span>
                        </label>

                        <div class="pt-note pt-note--warn" x-show="pay.short && !paid" x-cloak role="alert">
                            <b x-text="'Not enough SOL: you need ' + needText + ' SOL'"></b>
                            <span>Your paying wallet (<span x-text="solWalletName"></span>) holds <span x-text="solBalanceText"></span> SOL.
                                <span x-show="isTestSol">This is Solana <span x-text="cluster"></span>: get free test SOL from <a class="pt-link" href="https://faucet.solana.com" target="_blank" rel="noopener">faucet.solana.com</a>.</span>
                                <span x-show="!isTestSol">Buy SOL in your wallet or send some to it from another wallet or an exchange.</span>
                            </span>
                            <span class="pt-note__actions"><button type="button" class="pt-link" x-on:click="checkSol()">I added SOL: check again</button></span>
                        </div>

                        <div class="pt-note pt-note--warn" x-show="wrongFlowWallet" x-cloak role="alert">
                            <b>Different Flow wallet.</b>
                            <span>This crossing was paid for the Flow wallet <span class="pt-mono" x-text="crossing ? crossing.flow : ''"></span>. Switch back to it in step 2 to send your travellers.</span>
                        </div>

                        <ol class="pt-acts">
                            <li class="pt-act" x-bind:class="{'is-done': paid, 'is-now': !paid}">
                                <span class="pt-act__n">A</span>
                                <div class="pt-act__main">
                                    <button type="button" class="pt-btn pt-btn--wide" x-show="!paid" x-on:click="payNow()" x-bind:disabled="!canPay">
                                        <span x-show="pay.status === 'wallet'">Approve in your Solana wallet…</span>
                                        <span x-show="pay.status === 'confirming'">Confirming your payment…</span>
                                        <span x-show="pay.status !== 'wallet' && pay.status !== 'confirming'" x-text="priceText ? 'Pay ' + priceText + ' SOL' : 'Pay the Solana cost'"></span>
                                    </button>
                                    <p class="pt-act__done" x-show="paid" x-cloak>
                                        <span x-text="'Paid ' + priceText + ' SOL'"></span>
                                        <a class="pt-link" x-show="depositUrl" x-bind:href="depositUrl" target="_blank" rel="noopener">receipt</a>
                                    </p>
                                    <p class="pt-error" x-show="pay.error && step === 3" x-cloak role="alert">
                                        <span x-text="pay.error"></span>
                                        <button type="button" class="pt-link" x-show="pay.status === 'confirming'" x-on:click="settleDeposit()">Check again</button>
                                    </p>
                                </div>
                            </li>
                            <li class="pt-act" x-bind:class="{'is-now': paid, 'is-wait': !paid}">
                                <span class="pt-act__n">B</span>
                                <div class="pt-act__main">
                                    <button type="button" class="pt-btn pt-btn--wide pt-btn--go" x-on:click="send()" x-bind:disabled="!canSend">
                                        <span x-show="tx.status === 'wallet'">Approve in your Flow wallet…</span>
                                        <span x-show="tx.status === 'pending'">Entering the portal…</span>
                                        <span x-show="tx.status !== 'wallet' && tx.status !== 'pending'">Send through the portal</span>
                                    </button>
                                    <p class="pt-small" x-show="!paid">Opens once the Solana cost is paid.</p>
                                    <p class="pt-small" x-show="paid && tx.status === 'idle'" x-cloak>One approval in your Flow wallet. Then your travellers are on their way. Send within <span x-text="expiryHours"></span> hours, or the payment is refunded.</p>
                                    <p class="pt-small" x-show="tx.status === 'pending'" x-cloak>Keep this page open. <a class="pt-link" x-show="!mock && tx.id" x-bind:href="flowTxUrl(tx.id)" target="_blank" rel="noopener">Follow the Flow transaction</a></p>
                                    <p class="pt-error" x-show="tx.status === 'error'" x-cloak role="alert">
                                        <span x-text="tx.error"></span>
                                        <span x-show="paid"> Your payment is kept: you can send again.</span>
                                    </p>
                                    <p class="pt-small" x-show="lowFlow && paid" x-cloak>Your Flow wallet holds <span x-text="flowBalanceText"></span> FLOW. The Flow transaction needs a tiny amount of FLOW for the network.</p>
                                </div>
                            </li>
                        </ol>

                        <div class="pt-code">
                            <button type="button" class="pt-link" x-on:click="showCode = !showCode" x-bind:aria-expanded="showCode" x-text="showCode ? 'Hide the details' : 'What exactly will my wallets approve?'"></button>
                            <div x-show="showCode" x-cloak>
                                <p class="pt-small"><b>A. Solana wallet:</b> one plain transfer of the amount above to the portal service <span class="pt-mono" x-show="pay.relayer" x-text="pay.relayer"></span>. It pays the Solana network for creating your items; the rest is refunded.</p>
                                <p class="pt-small"><b>B. Flow wallet:</b> one transaction that moves the selected items into the portal's locked Flow account<span x-show="config && config.flow.lockAccount"> (<span class="pt-mono" x-text="config ? config.flow.lockAccount : ''"></span>)</span>, with your Solana address. Nobody holds a key to that account, so nothing can come back out.</p>
                                <pre class="pt-pre" x-text="config ? config.flow.txCode : ''"></pre>
                                <p class="pt-small pt-break" x-show="config && config.flow.txCodeSha256">SHA-256: <span class="pt-mono" x-text="config ? config.flow.txCodeSha256 : ''"></span></p>
                            </div>
                        </div>
                    </div>
                </li>

                {{-- ---------------------------------------------------- 4 arrival --}}
                <li class="pt-step" data-step="4" x-bind:class="'is-' + stepState(4)">
                    <div class="pt-step__head pt-step__head--static">
                        <span class="pt-step__num"><span>4</span></span>
                        <span class="pt-step__text">
                            <span class="pt-step__title">Arrival</span>
                        </span>
                    </div>
                    <div class="pt-step__body" x-show="step === 4" x-cloak>

                        <div class="pt-arrive" x-bind:class="'is-' + jobState">
                            <div class="pt-arrive__head">
                                <b x-text="arrived ? 'Welcome to Solana!' : jobStateLabel"></b>
                                <span x-show="progress.total" x-text="progress.done + ' of ' + progress.total + ' arrived'"></span>
                            </div>
                            <div class="pt-progress" role="progressbar" aria-valuemin="0" aria-valuemax="100" x-bind:aria-valuenow="progress.percent"><i x-bind:style="'width:' + (arrived ? 100 : Math.max(4, progress.percent)) + '%'"></i></div>
                            <p class="pt-small" x-show="jobNote" x-text="jobNote" role="status"></p>
                            <p class="pt-small" x-show="!jobNote && !arrived && !needsPayment && !notSent && !stuck">Your travellers are being created on Solana one by one. You can leave: they arrive anyway, and this page remembers the crossing.</p>
                        </div>

                        <div class="pt-note pt-note--warn" x-show="needsPayment" x-cloak>
                            <b>One thing is missing: the Solana cost.</b>
                            <span>Your items are safe in the portal, but they are only created on Solana once the cost is paid. Unused SOL is refunded automatically.</span>
                            <span x-show="!sol.payer">Connect your Solana wallet in step&nbsp;1 below, then come back here.</span>
                            <span x-show="pay.short" x-text="'Not enough SOL: you need ' + needText + ' SOL in your wallet (it holds ' + solBalanceText + ').'"></span>
                            <span class="pt-note__actions">
                                <button type="button" class="pt-btn" x-show="sol.payer" x-on:click="payToComplete()" x-bind:disabled="!canComplete">
                                    <span x-show="pay.status === 'wallet'">Approve in your Solana wallet…</span>
                                    <span x-show="pay.status === 'confirming'">Confirming your payment…</span>
                                    <span x-show="pay.status !== 'wallet' && pay.status !== 'confirming'" x-text="completePriceText ? 'Pay ' + completePriceText + ' SOL to complete' : 'Pay to complete'"></span>
                                </button>
                                <template x-for="w in wallets" x-bind:key="'c' + w.id">
                                    <button type="button" class="pt-btn pt-btn--ghost" x-show="!sol.payer && w.installed" x-on:click="connectSolana(w.id)" x-text="'Connect ' + w.name"></button>
                                </template>
                                <button type="button" class="pt-btn pt-btn--ghost" x-show="mock && !sol.payer" x-on:click="useDemoSolana()">Use a demo Solana wallet</button>
                                <button type="button" class="pt-link" x-show="pay.short" x-on:click="checkSol()">Check again</button>
                            </span>
                            <span class="pt-error" x-show="pay.error" x-text="pay.error" role="alert"></span>
                        </div>

                        <div class="pt-note" x-show="notSent" x-cloak>
                            <b x-text="jobState === 'funded' ? 'Paid, but not sent yet.' : 'This crossing was never started.'"></b>
                            <span x-show="jobState === 'funded'">The Solana cost is paid, but the travellers were not sent through the portal. If nothing is sent within <span x-text="expiryHours"></span> hours of the payment, it is refunded automatically.</span>
                            <span x-show="jobState !== 'funded'">Nothing was paid and nothing was sent. Start a new crossing.</span>
                        </div>

                        <div class="pt-note" x-show="jobState === 'expired'" x-cloak>
                            <b>This crossing expired.</b>
                            <span>It was paid, but no travellers were sent in time, so the payment went back to the paying wallet. Nothing left Flow. Start a new crossing whenever you like.</span>
                        </div>

                        <div class="pt-note pt-note--warn" x-show="jobState === 'needs_review'" x-cloak>
                            <b>We are checking this crossing by hand.</b>
                            <span>Something did not match, so the portal paused it. Your items are safe in the portal and your payment is kept. Send us the reference below if you want to follow up.</span>
                            <span x-show="job && job.review" x-text="job ? job.review : ''"></span>
                        </div>

                        <div class="pt-note pt-note--warn" x-show="jobState === 'failed'" x-cloak>
                            <b>This transaction did not cross.</b>
                            <span x-text="(job && job.error) ? job.error : 'The portal could not accept this Flow transaction.'"></span>
                        </div>

                        <ul class="pt-list">
                            <template x-for="r in arrivals" x-bind:key="r.key">
                                <li class="pt-row" x-bind:class="['is-' + r.status, r.rider ? 'is-rider' : '']">
                                    <span class="pt-thumb" x-bind:class="'is-' + r.kind"><img x-show="r.image" x-bind:src="r.image" alt="" loading="lazy"></span>
                                    <span class="pt-row__text">
                                        <b x-text="r.name"></b>
                                        <span x-text="r.error ? r.error : r.sub"></span>
                                    </span>
                                    <span class="pt-row__state">
                                        <a class="pt-link" x-show="r.link" x-bind:href="r.link" target="_blank" rel="noopener">View on Solana</a>
                                        <span class="pt-chip" x-bind:class="'is-' + r.status" x-text="statusText(r.status)"></span>
                                    </span>
                                </li>
                            </template>
                        </ul>

                        <div class="pt-done" x-show="arrived" x-cloak>
                            <p class="pt-done__money" x-show="costText">
                                <span>The trip cost <b x-text="costText + ' SOL'"></b>.</span>
                                <span x-show="refundText">We sent <b x-text="refundText + ' SOL'"></b> back to the paying wallet<a class="pt-link" x-show="refundUrl && !mock" x-bind:href="refundUrl" target="_blank" rel="noopener"> (refund receipt)</a>.</span>
                            </p>
                            <h3>See them in Phantom</h3>
                            <ol class="pt-howto">
                                <li>Open Phantom and go to <b>Settings</b>.</li>
                                <li>Choose <b>Developer settings</b> and switch on <b>Testnet mode</b>.</li>
                                <li>Pick <b>Solana Devnet</b>.</li>
                                <li>Open the <b>Collectibles</b> tab: your Flovatars are there.</li>
                            </ol>
                            <p class="pt-small">They arrived at <span class="pt-mono pt-break" x-text="destination"></span>.</p>
                        </div>

                        <div class="pt-bar pt-bar--end">
                            <span class="pt-small pt-break">
                                <span x-show="crossing && crossing.txId && !mock"><a class="pt-link" x-bind:href="crossing && crossing.txId ? flowTxUrl(crossing.txId) : '#'" target="_blank" rel="noopener">Flow transaction</a> · </span>
                                Reference <span class="pt-mono" x-text="crossing ? short(crossing.job || crossing.txId) : ''"></span>
                            </span>
                            <button type="button" class="pt-btn" x-bind:class="{'pt-btn--ghost': !arrived}" x-on:click="again()" x-text="arrived ? 'Start another crossing' : 'New crossing'"></button>
                        </div>
                    </div>
                </li>
            </ol>

            {{-- ============================================================ history --}}
            <section class="pt-history" id="crossings">
                <h2>Your crossings</h2>
                <p class="pt-small" x-show="!sol.payer && !flow.addr">Connect a wallet to see the crossings made with it.</p>
                <p class="pt-small" x-show="(sol.payer || flow.addr) && historyState === 'loading'" x-cloak>Looking…</p>
                <p class="pt-small" x-show="(sol.payer || flow.addr) && historyState === 'down'" x-cloak>The list cannot be loaded right now. <button type="button" class="pt-link" x-on:click="loadHistory()">Try again</button></p>
                <p class="pt-small" x-show="(sol.payer || flow.addr) && historyState === 'ok' && !history.length" x-cloak>No crossings yet with these wallets.</p>
                <ul class="pt-list pt-list--history" x-show="history.length" x-cloak>
                    <template x-for="h in history" x-bind:key="h.job">
                        <li class="pt-row">
                            <span class="pt-row__text">
                                <b x-text="h.count + (h.count === 1 ? ' item' : ' items')"></b>
                                <span x-text="historyDate(h)"></span>
                            </span>
                            <span class="pt-row__state">
                                <span class="pt-chip" x-bind:class="'is-' + h.state" x-text="historyLabel(h)"></span>
                                <button type="button" class="pt-btn pt-btn--s" x-bind:class="{'pt-btn--ghost': h.state !== 'awaiting_payment'}" x-on:click="openHistory(h)" x-bind:disabled="!canOpenHistory" x-text="historyAction(h)"></button>
                            </span>
                        </li>
                    </template>
                </ul>
            </section>
        </section>
    </main>

    <footer class="pt-foot">
        <span>Flovatar · the portal runs on Flow {{ $boot['network'] }} and Solana <span x-text="cluster">devnet</span>.</span>
        <a href="https://flovatar.com">flovatar.com</a>
    </footer>
</div>
</body>
</html>
