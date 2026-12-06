{{-- Wallet picker: the Face ID account first (Privy, from the portal package), then Phantom / Solflare / Backpack --}}
<template x-if="walletOpen">
<div class="fub-modal" @keydown.escape.window="walletOpen = false" data-solfub="wallet-dialog">
    <div class="fub-modal_back" @click="walletOpen = false" aria-hidden="true"></div>
    <div class="fub-modal_box sf-wallets" role="dialog" aria-modal="true" aria-labelledby="sf-wallet-title">
        <h3 id="sf-wallet-title">Connect a Solana account</h3>
        <p class="muted" x-text="'Solana ' + (BOOT.cluster || '') + (BOOT.cluster === 'devnet' ? ': test network, nothing here is real money.' : '')"></p>
        <template x-if="face.can && !MOCK">
            <div class="sf-face">
                <template x-if="!face.stage">
                    <div>
                        <button type="button" class="fub-btn sf-face-btn" @click="faceStart()" data-solfub="face-start">Use my Face ID account</button>
                        <button type="button" class="isl-link" @click="facePasskey()" :disabled="!!face.busy">I already have one: sign in with my passkey</button>
                    </div>
                </template>
                <template x-if="face.stage === 'email'">
                    <form class="fub-row" @submit.prevent="faceSend()"><input type="email" class="fub-input" x-model="face.email" placeholder="you@example.com" aria-label="Email" required><button class="fub-btn" :disabled="!!face.busy">Send code</button></form>
                </template>
                <template x-if="face.stage === 'code'">
                    <form class="fub-row" @submit.prevent="faceVerify()"><input type="text" inputmode="numeric" maxlength="6" class="fub-input" x-model="face.code" placeholder="6-digit code" aria-label="Code from the email" required><button class="fub-btn" :disabled="!!face.busy">Continue</button></form>
                </template>
                <template x-if="face.stage === 'passkey'">
                    <div><p>Save your account with Face ID (a passkey on this device).</p><button type="button" class="fub-btn" @click="faceSavePasskey()" :disabled="!!face.busy">Save with Face ID</button></div>
                </template>
                <p class="muted" x-show="face.busy" x-text="face.busy"></p>
            </div>
        </template>
        <div class="sf-wallet-list">
            <template x-for="w in walletChoices" :key="w.id">
                <div class="sf-wallet-row">
                    <button type="button" class="fub-btn alt" :disabled="!w.available || !!walletBusy" @click="connectWith(w.id)" :data-wallet="w.id" x-text="w.name"></button>
                    <template x-if="!w.available && w.deeplink"><a class="isl-link" :href="w.deeplink" x-text="'Open in ' + w.name"></a></template>
                    <template x-if="!w.available && !w.deeplink && w.site"><a class="isl-link" :href="w.site" target="_blank" rel="noopener" x-text="'Get ' + w.name"></a></template>
                </div>
            </template>
        </div>
        <p class="isl-error" x-show="walletError" x-text="walletError" role="alert"></p>
        <p class="muted" x-show="walletBusy" x-text="walletBusy"></p>
        <div class="fub-modal_actions"><button type="button" class="fub-btn alt" @click="walletOpen = false">Close</button></div>
    </div>
</div>
</template>
