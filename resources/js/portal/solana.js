/**
 * The Portal: the ONE thing the Solana wallet signs: a plain SOL transfer to the portal relayer that pays the Solana
 * costs of a crossing (docs/PORTAL.md). The job's `reference` key rides on the transfer instruction as a read-only,
 * non-signer account: that is how the service links the deposit to the job. Version 0 message, no address lookup table.
 */
import {PublicKey, SystemProgram, TransactionMessage, VersionedTransaction} from '@solana/web3.js';

export function buildDeposit({payer, relayer, reference, lamports, blockhash}) {
    const from = new PublicKey(payer);
    const ix = SystemProgram.transfer({fromPubkey: from, toPubkey: new PublicKey(relayer), lamports: Number(lamports)});
    ix.keys.push({pubkey: new PublicKey(reference), isSigner: false, isWritable: false});
    const message = new TransactionMessage({payerKey: from, recentBlockhash: blockhash, instructions: [ix]}).compileToV0Message();
    return new VersionedTransaction(message);
}

/** Uint8Array -> base64 (the signed deposit of a Face ID account goes to the service's POST /send). */
export function toBase64(bytes) {
    let s = '';
    for (let i = 0; i < bytes.length; i++) { s += String.fromCharCode(bytes[i]); }
    return window.btoa(s);
}

/** Ask the wallet to sign and send it; returns the transaction signature (base58). */
export async function signAndSend(provider, transaction) {
    if (!provider || typeof provider.signAndSendTransaction !== 'function') {
        throw new Error('This wallet cannot send the payment. Use Phantom, Solflare or Backpack.');
    }
    const res = await provider.signAndSendTransaction(transaction);
    const signature = typeof res === 'string' ? res : res && res.signature;
    if (typeof signature !== 'string' || !signature) { throw new Error('The wallet did not return a transaction signature.'); }
    return signature;
}
