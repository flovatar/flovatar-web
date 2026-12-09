{{--
    flovatar.com/portal on the Flow host (PORTAL_PAGE_MODE = tease | announced | live | paused; off = 404). App\Support\PortalPage,
    PortalPageController, docs/PORTAL-PAGE.md. Copy: ~/work/campaign/web/PORTAL-PAGE-COPY.md (Flow = home; "Solana" said
    plainly here; no deadline, no price). Same markup for every visitor of a mode (edge-cacheable). Own stylesheet + script
    (css/portal-page.css, js/portal-page.js: the WebGL porthole + the notify form), everything scoped under .pp, so the page
    looks the same inside the v1 and the v2 navigation.
--}}
@php
    $isTease = $mode === 'tease';
    $isAnnounced = $mode === 'announced';
    $notOpen = $isTease || $isAnnounced; // the crossing is not open yet: notify + test run, no steps
    $isLive = $mode === 'live';
    $isPaused = $mode === 'paused';
    $opensWhen = $opensWhen ?? 'January–February 2027';
    // campaign reveals (controller, PORTAL_PAGE_REVEAL_*_AT): before S12/S13 the not-yet-open copy names neither the FUB nor Desiglicious
    $reveal = $reveal ?? ['fub' => true, 'desiglicious' => true];
    $revealFub = (bool) ($reveal['fub'] ?? false);
    $title = $isLive ? 'The Portal is open · Flovatar' : 'The Portal · Flovatar';
    // PROPOSED copy (tease fix + announced mode, ENG-1 2026-12-09): Luca's OK pending
    $description = match (true) {
        $isTease => 'The terraforming expedition found a new home on the other side. The Portal opens with the Solana mainnet launch, targeted for '.$opensWhen.'. Try the test run now.',
        $isAnnounced => 'The expedition made it to the other side: Solana. Crossing not open yet: targeted for '.$opensWhen.', with the Solana mainnet launch. Explore the test site today.',
        default => 'Take your Flovatar to the other side: one way, one to one, no rush. Five years after launch, a second start.',
    };
    $pageUrl = \App\Support\Chain::flowUrl().'/portal';
    $og = $ogImage !== '' ? $ogImage : 'https://flovatar.com/images/share.png';
@endphp
@push('og')
    <meta property="og:title" content="{{ $title }}" />
    <meta property="og:description" content="{{ $description }}" />
    <meta property="og:url" content="{{ $pageUrl }}" />
    <meta property="og:site_name" content="Flovatar" />
    <meta property="og:image" content="{{ $og }}" />
@if($ogImage !== '')
    <meta property="og:image:width" content="1600" />
    <meta property="og:image:height" content="900" />
@endif
    <meta name="twitter:card" content="summary_large_image" />
    <meta name="twitter:image" content="{{ $og }}" />
@endpush
<x-guest-layout>
    <x-slot name="title">{{ $title }}</x-slot>
    <x-slot name="description">{{ $description }}</x-slot>
    <x-slot name="head">
    <link rel="stylesheet" href="{{ \App\Support\PortalPage::asset('css/portal-page.css') }}">
    <script src="{{ \App\Support\PortalPage::asset('js/portal-page.js') }}" defer></script>
    </x-slot>

<div class="pp pp--{{ $mode }}" data-portal-page="{{ $mode }}">
    <svg width="0" height="0" style="position:absolute" aria-hidden="true" focusable="false">
        <symbol id="pp-i-oneway" viewBox="0 0 24 24"><path d="M3 12h15M12 6l6 6-6 6M21 4v16"/></symbol>
        <symbol id="pp-i-time" viewBox="0 0 24 24"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></symbol>
        <symbol id="pp-i-crew" viewBox="0 0 24 24"><circle cx="8" cy="8" r="3"/><circle cx="16" cy="8" r="3"/><path d="M2.5 20c.6-3.4 2.8-5.5 5.5-5.5s4.9 2.1 5.5 5.5M10.5 20c.6-3.4 2.8-5.5 5.5-5.5s4.9 2.1 5.5 5.5"/></symbol>
        <symbol id="pp-i-shield" viewBox="0 0 24 24"><path d="M12 2.5l8 3v6c0 5-3.4 8.6-8 10-4.6-1.4-8-5-8-10v-6z"/><path d="M12 8v5M12 16v.5"/></symbol>
        <symbol id="pp-i-check" viewBox="0 0 24 24"><path d="M4 12.5l5 5L20 6.5"/></symbol>
    </svg>

@if($isPaused)
    <div class="pp-banner" role="status">
        <div class="pp-wrap">
            <p>The portal is closed for a moment. Anything mid-crossing finishes or is refunded automatically.</p>
        </div>
    </div>
