#!/usr/bin/env node
// A single pass only. Dry run by default; no reload loop or unattended spend. Node >=20.
import {readFileSync,statSync} from 'node:fs';
import {pathToFileURL} from 'node:url';
import {Keypair,PublicKey} from '@solana/web3.js';
import {createChain} from '../resources/js/solfub/chain.mjs';
import {keypairSigner,runOperator} from '../resources/js/solfub/operator.mjs';
// The FUB program follows the site's config (SOLANA_FUB_PROGRAM_ID, same default as config/solfub.php), so a program
// redeploy (devnet rehearsal 8 Dec: 83hJ… closed → HbqH…) can't leave the operator pinned to a dead instance.
const siteEnv=(k)=>{try{const l=readFileSync(new URL('../.env',import.meta.url),'utf8').split('\n').find(x=>x.startsWith(k+'='));return l?l.slice(k.length+1).trim().replace(/^(['"])(.*)\1$/,'$2'):'';}catch{return '';}};
export const PROGRAM=process.env.SOLANA_FUB_PROGRAM_ID||siteEnv('SOLANA_FUB_PROGRAM_ID')||'HbqHtr3PByc2PhFfT4GHpwQZc521RghtwKFCvPS9iaEW';
new PublicKey(PROGRAM);
export function settings(argv,env){
    const apply=argv.includes('--apply');const ids=argv.filter(x=>x!=='--apply');
    if(argv.filter(x=>x==='--apply').length>1||ids.length>1||(ids.length&&!/^[1-9]\d{0,8}$/.test(ids[0]))||(!ids.length&&apply))throw Error('Use [draft-id] [--apply]; applying requires one exact draft ID');
    const base=new URL(env.SOLANA_FUB_SITE||'https://solana.flovatar.com');
    if(base.origin!=='https://solana.flovatar.com' && !(base.protocol==='http:'&&['127.0.0.1','localhost'].includes(base.hostname)))throw Error('Use the Solana site or loopback');
    if(base.username||base.password||base.pathname!=='/'||base.search||base.hash)throw Error('Use an origin only');
    const token=env.SOLANA_FUB_OPERATOR_TOKEN||'';if(token.length<32)throw Error('Set SOLANA_FUB_OPERATOR_TOKEN (server only)');
    if(!env.SOLANA_FUB_OPERATOR_ADDRESS)throw Error('Set SOLANA_FUB_OPERATOR_ADDRESS (dedicated public key)');
    return {apply, id:ids[0], origin:base.origin,token,address:new PublicKey(env.SOLANA_FUB_OPERATOR_ADDRESS),rpc:env.SOLANA_FUB_SERVER_RPC||'https://api.devnet.solana.com'};
}
export async function execute(s,{chain,request,env,log=console.log,runner=runOperator}){
    await chain.assert();
    if(!s.id){const p=await request('pending');log('Pending draft IDs (no signatures):',p.drafts.map(x=>x.id));return;}
    const path='drafts/'+s.id,doc=await request(path);
    if(doc.cluster!=='devnet'||doc.programId!==PROGRAM||String(doc.draftId)!==s.id)throw Error('Draft identity, cluster or program mismatch');
    let signer={publicKey:s.address, sign(){throw Error('Dry run cannot sign');}};
    if(s.apply){
        const {checkOperator}=await import('../resources/js/solfub/operator.mjs');await checkOperator(chain,s.address);
        const f=env.SOLANA_FUB_OPERATOR_KEYFILE; if(!f||!statSync(f).isFile()||(statSync(f).mode&0o077)!==0)throw Error('Operator signing file must be private to the service account');
        const k=Keypair.fromSecretKey(Uint8Array.from(JSON.parse(readFileSync(f,'utf8'))));if(!k.publicKey.equals(s.address))throw Error('Operator keyfile does not match the reviewed address');signer=keypairSigner(k);
    }
    const out=await runner({chain,doc,signer,send:s.apply,maxOps:25,log,report:entry=>request(path+'/report',entry)});
    if(!s.apply && out.simulated?.err)throw Error('Unsigned operator simulation failed; do not apply');
    if(s.apply){const ack=await request(path+'/done',{inSync:out.inSync,revision:doc.revision});log('Studio state:',ack.syncState);}
    else log('Dry run; no signatures.');
}
if(import.meta.url===pathToFileURL(process.argv[1]).href){
 if(process.argv.slice(2).includes('--help'))console.log('Usage: node bin/solfub-operator.mjs [draft-id] [--apply]. No ID lists pending. See docs/FUB-OPERATOR.md.');
 else try{const env=process.env,s=settings(process.argv.slice(2),env),chain=createChain({programId:PROGRAM,cluster:'devnet',rpc:s.rpc});
 const request=async(path,body)=>{const r=await fetch(`${s.origin}/api/solfub/operator/${path}`,{method:body?'POST':'GET',redirect:'error',signal:AbortSignal.timeout(20000),headers:{Authorization:'Bearer '+s.token,Accept:'application/json','Content-Type':'application/json'},body:body?JSON.stringify(body,(_k,v)=>typeof v==='bigint'?String(v):v):undefined});if(!r.ok)throw Error('Operator service status '+r.status);return r.json();};
 await execute(s,{chain,request,env,log:(...x)=>console.log(...x)});
 }catch(e){console.error('Operator stopped:',String(e.message).replace(/https?:\/\/\S+/g,'[endpoint]').slice(0,200));process.exitCode=1;}
}
