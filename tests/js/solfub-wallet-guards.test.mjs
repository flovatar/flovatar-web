// checkSignedWire: wallets (Phantom) may ADD Lighthouse / ComputeBudget guard instructions, never change ours.
import test from 'node:test';
import assert from 'node:assert/strict';
import {Keypair, PublicKey, TransactionInstruction, TransactionMessage, VersionedTransaction, ComputeBudgetProgram, SystemProgram} from '@solana/web3.js';
import {checkSignedWire, walletOnlyAddedGuards, allPass} from '../../resources/js/solfub/assistant/core.mjs';

const payer = Keypair.generate();
const prog = new PublicKey('83hJbmm6erKXeBHMLk6XNDLnzFTfUzJW3KUUPkKAEXHz');
const acct = Keypair.generate().publicKey;
const LH = new PublicKey('L2TExMFKdjpN9kozasaurPirfHy9P8sbXoAN1qA3S95');
const bh = '11111111111111111111111111111111';
const ours = new TransactionInstruction({programId: prog, keys: [{pubkey: payer.publicKey, isSigner: true, isWritable: true}, {pubkey: acct, isSigner: false, isWritable: true}], data: Buffer.from([1, 2, 3])});
const build = (ixs) => new VersionedTransaction(new TransactionMessage({payerKey: payer.publicKey, recentBlockhash: bh, instructions: ixs}).compileToV0Message());
const signWire = (tx) => { tx.sign([payer]); return tx.serialize(); };

test('exact message passes', () => {
    const tx = build([ours]);
    const r = checkSignedWire(signWire(build([ours])), tx);
    assert.ok(allPass(r.checks)); assert.ok(r.signature);
});

test('Phantom-style ComputeBudget + Lighthouse additions pass', () => {
    const tx = build([ours]);
    const lh = new TransactionInstruction({programId: LH, keys: [{pubkey: acct, isSigner: false, isWritable: false}], data: Buffer.from([9, 9])});
    const modified = build([ComputeBudgetProgram.setComputeUnitPrice({microLamports: 5000}), ours, lh]);
    const r = checkSignedWire(signWire(modified), tx);
    assert.ok(allPass(r.checks), JSON.stringify(r.checks));
});

test('changed instruction data is refused', () => {
    const tx = build([ours]);
    const evil = new TransactionInstruction({programId: prog, keys: ours.keys, data: Buffer.from([1, 2, 4])});
    const r = checkSignedWire(signWire(build([evil])), tx);
    assert.ok(!allPass(r.checks));
});

test('extra non-guard instruction (transfer) is refused', () => {
    const tx = build([ours]);
    const steal = SystemProgram.transfer({fromPubkey: payer.publicKey, toPubkey: acct, lamports: 1});
    const [ok] = walletOnlyAddedGuards(build([ours, steal]).message.serialize(), tx.message.serialize());
    assert.equal(ok, false);
});

test('a guard instruction that makes a new account writable is refused', () => {
    const tx = build([ours]);
    const other = Keypair.generate().publicKey;
    const lh = new TransactionInstruction({programId: LH, keys: [{pubkey: other, isSigner: false, isWritable: true}], data: Buffer.from([1])});
    const [ok, why] = walletOnlyAddedGuards(build([ours, lh]).message.serialize(), tx.message.serialize());
    assert.equal(ok, false); assert.match(why, /writable/);
});

test('different blockhash is refused', () => {
    const tx = build([ours]);
    const other = new VersionedTransaction(new TransactionMessage({payerKey: payer.publicKey, recentBlockhash: 'GHtXQBsoZHVnNFa9YevAzFr17DJjgHXk3ycTKD5xD3Zi', instructions: [ours]}).compileToV0Message());
    const [ok] = walletOnlyAddedGuards(other.message.serialize(), tx.message.serialize());
    assert.equal(ok, false);
});
