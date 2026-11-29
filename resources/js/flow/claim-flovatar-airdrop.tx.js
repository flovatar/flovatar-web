import * as fcl from "./fcl-tx"
import * as t from "@onflow/types"

// limit: from claim-plan.mjs pageClaimLimit (the Flovatar's Inbox count); 9,999 would hold back 0.4 FLOW of the payer.
export async function claimFlovatarAirdropTx(id, limit) {
    const n = parseInt(limit, 10);
    const computeLimit = Number.isFinite(n) && n >= 1000 && n <= 9999 ? n : 9999;
    return await fcl
        .mutate({
            cadence: `
import Flovatar, FlovatarComponent, FlovatarComponentTemplate, FlovatarPack, FlovatarMarketplace, FlovatarDustToken, FlovatarInbox from 0xFlovatar
import NonFungibleToken from 0xNonFungible
import FungibleToken from 0xFungible
import FlowToken from 0xFlowToken

//this transaction will claim all content of the Inbox
transaction(id: UInt64) {

    let flovatarCollection: &Flovatar.Collection
    let address: Address

    prepare(account: auth(Storage) &Account) {
        self.flovatarCollection = account.storage.borrow<&Flovatar.Collection>(from: Flovatar.CollectionStoragePath)!
        self.address = account.address

    }

    execute {

        FlovatarInbox.withdrawFlovatarComponent(id: id, address: self.address)
        FlovatarInbox.withdrawFlovatarDust(id: id, address: self.address)

    }
}
`,
            args: (arg, t) => [
                arg(''+id, t.UInt64)
            ],
            limit: computeLimit
        });

}
