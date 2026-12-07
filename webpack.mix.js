const mix = require('laravel-mix');

const NodePolyfillPlugin = require("node-polyfill-webpack-plugin")

mix.setPublicPath('public/');
/*
 |--------------------------------------------------------------------------
 | Mix Asset Management
 |--------------------------------------------------------------------------
 |
 | Mix provides a clean, fluent API for defining some Webpack build steps
 | for your Laravel applications. By default, we are compiling the CSS
 | file for the application as well as bundling up all the JS files.
 |
 */

mix.webpackConfig({
    plugins: [
        new NodePolyfillPlugin()
    ],
    // Lazy feature bundles (resources/js/app.js FX map) -> public/fx/<code>.js; bin/fx-assets.mjs then moves them to
    // storage/app/fx (served only where the feature is visible, App\Http\Controllers\FxAssetController).
    // (only the one-letter feature chunks; every other chunk keeps Mix's default js/[name].js)
    output: {
        chunkFilename: (pathData) => (/^[a-z]$/.test(String(pathData.chunk && pathData.chunk.name))
            ? 'fx/[name].js?id=[chunkhash]' : 'js/[name].js?id=[chunkhash]'),
    },
});

mix.extend("addWebpackLoaders", (webpackConfig, loaderRules) => {
    loaderRules.forEach((loaderRule) => {
        webpackConfig.module.rules.push(loaderRule);
    });
});

mix.addWebpackLoaders([
    {
        test: /\.glsl$/,
        loader: 'webpack-glsl-loader'
    }
]);

mix.sass('resources/scss/app.scss', 'css/')

// Site v2 (SITE_V2_MODE, App\Support\SiteV2): refreshed look, every rule scoped under body.site-v2; linked by the
// layout only while v2 is active for the request.
mix.sass('resources/scss/v2.scss', 'css/')

// Site v2 homepage stage (WebGL particle teleport + layer reassembly): own bundle, loaded only by home-v2.blade.php.
mix.js('resources/js/home-v2/index.js', 'js/home-v2.js');

// Site v2 transaction loader "The Transtator" (toast + overlay): own bundle, loaded only by partials/v2/tx-loader.blade.php.
mix.js('resources/js/tx-loader/index.js', 'js/tx-loader.js');

// flovatar.com/portal (PORTAL_PAGE_MODE): own stylesheet + script (WebGL porthole + notify form), linked only by portal-page.blade.php.
mix.js('resources/js/portal-page.js', 'js/portal-page.js');
mix.sass('resources/scss/portal-page.scss', 'css/');

mix.js('resources/js/app.js', 'js/');

// The Portal (one-way Flow -> Solana migration page, PORTAL_ENABLED, docs/PORTAL.md): own script + stylesheet, loaded only
// by portal.blade.php (the script before app.js: it registers its Alpine component and uses app.js's Alpine + FCL).
mix.js('resources/js/portal/index.js', 'js/portal.js');
mix.sass('resources/scss/portal.scss', 'css/');
// the site's v2 navigation + footer round the Portal on the Solana host (the page has its own document, no app.css /
// v2.css): just their rules, docs/PORTAL.md § Site navigation
mix.sass('resources/scss/portal-site.scss', 'css/');
// FUB on Solana (SOLANA_FUB, host-only, docs/SOLANA-FUB.md): own script + stylesheet, loaded only by resources/views/solfub
// (the script before app.js: it registers its Alpine components and uses app.js's Alpine).
mix.js('resources/js/solfub/index.js', 'js/solfub.js');
mix.sass('resources/scss/solfub.scss', 'css/');

// Asteroid Islands on Solana (/islands of the Solana host, docs/SOLANA-ISLANDS.md): own bundle + stylesheet, own Alpine
mix.js('resources/js/sol-islands/index.js', 'js/sol-islands.js');
mix.sass('resources/scss/sol-islands.scss', 'css/');
// its builder at /builder/asteroid of the Solana host (the Flow testnet builder v2 + the Solana adapter; site layout,
// registers its Alpine component before app.js starts Alpine)
mix.js('resources/js/sol-asteroid/index.js', 'js/sol-asteroid.js');
mix.sass('resources/scss/sol-asteroid.scss', 'css/');
// its WebGL belt on the Solana site host (/islands in the site layout; scene = ../islands/belt/*, lazy chunk)
mix.js('resources/js/sol-belt/index.js', 'js/sol-belt.js');
mix.sass('resources/scss/sol-belt.scss', 'css/');
// its island page /islands/{serial} on the Solana site host (the Flow testnet island page + the Solana adapter + the
// island's FUB; site layout, registers its Alpine components before app.js starts Alpine)
mix.js('resources/js/sol-island/index.js', 'js/sol-island.js');
mix.sass('resources/scss/sol-island.scss', 'css/');

// Solana data pages (showroom / collection / item + owner tools on the Solana host, SOLANA_SITE_DATA, docs/SOLANA-SITE.md)
mix.js('resources/js/sol-site/index.js', 'js/sol-site.js');
mix.sass('resources/scss/sol-site.scss', 'css/');
// Flovatar market on Solana (/market + /get-dust of the Solana host, docs/SOLANA-MARKET.md): own bundle + small sheet
// on top of the islands stylesheet
mix.js('resources/js/sol-market/index.js', 'js/sol-market.js');
mix.sass('resources/scss/sol-market.scss', 'css/');
// Wallet of the Solana host (window.FlovatarWallet + the v2 navigation wallet, docs/SOLANA-SITE.md §Wallet): own bundle,
// loaded by the layout on the Solana host only, before app.js.
mix.js('resources/js/sol-wallet/index.js', 'js/sol-wallet.js');
// its /wallet page (balances, tokens, Add SOL, Send SOL / ĐUST; docs/SOLANA-SITE.md §Wallet page): own small bundle + sheet
mix.js('resources/js/sol-wallet/page.js', 'js/sol-wallet-page.js');
mix.sass('resources/scss/sol-wallet-page.scss', 'css/');
// its picker on the Asteroid Islands pages (own document, no v2.css): v2 tokens + the wallet rules only
mix.sass('resources/scss/sol-wallet-islands.scss', 'css/');
// W1 Solana pages with SOLANA_SITE_DATA (ĐUST wallet panel + drip claim, rankings, activity, Solana home section)
mix.js('resources/js/sol-dust/index.js', 'js/sol-dust.js');
mix.js('resources/js/sol-packs/index.js', 'js/sol-packs.js');
mix.sass('resources/scss/sol-w1.scss', 'css/');

// Standalone feature scripts (own <script> tag, not app.js chunks): moved to storage/app/fx with the bundles above and
// served by FxAssetController only where the feature is visible (k = takeover layer, j = avatar overlay tool,
// a = account-menu admin entry, Stealth::adminEntry).
mix.js('resources/js/standalone/takeover.js', 'fx/k.js');
mix.js('resources/js/standalone/pfp-tool.js', 'fx/j.js');
mix.js('resources/js/standalone/admin-entry.js', 'fx/a.js');

// Per-feature stylesheets for the lazy bundles (moved out of public/ by bin/fx-assets.mjs)
['p', 'i', 'u', 'r'].forEach((code) => mix.sass(`resources/scss/fx/${code}.scss`, 'fx/'));
    // .postCss('resources/css/app.css', 'public/css', [
    //     require('postcss-import'),
    //     require('tailwindcss')('./tailwind.config.js'),
    // ]);

if (mix.inProduction()) {
    // Headless releases must not fail after compilation while launching a desktop notifier.
    mix.disableNotifications();
    mix.version();
}
