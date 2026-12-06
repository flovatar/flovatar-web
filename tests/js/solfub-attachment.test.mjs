import test from 'node:test';
import assert from 'node:assert/strict';
import {PublicKey,Keypair} from '@solana/web3.js';
import * as C from '../../resources/js/solfub/client.mjs';
import {attachmentAccounts,readIslandLink} from '../../resources/js/solfub/attachment.mjs';
const key=()=>Keypair.generate().publicKey, fub=key(), islands=key(), island=key(), coll=key(), cfg={islandProgram:islands,islandLayout:{attachCpi:true}}, config={fubAuthority:C.authorityPda(fub),islandCollection:coll,fubBuilding:[22,43,92]};
function state(){const data=Buffer.alloc(332);Buffer.from(C.accountDisc('IslandState')).copy(data);data[8]=1;island.toBuffer().copy(data,9);data[46]=1;data.writeUInt32LE(42,98);return {owner:islands,data};}
const tpl=id=>{const b=Buffer.alloc(4);b.writeUInt32LE(id);return PublicKey.findProgramAddressSync([Buffer.from('template'),b],islands)[0];};
test('epic island uses its own building and previous lot, not voucher rarity',()=>{const a=attachmentAccounts(fub,cfg,config,island,state());assert(a.fubTemplate.equals(tpl(43)));assert(a.oldTemplate.equals(tpl(42)));assert(a.collection.equals(coll));assert(a.authority.equals(PublicKey.findProgramAddressSync([Buffer.from('authority')],islands)[0]));});
test('absent lot / same building requires no old-template account',()=>{for(const t of [0,43]){const s=state();s.data.writeUInt32LE(t,98); assert.equal(attachmentAccounts(fub,cfg,config,island,s).oldTemplate,undefined);}});
test('never burn in disabled, untrusted, unconfigured or already-bound mode',()=>{for(const [c,i,s] of [[{...cfg,islandLayout:{attachCpi:false}},config,state()],[cfg,{...config,fubAuthority:key()},state()],[cfg,{...config,fubBuilding:[22,0,92]},state()],[cfg,config,{...state(),owner:key()}]])assert.throws(()=>attachmentAccounts(fub,c,i,island,s));const s=state();const fk=C.fubPda(island,fub);fk.toBuffer().copy(s.data,190);assert(readIslandLink(islands,island,s).fub.equals(fk));assert.throws(()=>attachmentAccounts(fub,cfg,config,island,s));});
test('reject a wrong island, version, discriminator, and truncated state',()=>{for(const alter of [s=>s.data[0]^=1,s=>s.data[8]=0,s=>s.data[9]^=1,s=>s.data=s.data.subarray(0,200)]){const s=state();alter(s);assert.throws(()=>readIslandLink(islands,island,s));}});
