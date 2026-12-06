import * as fcl from "./fcl-tx"
import * as t from "@onflow/types"

const claimLimit = (limit) => {
    const n = parseInt(limit, 10);
    return Number.isFinite(n) && n >= 1000 && n <= 9999 ? n : 9999;
};

// One batch of "Claim all" (resources/js/app/claim-plan.mjs): only the Flovatars that have Flobits in their Inbox.
// owners[i] = the account holding Flovatar ids[i] (this account or a linked child account): the contract checks the
// owner and delivers the Flobits to that account, never to anyone else.
// limit = the batch's compute limit from the planner (planned cost x 1.5, min 1,000): the payer must hold its maximum fee
// on top of its storage reserve, so a small limit lets low-FLOW wallets claim (9,999 holds back 0.4 FLOW).
// The public-cap check uses the type FlovatarInbox.withdrawFlovatarComponent borrows (&{FlovatarComponent.CollectionPublic}).
// Checking &FlovatarComponent.Collection passed for wallets whose Flobit cap is published as
// &{NonFungibleToken.CollectionPublic, NonFungibleToken.Receiver, ViewResolver.ResolverCollection}: the cap was not
// republished and the claim panicked "unexpectedly found nil" in FlovatarInbox (mainnet-fork finding, 6 Dec 2026).
export async function claimFlobitsByIdsTx(ids, owners, claimWallet, limit) {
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
        if !account.capabilities.get<&{FlovatarComponent.CollectionPublic}>(FlovatarComponent.CollectionPublicPath).check() {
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
            limit: claimLimit(limit)
        });

}
