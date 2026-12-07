{{--
    Rankings of the Solana host (SolanaPagesController::rankings, App\Support\SolanaData, docs/SOLANA-SITE.md §Rankings):
    rarest Flovatars on Solana (Flow rarity score), wallets with the most Flovatars, largest ĐUST holders. Read model +
    server RPC, cached; the same for every visitor.
--}}
@php($short = fn ($a) => \App\Chain\Solana\SolSite::short($a))
<x-guest-layout>
    @push('head-scripts')
        <link rel="stylesheet" href="{{ \App\Support\SolanaLogin::asset('css/sol-site.css') }}">
        <link rel="stylesheet" href="{{ \App\Support\SolanaLogin::asset('css/sol-w1.css') }}">
    @endpush
    <section class="v2-sec sw-rank" data-sol-page="rankings">
        <div class="v2-wrap">
            <p class="v2-kicker"><span aria-hidden="true">&#9670;</span> Flovatar on Solana</p>
            <h1 class="v2-giant">Rankings</h1>
            <p class="v2-lede">Who holds what on Solana. Items still on Flow are not counted here: bring yours over with the <a href="{{ \App\Support\Chain::portalUrl() }}">Portal</a>.</p>

            <h2 class="sol-h2">Rarest Flovatars</h2>
            @if(! $rarest)
                <div class="v2-card sol-empty" data-empty="rarest"><p>No Flovatars on Solana yet.</p></div>
            @else
                <ol class="sw-rank__grid">
                    @foreach($rarest as $i => $f)
                        <li class="v2-card sw-rank__card">
                            <a href="{{ $f['url'] }}" class="sw-item">
                                <span class="sw-rank__n">{{ $i + 1 }}</span>
                                @if($f['image'] !== '')<img src="{{ $f['image'] }}" alt="" width="56" height="56" loading="lazy">@endif
                                <span><b>#{{ $f['flow_id'] }}</b>@if($f['name'] !== '' && ! str_contains($f['name'], '#')) · {{ \Illuminate\Support\Str::limit($f['name'], 22) }}@endif
                                    <small class="sol-note">Score {{ number_format($f['score'], 2) }} · {{ $f['legendary'] }} legendary · {{ $f['epic'] }} epic · {{ $f['rare'] }} rare</small></span>
                            </a>
                        </li>
                    @endforeach
                </ol>
            @endif

            <div class="sw-rank__cols">
                <div>
                    <h2 class="sol-h2">Top collectors</h2>
                    @if(! $collectors)
                        <div class="v2-card sol-empty" data-empty="collectors"><p>Nobody holds a Flovatar on Solana yet.</p></div>
                    @else
                        <table class="sw-table" data-rank="collectors">
                            <thead><tr><th>#</th><th>Wallet</th><th>Flovatars</th><th>All items</th></tr></thead>
                            <tbody>
                                @foreach($collectors as $i => $c)
                                    <tr><td>{{ $i + 1 }}</td><td><a class="sol-mono" href="/collection/{{ $c['owner'] }}">{{ $short($c['owner']) }}</a></td><td>{{ number_format($c['flovatar']) }}</td><td>{{ number_format($c['total']) }}</td></tr>
                                @endforeach
                            </tbody>
                        </table>
                    @endif
                </div>
                <div>
                    <h2 class="sol-h2">ĐUST holders</h2>
                    @if(! $holders)
                        <div class="v2-card sol-empty" data-empty="holders"><p>No ĐUST balances to show right now.</p></div>
                    @else
                        <table class="sw-table" data-rank="holders">
                            <thead><tr><th>#</th><th>Wallet</th><th>ĐUST</th></tr></thead>
                            <tbody>
                                @foreach($holders as $i => $h)
                                    <tr><td>{{ $i + 1 }}</td><td><a class="sol-mono" href="/transactions/{{ $h['owner'] }}">{{ $short($h['owner']) }}</a></td><td>{{ \App\Support\SolanaData::formatDust($h['amount_e8']) }}</td></tr>
                                @endforeach
                            </tbody>
                        </table>
                        <p class="sol-note sw-small">Largest ĐUST accounts on Solana; program vaults (Portal claims, drip) can appear here.</p>
                    @endif
                </div>
            </div>
        </div>
    </section>
</x-guest-layout>
