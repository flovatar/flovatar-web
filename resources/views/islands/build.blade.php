<x-guest-layout>
{{-- Asteroid Islands builder v2 (ISLANDS_MODE; KB notes/islands-build.md §E). Layout and interaction follow the Sportvatar
     builder: category tabs (TerraKits, scene layers, Tint) with thumbnail grids, an info card, a big live preview with a tool
     bar, then review + sign in a dialog. Static shell, no user data: the wallet is read and the terraform transaction is
     signed in the browser (resources/js/app/islands.js islandsBuilder). Redeem only: 1 TerraKit -> island of that
     rarity, 5 same-rarity TerraKits -> next tier. The TerraKits are burned. No fees. No size figures for users. --}}
@include('islands.partials.builder')
</x-guest-layout>