@endif

    <section class="pp-hero">
        <div class="pp-wrap pp-hero__grid">
            <div class="pp-hero__text">
@if($isTease)
                <p class="pp-eyebrow">CONTACT RESTORED</p>
                <h1 class="pp-h1">The Portal</h1>
                {{-- PROPOSED (was "The way through opens on the anniversary.") --}}
                <p class="pp-sub">The terraforming expedition got lost, slipped through a wormhole and found a new home on the other side. The way through opens with the Solana mainnet launch, targeted for {{ $opensWhen }}.</p>
                <div class="pp-ctas">
                    <a class="pp-btn" href="#notify" data-pp-cta="notify">Get notified</a>
                    <a class="pp-btn pp-btn--ghost" href="{{ $testRunUrl }}" data-pp-cta="test-run">Try the test run</a>
                </div>
@elseif($isAnnounced)
                {{-- PROPOSED copy, announced mode (S11): Luca's OK pending --}}
                <p class="pp-eyebrow">CONTACT CONFIRMED</p>
                <h1 class="pp-h1">The Portal</h1>
                <p class="pp-sub">The expedition made it through. The other side is Solana, and that's where Flovatar builds next. When it opens, the crossing is one way, one to one, and there's no rush.</p>
                <p class="pp-status" data-pp-status><strong>Crossing not open yet.</strong> Targeted for {{ $opensWhen }}, with the Solana mainnet launch.</p>
                <div class="pp-ctas">
                    <a class="pp-btn" href="#notify" data-pp-cta="notify">Get notified</a>
                    <a class="pp-btn pp-btn--ghost" href="{{ $testRunUrl }}" data-pp-cta="test-run">Explore the test site</a>
                </div>
                <p class="pp-small">Nothing to do today. Your Flovatar keeps working at home on Flow.</p>
@else
                <p class="pp-eyebrow">16 DEC 2021 &rarr; 16 DEC 2026</p>
                <h1 class="pp-h1">{{ $isLive ? 'The Portal is open' : 'The Portal' }}</h1>
                <p class="pp-sub">Five years after the first Flovatars came to life, they can cross to the other side. One way, one to one, and no rush: the portal stays open.</p>
                <div class="pp-ctas">
@if($isLive)
                    <a class="pp-btn" href="{{ $crossingUrl }}" data-pp-cta="start">Start crossing</a>
@else
                    <button class="pp-btn" type="button" disabled aria-disabled="true" data-pp-cta="start">Start crossing</button>
@endif
                    <a class="pp-btn pp-btn--ghost" href="{{ $isPaused ? '#notify' : '#how' }}" data-pp-cta="{{ $isPaused ? 'notify' : 'how' }}">{{ $isPaused ? 'Get notified' : 'How it works' }}</a>
                </div>
                <p class="pp-small">Nothing to do today if you're not ready. Your Flovatar keeps working at home.</p>
@endif
            </div>
            <div class="pp-hero__art" aria-hidden="true">
                <div class="pp-gate" data-pp-gate data-phase="{{ $isLive ? 'ready' : 'idle' }}">
                    <div class="pp-gate__still"><span class="pp-gate__core"></span></div>
                    <canvas class="pp-gate__gl"></canvas>
                </div>
            </div>
        </div>
    </section>

@if($isPaused)
    @include('partials.portal-page.notify')
@endif

@if(! $notOpen)
    <section class="pp-sec pp-sec--band" id="how">
        <div class="pp-wrap">
            <h2 class="pp-h2">How it works</h2>
            <ol class="pp-steps">
                <li class="pp-step">
                    <span class="pp-step__n" aria-hidden="true">1</span>
                    <h3 class="pp-h3">Pick where you land</h3>
                    <p>The easiest: an account made with your email and Face ID or fingerprint. No app, no recovery phrase to write down, export it any time. Or use the Solana wallet you already have.</p>
                </li>
                <li class="pp-step">
                    <span class="pp-step__n" aria-hidden="true">2</span>
                    <h3 class="pp-h3">Add a little SOL for the trip</h3>
                    <p>It pays for creating your items on Solana. The page shows the exact amount first, and unused SOL comes back to you automatically.</p>
                    <p class="pp-step__more">{{ $cardFunding ? 'Add SOL with card or Apple Pay' : 'Send SOL to the address shown' }}</p>
                </li>
                <li class="pp-step">
                    <span class="pp-step__n" aria-hidden="true">3</span>
                    <h3 class="pp-h3">Pick your Flovatars</h3>
                    <p>Up to 20 items per crossing. The Flobits they wear and their Inbox travel inside.</p>
                </li>
                <li class="pp-step">
                    <span class="pp-step__n" aria-hidden="true">4</span>
                    <h3 class="pp-h3">Approve one transaction from your Flow account</h3>
                    <p>Same number, same traits, on the other side, usually within a few minutes. You'll see each item arrive.</p>
                </li>
            </ol>

            <div class="pp-check">
                <h3 class="pp-h3">Before you cross</h3>
                <ul>
                    <li><svg class="pp-ico" aria-hidden="true"><use href="#pp-i-check"/></svg>Unlist any Flovatar that's for sale (listed items can't cross).</li>
                    <li><svg class="pp-ico" aria-hidden="true"><use href="#pp-i-check"/></svg>Use Flow Wallet on the Flow side. On Dapper? Wait for the snapshot claim: nobody is left behind.</li>
                    <li><svg class="pp-ico" aria-hidden="true"><use href="#pp-i-check"/></svg>Flovatar on Flow EVM? Bridge it back to Flow first.</li>
                    <li><svg class="pp-ico" aria-hidden="true"><use href="#pp-i-check"/></svg>Crossing is one way. Take your time.</li>
                </ul>
@if($isLive)
                <a class="pp-btn pp-btn--sm" href="{{ $crossingUrl }}" data-pp-cta="start-2">Start crossing</a>
@endif
            </div>
        </div>
    </section>
@endif

    <section class="pp-sec pp-story" id="story">
        <div class="pp-wrap">
            <div class="pp-story__text">
                <p class="pp-quote">Two years of silence. Then a signal from the Kaax Belt: &ldquo;Loud and clear, Control. We're home.&rdquo;</p>
                <p>The expedition's ship slipped into an uncharted porthole on the Meta Highway. On the other side they found rocks that can hold life: the Asteroid Islands. That's where Flovatar builds next, with more room to build: {{ \App\Support\PortalPage::nextChapter($reveal) }}.</p>
                <p>In real life, the other side is <strong>Solana</strong>. Your Flovatar can cross one way, one to one: same number, same traits, the Flobits it wears.</p>
            </div>
            <ul class="pp-cards">
                <li class="pp-card">
                    <svg class="pp-card__ico" aria-hidden="true"><use href="#pp-i-oneway"/></svg>
                    <h3 class="pp-h3">One way, one to one</h3>
                    <p>Your Flovatar arrives with the same number, the same traits, the Flobits it wears and whatever waits in its Inbox. The Flow copy goes into a locked account nobody can open.</p>
                </li>
                <li class="pp-card">
                    <svg class="pp-card__ico" aria-hidden="true"><use href="#pp-i-time"/></svg>
                    <h3 class="pp-h3">No rush</h3>
                    <p>The portal stays open. Nothing to do if you're not ready: your Flovatar keeps working at home.</p>
                </li>
                <li class="pp-card">
                    <svg class="pp-card__ico" aria-hidden="true"><use href="#pp-i-crew"/></svg>
                    <h3 class="pp-h3">Nobody is left behind</h3>
                    <p>Can't cross from your account (Dapper, for example)? A snapshot claim comes later.</p>
                </li>
            </ul>
        </div>
    </section>

@if($notOpen)
    <section class="pp-sec pp-sec--band pp-pair">
        <div class="pp-wrap pp-pair__grid">
            <div class="pp-panel pp-testrun">
@if($isAnnounced)
                {{-- PROPOSED copy, announced mode --}}
                <h3 class="pp-h3 pp-h3--lg">Explore the other side today: the test site</h3>
                <p>solana.flovatar.com runs on Solana's test network: {{ $revealFub ? 'the Islands, the FUB, the builders and the market' : 'the Islands, the builders and the market' }}, with test copies that have no value. Nothing there is permanent, and nothing carries over to mainnet.</p>
                <a class="pp-btn pp-btn--ghost" href="{{ $testRunUrl }}" data-pp-cta="test-run-2">Explore the test site</a>
@else
                <h3 class="pp-h3 pp-h3--lg">Feel it first: the test run</h3>
                <p>Take a test Flovatar and a TerraKit from the Flow testnet to Solana's test network and build an island. Play money, nothing real crosses.</p>
                <a class="pp-btn pp-btn--ghost" href="{{ $testRunUrl }}" data-pp-cta="test-run-2">Open the test run</a>
                <p class="pp-small">Test items: get them in Pack Rewind on testnet.flovatar.com.</p>
@endif
            </div>
            @include('partials.portal-page.notify', ['inPair' => true])
        </div>
    </section>
@endif

    <section class="pp-sec pp-faq" id="faq">
        <div class="pp-wrap pp-faq__grid">
            <h2 class="pp-h2">Questions</h2>
            <div class="pp-faq__list">
                <details class="pp-qa">
                    <summary>Is Flovatar moving to Solana?</summary>
                    <p>Flovatar's next chapter is built on Solana: {{ \App\Support\PortalPage::nextChapter($reveal, 'the Asteroid Islands') }}. It gives us more room to build. Your Flovatar can come along through the Portal {{ $notOpen ? 'once it opens, whenever you\'re ready' : 'whenever you\'re ready' }}; until then it keeps working on Flow, its home.</p>
                </details>
