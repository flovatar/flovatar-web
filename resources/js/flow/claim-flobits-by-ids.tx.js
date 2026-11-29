import * as fcl from "./fcl-tx"
import * as t from "@onflow/types"

// One batch of "Claim all" (resources/js/app/claim-plan.mjs): only the Flovatars that have Flobits in their Inbox.
// owners[i] = the account holding Flovatar ids[i] (this account or a linked child account): the contract checks the
// owner and delivers the Flobits to that account, never to anyone else.
export async function claimFlobitsByIdsTx(ids, owners, claimWallet) {
    return await fcl
        .mutate({
            cadence: `
import Flovatar, FlovatarComponent, FlovatarInbox from 0xFlovatar
import NonFungibleToken from 0xNonFungible

//this transaction will claim the Flobits in the Inbox of the given Flovatars (and the wallet Inbox)
transaction(ids: [UInt64], owners: [Address], claimWallet: Bool) {

    let address: Address

    prepare(account: auth(Storage, Capabilities) &Account) {
        assert(ids.length == owners.length, message: "ids and owners differ in length")
        self.address = account.address

        if account.storage.borrow<&FlovatarComponent.Collection>(from: FlovatarComponent.CollectionStoragePath) == nil {
            account.storage.save<@{NonFungibleToken.Collection}>(<- FlovatarComponent.createEmptyCollection(nftType: Type<@FlovatarComponent.Collection>()), to: FlovatarComponent.CollectionStoragePath)
        }
        if !account.capabilities.get<&FlovatarComponent.Collection>(FlovatarComponent.CollectionPublicPath).check() {
            account.capabilities.unpublish(FlovatarComponent.CollectionPublicPath)
            account.capabilities.publish(
                account.capabilities.storage.issue<&FlovatarComponent.Collection>(FlovatarComponent.CollectionStoragePath),
                at: FlovatarComponent.CollectionPublicPath
            )
        }
    }

    execute {
        if claimWallet {
            FlovatarInbox.withdrawWalletComponent(address: self.address)
        }
        var i = 0
        while i < ids.length {
            FlovatarInbox.withdrawFlovatarComponent(id: ids[i], address: owners[i])
            i = i + 1
        }
    }
}
`,
            args: (arg, t) => [
                arg(Array.from(ids, (id) => '' + id), t.Array(t.UInt64)),
                arg(owners, t.Array(t.Address)),
                arg(!!claimWallet, t.Bool)
            ],
            limit: 9999
        });

}
