{{--
    A Flow builder page on the Solana host (App\Http\Controllers\Solana\BuilderController): the Flow view renders exactly
    as it does on the Flow (testnet) site; the Solana assets (window.SOL_SITE.builders + js/sol-site.js) swap only its
    wallet / inventory / chain calls (resources/js/sol-builders). No extra UI: the wallet is in the header, the ĐUST
    balance + drip on /dust. The hidden marker tells the page script it is a builder page.
--}}
@include('sol-site.partials.assets')
<div hidden data-sol-page="builder" data-sol-builder="{{ $kind }}"></div>
@include($flowView, $flowData)
