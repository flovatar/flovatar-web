/**
 * Transactions of the /wallet page (docs/SOLANA-SITE.md §Wallet page): Send SOL and Send ĐUST. Exactly what the server's
 * wallet relay accepts (App\Chain\Solana\WalletSendGuard): v0 without lookup table, one signer (the sender = fee payer),
 *   SOL   System Transfer from the sender
 *   ĐUST  Associated Token CreateIdempotent for the recipient (paid by the sender; a no-op when it exists) +
 *         Token-2022 TransferChecked (mint + decimals checked by the token program)
 * `web3` = @solana/web3.js (injected: the page loads it lazily, tests import it). Tests: tests/js/sol-wallet-kit.test.mjs.
 */
import {Buffer} from 'buffer';

export const TOKEN_2022 = 'TokenzQdBNbLqP5VEhdkAS6EPFLC1PHnBqCXEpPxuEb';
export const ATA_PROGRAM = 'ATokenGPvbdGVxr1b2hvZbsiqW5xWH25efTNsLJA8knL';
export const SIGNATURE_FEE = 5000;
/** a Token-2022 associated account with the ImmutableOwner extension */
export const TOKEN_2022_ACCOUNT_SIZE = 170;

/** u64 little-endian bytes of a BigInt */
export function u64le(v) {
    let x = BigInt(v);
    if (x < 0n || x > 18446744073709551615n) { throw new Error('amount out of range'); }
    const out = new Uint8Array(8);
    for (let i = 0; i < 8; i++) { out[i] = Number(x & 255n); x >>= 8n; }
    return out;
}

/** Recipient check: a valid on-curve address (a wallet), not the sender. Returns an error sentence or ''. */
export function recipientProblem(web3, from, to, {token = false} = {}) {
    let pk;
    try { pk = new web3.PublicKey(String(to || '').trim()); } catch (e) { return 'That is not a Solana address.'; }
    if (pk.toBase58() !== String(to).trim()) { return 'That is not a Solana address.'; }
    if (pk.toBase58() === from) { return 'That is your own address.'; }
    if (token && !web3.PublicKey.isOnCurve(pk.toBytes())) { return 'That address is a program account, not a wallet: ĐUST can only be sent to a wallet address.'; }
    return '';
}

export function associatedTokenAddress(web3, owner, mint, tokenProgram = TOKEN_2022) {
    const [ata] = web3.PublicKey.findProgramAddressSync(
        [new web3.PublicKey(owner).toBuffer(), new web3.PublicKey(tokenProgram).toBuffer(), new web3.PublicKey(mint).toBuffer()],
        new web3.PublicKey(ATA_PROGRAM));
    return ata.toBase58();
}

function v0(web3, from, blockhash, instructions) {
    const msg = new web3.TransactionMessage({payerKey: new web3.PublicKey(from), recentBlockhash: blockhash, instructions}).compileToV0Message();
    return new web3.VersionedTransaction(msg);
}

/** Unsigned v0 transaction: `lamports` SOL from `from` to `to`. */
export function buildSolTransfer(web3, {from, to, lamports, blockhash}) {
    const ix = web3.SystemProgram.transfer({fromPubkey: new web3.PublicKey(from), toPubkey: new web3.PublicKey(to), lamports: BigInt(lamports)});
    return v0(web3, from, blockhash, [ix]);
}

/** Unsigned v0 transaction: `amount` (raw units, BigInt) of a Token-2022 `mint` from `from` to the wallet `to`. */
export function buildTokenTransfer(web3, {from, to, mint, amount, decimals, blockhash, source = null}) {
    const P = (k) => new web3.PublicKey(k);
    const src = source || associatedTokenAddress(web3, from, mint);
    const dst = associatedTokenAddress(web3, to, mint);
    const create = new web3.TransactionInstruction({
        programId: P(ATA_PROGRAM),
        keys: [
            {pubkey: P(from), isSigner: true, isWritable: true},
            {pubkey: P(dst), isSigner: false, isWritable: true},
            {pubkey: P(to), isSigner: false, isWritable: false},
            {pubkey: P(mint), isSigner: false, isWritable: false},
            {pubkey: web3.SystemProgram.programId, isSigner: false, isWritable: false},
            {pubkey: P(TOKEN_2022), isSigner: false, isWritable: false},
        ],
        data: Buffer.from([1]),
    });
    const data = new Uint8Array(10);
    data[0] = 12; // TransferChecked
    data.set(u64le(amount), 1);
    data[9] = Number(decimals) & 255;
    const transfer = new web3.TransactionInstruction({
        programId: P(TOKEN_2022),
        keys: [
            {pubkey: P(src), isSigner: false, isWritable: true},
            {pubkey: P(mint), isSigner: false, isWritable: false},
            {pubkey: P(dst), isSigner: false, isWritable: true},
            {pubkey: P(from), isSigner: true, isWritable: false},
        ],
        data: Buffer.from(data),
    });
    return v0(web3, from, blockhash, [create, transfer]);
}

