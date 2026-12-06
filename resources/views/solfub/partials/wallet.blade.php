{{-- Wallet picker: the Solana account first (Privy email sign-up, from the portal package), then Phantom / Solflare / Backpack --}}
<template x-if="walletOpen">
<div class="fub-modal" @keydown.escape.window="walletOpen = false" data-solfub="wallet-dialog">
    <div class="fub-modal_back" @click="walletOpen = false" aria-hidden="true"></div>
    <div class="fub-modal_box sf-wallets" role="dialog" aria-modal="true" aria-labelledby="sf-wallet-title">
        <h3 id="sf-wallet-title">Connect a Solana account</h3>
        <p class="muted" x-text="'Solana ' + (BOOT.cluster || '') + (BOOT.cluster === 'devnet' ? ': test network, nothing here is real money.' : '')"></p>
        {{-- optional, after an email sign-in only: never blocks, Skip is remembered on this device --}}
        <template x-if="wallet && wallet.id === 'privy' && (face.offer || face.offerDone)">
            <div class="sf-offer" data-solfub="face-offer">
                <template x-if="face.offer">
                    <div>
                        <p><b>Add Face ID for faster sign-in next time</b></p>
                        <p class="muted">Your device unlocks your account with your face, fingerprint or PIN. Optional: your email code always works.</p>
                        <div class="fub-row">
                            <button type="button" class="fub-btn" data-solfub="face-save" @click="faceSavePasskey()" :disabled="face.offerBusy" x-text="face.offerBusy ? 'Waiting for Face ID…' : 'Add Face ID'"></button>
                            <button type="button" class="isl-link" data-solfub="face-skip" @click="faceSkip()" :disabled="face.offerBusy">Skip</button>
                        </div>
                        <p class="isl-error" x-show="face.offerError" x-text="face.offerError" role="alert"></p>
                    </div>
                </template>
                <p class="muted" x-show="face.offerDone" role="status">Face ID added. Next time, sign in with one tap.</p>
            </div>
        </template>
        <template x-if="face.can && !(wallet && wallet.id === 'privy')">
            <div class="sf-face" :data-face-stage="face.stage || 'email'">
                <template x-if="!face.stage">
                    <form class="sf-face-form" @submit.prevent="faceSend()" data-solfub="face-email-form">
                        <p><b>Create your Solana account with email</b></p>
                        <div class="fub-row"><input type="email" class="fub-input" x-model="face.email" placeholder="you@example.com" aria-label="Your email" autocomplete="email" @focus="faceWarm()"><button class="fub-btn" data-solfub="face-send" :disabled="!!face.busy">Send code</button></div>
                        <p class="muted" x-show="face.passkey">Already registered? <button type="button" class="isl-link" data-solfub="face-signin" @click="facePasskey()" :disabled="!!face.busy">Sign in with Face ID / passkey</button></p>
                    </form>
                </template>
                <template x-if="face.stage === 'code'">
                    <form class="sf-face-form" @submit.prevent="faceVerify()" data-solfub="face-code-form">
                        <p>Code sent to <b x-text="face.sent"></b></p>
                        <div class="fub-row"><input type="text" inputmode="numeric" maxlength="6" autocomplete="one-time-code" class="fub-input" x-model="face.code" placeholder="6-digit code" aria-label="Code from the email"><button class="fub-btn" :disabled="!!face.busy">Continue</button></div>
                        <p class="muted"><button type="button" class="isl-link" @click="faceSend()" :disabled="!!face.busy">Send a new code</button> · <button type="button" class="isl-link" @click="faceBack()" :disabled="!!face.busy">Use another email</button></p>
                    </form>
                </template>
                <p class="muted" x-show="face.busy" x-text="face.busy"></p>
            </div>
        </template>
        <details class="sf-have" :open="!face.can" x-show="!(wallet && wallet.id === 'privy')">
            <summary>I already have a Solana wallet</summary>
        <div class="sf-wallet-list">
            <template x-for="w in walletChoices" :key="w.id">
                <div class="sf-wallet-row">
                    <button type="button" class="fub-btn alt" :disabled="!w.available || !!walletBusy" @click="connectWith(w.id)" :data-wallet="w.id" x-text="w.name"></button>
                    <template x-if="!w.available && w.deeplink"><a class="isl-link" :href="w.deeplink" x-text="'Open in ' + w.name"></a></template>
                    <template x-if="!w.available && !w.deeplink && w.site"><a class="isl-link" :href="w.site" target="_blank" rel="noopener" x-text="'Get ' + w.name"></a></template>
                </div>
            </template>
        </div>
        </details>
        <p class="isl-error" x-show="walletError" x-text="walletError" role="alert"></p>
        <p class="muted" x-show="walletBusy" x-text="walletBusy"></p>
        <div class="fub-modal_actions"><button type="button" class="fub-btn alt" @click="walletOpen = false">Close</button></div>
    </div>
</div>
</template>
