import test from 'node:test';
import assert from 'node:assert/strict';
import {Keypair} from '@solana/web3.js';
import {settings,execute,PROGRAM} from '../../bin/solfub-operator.mjs';
const env={SOLANA_FUB_OPERATOR_ADDRESS:Keypair.generate().publicKey.toBase58(),SOLANA_FUB_OPERATOR_TOKEN:'x'.repeat(32)};
test('no default writes, no apply-all, no remote token forwarding',()=>{assert.equal(settings([],env).apply,false);for(const a of [['--apply'],['--apply=false'],['1','2'],['-1']])assert.throws(()=>settings(a,env));for(const site of ['https://other.invalid','https://solana.flovatar.com/next','https://u@solana.flovatar.com'])assert.throws(()=>settings([],{...env,SOLANA_FUB_SITE:site}));});
test('read pending only after network guard; no reports / signer',async()=>{const events=[];await execute(settings([],env),{chain:{assert:()=>events.push('genesis')},request:async p=>{events.push(p);return {drafts:[{id:7}]};},log:()=>{},env});assert.deepEqual(events,['genesis','pending']);});
test('dry preview is tied to one draft; no keys, no reports',async()=>{const paths=[],s=settings(['7'],env);const dep={chain:{assert:()=>{}},request:async p=>{paths.push(p);return {cluster:'devnet',programId:PROGRAM,draftId:7};},env,log:()=>{},runner:async x=>{assert.equal(x.send,false);assert.throws(()=>x.signer.sign());return {ops:[],inSync:true};}};await execute(s,dep);assert.deepEqual(paths,['drafts/7']);await assert.rejects(execute(settings(['8'],env),dep),/mismatch/);});