/**
 * What the sender pays on top of the amount: the signature fee + (ĐUST to a wallet without a ĐUST account) the rent of
 * the recipient's token account, which the sender funds once. Lamports.
 */
export function sendCost({kind, recipientHasAccount = true, rentLamports = 0}) {
    return SIGNATURE_FEE + (kind === 'token' && !recipientHasAccount ? Number(rentLamports) || 0 : 0);
}

/** SOL left after a SOL send must stay ≥ 0 and, when not 0, at least the rent-exempt minimum of a wallet (890,880). */
export const RENT_MIN = 890880;
export function solSendProblem({balance, lamports}) {
    const left = BigInt(balance) - BigInt(lamports) - BigInt(SIGNATURE_FEE);
    if (left < 0n) { return 'Not enough SOL: this needs the amount plus the network fee (0.000005 SOL).'; }
    if (left > 0n && left < BigInt(RENT_MIN)) { return 'Leave at least 0.00089 SOL in the wallet (Solana keeps that minimum), or send everything minus the fee.'; }
    return '';
}

function b64(bytes) {
    let s = '';
    for (let i = 0; i < bytes.length; i++) { s += String.fromCharCode(bytes[i]); }
    return typeof btoa === 'function' ? btoa(s) : Buffer.from(bytes).toString('base64');
}

/**
 * {call, broadcast, simulate} for FlovatarWallet.signAndSend (resources/js/sol-wallet/send.mjs): reads through the
 * page's JSON-RPC proxy (`rpc.call`), broadcasts through the wallet relay (POST {tx, skipPreflight} → {signature};
 * 422 = refused by the server's WalletSendGuard, nothing sent), simulates unsigned bytes through POST simulate.
 */
export function createWalletRelay({rpc, sendUrl, simulateUrl, fetchImpl = (...a) => fetch(...a)}) {
    const post = async (url, body) => {
        const res = await fetchImpl(url, {method: 'POST', headers: {'Content-Type': 'application/json', 'Accept': 'application/json'}, credentials: 'same-origin', body: JSON.stringify(body)});
        let data = null;
        try { data = await res.json(); } catch (e) { data = null; }
        return {status: (res && res.status) || 0, data};
    };
    return {
        call: (method, params) => rpc.call(method, params),
        async broadcast(wire) {
            const {status, data} = await post(sendUrl, {tx: b64(wire), skipPreflight: true});
            if (status >= 200 && status < 300 && data && data.signature) { return data.signature; }
            const e = new Error((data && data.error) || ('The wallet relay answered ' + status + '.'));
            e.logs = data && data.data && Array.isArray(data.data.logs) ? data.data.logs : [];
            if (status === 422) { e.refused = true; } else { e.transient = true; }
            throw e;
        },
        /** → {err, logs, unitsConsumed}; throws when the server refused the transaction */
        async simulate(wire) {
            const {status, data} = await post(simulateUrl, {tx: b64(wire)});
            if (status !== 200 || !data || !data.result) {
                const e = new Error((data && data.error) || ('Simulation failed (' + status + ').'));
                e.refused = status === 422;
                throw e;
            }
            const v = data.result.value || data.result;
            return {err: v.err || null, logs: Array.isArray(v.logs) ? v.logs : [], unitsConsumed: v.unitsConsumed || null};
        },
    };
}

/** Simulation logs → one sentence for the review step. */
export function simulationText(sim) {
    if (!sim || !sim.err) { return ''; }
    const logs = (sim.logs || []).join(' ');
    const raw = JSON.stringify(sim.err) + ' ' + logs;
    if (/insufficient (funds|lamports)|InsufficientFunds|0x1\b/i.test(raw)) { return 'Not enough SOL / ĐUST in this wallet for this send and its fee.'; }
    if (/AccountNotFound/i.test(raw)) { return 'Not enough SOL in this wallet to pay the network fee.'; }
    return 'Solana would refuse this send (' + JSON.stringify(sim.err).slice(0, 120) + ').';
}
