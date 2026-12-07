{{--
    Chain pill of the v2 navigation (App\Support\Chain, docs/SOLANA-SITE.md): which chain this site is on, at a glance,
    next to the wallet button; stays in the top bar on phones (outside the burger panel). The menu offers the same page on
    the other chain's host and the Portal. A <details> element: works without JS; Alpine only closes it on outside
    click / Esc. Static-safe (same markup for every visitor of a URL).
--}}
@php($pillChain = \App\Support\Chain::current())
@php($pillOther = $pillChain === \App\Support\Chain::SOLANA ? \App\Support\Chain::FLOW : \App\Support\Chain::SOLANA)
<details class="v2-chain v2-chain--{{ $pillChain }}" data-chain="{{ $pillChain }}" x-data @click.outside="$el.removeAttribute('open')" @keydown.escape="$el.removeAttribute('open')">
    <summary class="v2-chain__pill" aria-label="You are on Flovatar {{ \App\Support\Chain::label($pillChain) }}. Switch chain"><span class="v2-chain__glyph" aria-hidden="true">{{ $pillChain === \App\Support\Chain::SOLANA ? '◆' : '●' }}</span><span class="v2-chain__name">{{ \App\Support\Chain::label($pillChain) }}</span></summary>
    <div class="v2-chain__menu">
        <p class="v2-chain__now">You are on Flovatar <b>{{ \App\Support\Chain::label($pillChain) }}</b></p>
        <a class="v2-chain__item" href="{{ \App\Support\Chain::samePageOnOtherChain() }}" data-chain-switch="{{ $pillOther }}"><span class="v2-chain__glyph v2-chain__glyph--{{ $pillOther }}" aria-hidden="true">{{ $pillOther === \App\Support\Chain::SOLANA ? '◆' : '●' }}</span>Same page on {{ \App\Support\Chain::label($pillOther) }}</a>
        <a class="v2-chain__item" href="{{ \App\Support\Chain::portalUrl() }}" data-chain-portal>Bring your items &rarr; Portal</a>
    </div>
</details>
