<?php

/*
 * Flow EVM metadata (EVM-A, 2026-11): the ERC-721 tokenURI / contractURI JSON documents served by JsonController +
 * App\Support\EvmMetadata (/flovatars/json/{id}, /evm/collections/{slug}.json, ...). The mainnet contracts point at
 * them and items are already bridged on mainnet, so they stay. The bridge UI (item-page panel, profile holdings, /evm
 * gallery) was removed in Dec 2026 (EVM_BRIDGE_UI is gone). Everything is derived from FLOW_NETWORK.
 */
$network = env('FLOW_NETWORK', 'emulator');
$mainnet = $network === 'mainnet';
$flv = env('MIX_CONTRACT_FLOW', $mainnet ? '0x921ea449dffec68a' : '0x2c6a4c4342aeca55');
$spv = env('EVM_SPORTVATAR_ADDRESS', $mainnet ? '0xca5c31c0c03e11be' : '0xc80df59e5354ca8a');
$id = fn ($addr, $name) => 'A.'.preg_replace('/^0x/', '', $addr).'.'.$name.'.NFT';

return [
    // image for wallets: CDN PNG renders exist on mainnet; testnet uses the live SVG endpoints of this site
    'image_cdn' => (bool) env('EVM_IMAGE_CDN', $mainnet),
    'royalty_bps' => 500,
    // collections, keyed by the slug used in /evm/collections/{slug}.json
    'collections' => [
        'flovatar' => ['type' => $id($flv, 'Flovatar'), 'name' => 'Flovatar', 'symbol' => 'FLVT', 'path' => 'flovatars', 'json' => 'flovatars/json'],
        'flobits' => ['type' => $id($flv, 'FlovatarComponent'), 'name' => 'Flovatar Component (Flobits)', 'symbol' => 'FLVC', 'path' => 'components', 'json' => 'components/json'],
        'flobots' => ['type' => $id($flv, 'Flobot'), 'name' => 'Flobot', 'symbol' => 'FLBT', 'path' => 'flobots', 'json' => 'flobots/json'],
        'collectibles' => ['type' => $id($flv, 'FlovatarDustCollectible'), 'name' => 'Flovatar Dust Collectible (Likee)', 'symbol' => 'FLDC', 'path' => 'collectibles', 'json' => 'collectibles/json'],
        'accessories' => ['type' => $id($flv, 'FlovatarDustCollectibleAccessory'), 'name' => 'Flovatar Dust Collectible Accessory', 'symbol' => 'FLDA', 'path' => null, 'json' => 'accessories/json'],
        'sportvatars' => ['type' => $id($spv, 'Sportvatar'), 'name' => 'Sportvatar', 'symbol' => 'SPTV', 'path' => null, 'json' => null, 'site' => $mainnet ? 'https://sportvatar.com' : 'https://testnet.sportvatar.com'],
        'sportbits' => ['type' => $id($spv, 'Sportbit'), 'name' => 'Sportbit', 'symbol' => 'SPTB', 'path' => null, 'json' => null, 'site' => $mainnet ? 'https://sportvatar.com' : 'https://testnet.sportvatar.com'],
    ],
];
