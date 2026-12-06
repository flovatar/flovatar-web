// Version-1 Islands ABI (incl. 8-byte Anchor discriminator): asset @9, rarity @46, layers @86, FUB @190, residents @332.
import {PublicKey} from '@solana/web3.js';
import {Buffer} from 'buffer';
import {accountDisc,authorityPda,islandsConfigPda} from './client.mjs';
const pda=(program,...seeds)=>PublicKey.findProgramAddressSync(seeds,new PublicKey(program))[0];
const ensure=(ok,msg)=>{if(!ok)throw new Error(msg);};
function templatePda(program,id){const n=Buffer.alloc(4);n.writeUInt32LE(id);return pda(program,Buffer.from('template'),n);}
export function readIslandLink(program,island,account){
    ensure(account && account.owner.equals(new PublicKey(program)), 'Island state is missing or belongs to a different program');
    const d=Buffer.from(account.data);
    ensure(d.length>=332 && d.subarray(0,8).equals(accountDisc('IslandState')) && d[8]===1 && d.length>=332+d.readUInt32LE(328)*37,'Unrecognized IslandState');
    ensure(new PublicKey(d.subarray(9,41)).equals(new PublicKey(island)) && d[46]<=2,'Island state does not match the selected land');
    return {rarity:d[46],current:d.readUInt32LE(98),fub:new PublicKey(d.subarray(190,222))};
}
export function islandAvailability(program,island,state,fubAccount){
    if(!state)return {rarity:'',free:false,reason:'Island state not found'};
    try {
        const link=readIslandLink(program,island,state);
        const free=!fubAccount && link.fub.equals(PublicKey.default);
        return {rarity:['common','epic','legendary'][link.rarity],free,reason:free?'':'Already hosts a FUB'};
    } catch {return {rarity:'',free:false,reason:'Unverified Island state'};}
}
export function attachmentAccounts(fubProgram,cfg,ic,island,state){
    ensure(cfg.islandLayout.attachCpi, 'Permanent Island linking is not enabled. No vouchers were burned.');
    ensure(ic && ic.fubAuthority.equals(authorityPda(fubProgram)), 'The Islands program has not enabled this FUB authority');
    const {rarity,current,fub}=readIslandLink(cfg.islandProgram,island,state);
    ensure(fub.equals(PublicKey.default),'This Island already has a permanent FUB');
    const building=ic.fubBuilding[rarity];ensure(Number.isInteger(building)&&building>0,'No FUB building configured for this Island rarity');
    const p=cfg.islandProgram;
    return {program:p,config:islandsConfigPda(p),authority:pda(p,Buffer.from('authority')),collection:ic.islandCollection,fubTemplate:templatePda(p,building),oldTemplate:current && current!==building ? templatePda(p,current) : undefined};
}
