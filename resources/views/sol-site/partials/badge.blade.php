{{--
    Chain badge of an item on the Solana site (docs/SOLANA-SITE.md §F2): "On Solana" (violet) / "On Flow" (green).
    $chain = 'solana' | 'flow'
--}}
<span class="sol-badge sol-badge--{{ $chain }}" data-chain="{{ $chain }}">@if($chain === 'solana')<span aria-hidden="true">&#9670;</span> On Solana @else<span aria-hidden="true">&#9679;</span> On Flow @endif</span>
