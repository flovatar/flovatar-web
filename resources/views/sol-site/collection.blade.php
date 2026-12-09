{{--
    A Solana wallet's collection (App\Http\Controllers\Solana\CollectionController, docs/SOLANA-SITE.md §Collection page):
    testnet's Flow collection page (resources/views/collection.blade.php, rendered as it is) with the Solana assets: the
    page script (js/sol-site.js → resources/js/sol-collection) installs the `collectionData` chain mixin before app.js
    starts Alpine, so the same component reads the wallet's Solana items, ĐUST and drip, and claims through the site
    wallet. The page marker (data-sol-page="collection") sits on the "Still on Flow" box, inside the layout.
--}}
@include('sol-site.partials.assets')
@include('collection', $flowData + ['solFlow' => $solFlow, 'solFlowUrl' => $solFlowUrl, 'solPortalUrl' => $solPortalUrl])