@if(! $isPaused)
                <details class="pp-qa">
                    <summary>When does the Portal open?</summary>
@if($notOpen)
                    {{-- PROPOSED (was "On the anniversary.") --}}
                    <p>{{ $isAnnounced ? 'Not yet: the' : 'The' }} crossing is targeted for {{ $opensWhen }}, with the Solana mainnet launch. Get notified above and we'll ping you the day it opens.</p>
@else
                    <p>It's open, and it stays open.</p>
@endif
                </details>
@endif
                <details class="pp-qa">
                    <summary>Is it one way?</summary>
                    <p>Yes. The Flow copy goes into a locked account nobody can open (all keys revoked, visible on chain), so the Flovatar on the other side is the only one.</p>
                </details>
                <details class="pp-qa">
                    <summary>Do I have to cross now?</summary>
                    <p>No. There's nothing to do today if you're not ready. Your Flovatar keeps working at home, and the portal stays open.</p>
                </details>
                <details class="pp-qa">
                    <summary>What travels with my Flovatar?</summary>
                    <p>Same number, same traits, the Flobits it wears and whatever is in its Inbox. The portal shows exactly what can cross before you start; anything not listed yet stays safe at home.</p>
                </details>
                <details class="pp-qa">
                    <summary>What do I need?</summary>
                    <p>A Flow Wallet account on the Flow side, a place to land on Solana (the email + Face ID account the page makes for you, or your own Solana wallet) and a little SOL for the trip. The page shows the exact amount first; unused SOL comes back.</p>
                </details>
                <details class="pp-qa">
                    <summary>I'm on Dapper / I can't cross from my account.</summary>
                    <p>Nobody is left behind. If you can't cross from your account, there will be a snapshot claim later. We'll announce it here and on @flovatar.</p>
                </details>
                <details class="pp-qa">
                    <summary>What's the email + Face ID account?</summary>
                    <p>An account on Solana made with your email and a passkey (Face ID, fingerprint or Windows Hello), run by our account provider Privy. No app to install, no recovery phrase to write down, and you can export it to Phantom, Solflare or Backpack any time.</p>
                </details>
