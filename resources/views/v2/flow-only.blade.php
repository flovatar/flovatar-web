{{--
    "This feature lives on Flow" (App\Http\Middleware\FlowOnlyOnSolana, config solana_site.flow_only, docs/SOLANA-SITE.md):
    what the Solana host shows for a Flow-only feature (treasure hunt, Dapper / Flow wallet pages, Flow sales…), with a
    link to the same path on the Flow host. Static-safe (same page for every visitor of the URL).
--}}
<x-guest-layout>
    <section class="v2-sec v2-flow-only">
        <div class="v2-wrap">
            <p class="v2-kicker"><span aria-hidden="true">&#9679;</span> Flow only</p>
            <h1 class="v2-giant">This feature lives on Flow</h1>
            <p class="v2-lede">You are on Flovatar Solana. This page belongs to the Flow side of Flovatar{{ $flowHost !== '' ? ' ('.$flowHost.')' : '' }}: open it there with your Flow wallet.</p>
            <p class="v2-flow-only__ctas">
                <a class="v2-btn" href="{{ $flowUrl }}" data-flow-only-link>Open it on Flow</a>
                <a class="v2-btn v2-btn--ghost" href="/">Back to Flovatar Solana</a>
            </p>
        </div>
    </section>
</x-guest-layout>