@if(! $notOpen)
                <details class="pp-qa">
                    <summary>How long does a crossing take?</summary>
                    <p>Usually a few minutes after your Flow transaction is sealed. If something stalls, nothing is lost: the portal finishes the crossing or refunds your SOL automatically.</p>
                </details>
@endif
@if(! $isTease)
                <details class="pp-qa">
@if($revealFub)
                    <summary>What about ĐUST, Islands and the FUB?</summary>
                    <p>They're coming to the other side. Try the Islands and the FUB in the test run today at <a href="{{ $testRunUrl }}">solana.flovatar.com</a>; the real ones {{ $isAnnounced ? 'arrive with mainnet and are' : 'are' }} announced here first.</p>
@else
                    <summary>What about the Islands and TerraKits?</summary>
                    <p>Every TerraKit becomes an island on the other side. Try the Islands on the test site today at <a href="{{ $testRunUrl }}">solana.flovatar.com</a>; the real ones {{ $isAnnounced ? 'arrive with mainnet and are' : 'are' }} announced here first.</p>
@endif
                </details>
@endif
            </div>
        </div>
    </section>

    <section class="pp-sec pp-sec--tight">
        <div class="pp-wrap">
            <aside class="pp-scam" aria-labelledby="pp-scam-title">
                <svg class="pp-scam__ico" aria-hidden="true"><use href="#pp-i-shield"/></svg>
                <div>
                    <h2 class="pp-h3 pp-h3--lg" id="pp-scam-title">Only here</h2>
                    <p>The Portal lives only at flovatar.com/portal (test run: solana.flovatar.com). We will never DM you a portal link, never ask for your seed or recovery phrase, and nothing about the Portal is ever urgent. If it isn't flovatar.com, it isn't us.</p>
                </div>
            </aside>
        </div>
    </section>
</div>
</x-guest-layout>
