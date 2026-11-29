// Shared Cadence for get-claimables / get-claimables-by-name: everything a collection page needs to show and claim
// the account's Inbox (ĐUST + Flobits), including the account's linked HybridCustody child accounts (Dapper) and the
// Flovatars it has listed for sale (their Inbox can only be claimed once they are back in the collection).
//
// Flobit claims (resources/js/app/claim-plan.mjs) use the per-Flovatar lists:
//   flovatarsWithComponents[i] has flovatarComponentCounts[i] Flobits in its Inbox (own Flovatars)
//   childFlovatarsWithComponents[i] (held by childFlovatarsWithComponentsAddress[i]) has childFlovatarComponentCounts[i]
//   childAddressesWithoutComponentCollection: linked accounts that can't receive Flobits yet (no Flobit collection)
export const CLAIMABLES_IMPORTS = `
import Flovatar, FlovatarComponent, FlovatarComponentTemplate, FlovatarPack, FlovatarMarketplace, FlovatarInbox from 0xFlovatar
import NonFungibleToken from 0xNonFungible
import FungibleToken from 0xFungible
import FlowToken from 0xFlowToken
import HybridCustody from 0xHybridCustody
`;

export const CLAIMABLES_BODY = `
access(all) struct Claimables {

  access(all) var address: Address
  access(all) var ownerAddress: Address?
  access(all) var childAddresses: [Address]
  access(all) var flovatarComponents: [UInt64]
  access(all) var flovatarsWithDust: [UInt64]
  access(all) var childFlovatarsWithDust: [UInt64]
  access(all) var childFlovatarsWithDustAddress: [Address]
  access(all) var walletComponents: [UInt64]
  access(all) var flovatarDust: UFix64
  access(all) var walletDust: UFix64
  access(all) var flovatarCommunityDust: UFix64
  access(all) var flovatarsWithComponents: [UInt64]
  access(all) var flovatarComponentCounts: [Int]
  access(all) var childFlovatarsWithComponents: [UInt64]
  access(all) var childFlovatarsWithComponentsAddress: [Address]
  access(all) var childFlovatarComponentCounts: [Int]
  access(all) var childAddressesWithoutComponentCollection: [Address]
  access(all) var listedFlovatarsWithComponents: [UInt64]
  access(all) var listedFlovatarComponentCounts: [Int]
  access(all) var hasComponentCollection: Bool

  init (_ address: Address) {
    self.address = address
    self.ownerAddress = nil
    self.childAddresses = []
    self.flovatarComponents = []
    self.flovatarsWithDust = []
    self.childFlovatarsWithDust = []
    self.childFlovatarsWithDustAddress = []
    self.walletComponents = []
    self.flovatarDust = 0.0
    self.walletDust = 0.0
    self.flovatarCommunityDust = 0.0
    self.flovatarsWithComponents = []
    self.flovatarComponentCounts = []
    self.childFlovatarsWithComponents = []
    self.childFlovatarsWithComponentsAddress = []
    self.childFlovatarComponentCounts = []
    self.childAddressesWithoutComponentCollection = []
    self.listedFlovatarsWithComponents = []
    self.listedFlovatarComponentCounts = []
    self.hasComponentCollection = false
  }

  access(all) fun ownFlovatar(_ id: UInt64) {
    let flovatarDustBalance = FlovatarInbox.getFlovatarDustBalance(id: id)
    self.flovatarDust = self.flovatarDust + flovatarDustBalance
    if flovatarDustBalance > 0.0 {
      self.flovatarsWithDust.append(id)
    }
    if let claimableCommunityDust = FlovatarInbox.getClaimableFlovatarCommunityDust(id: id, address: self.address) {
      self.flovatarCommunityDust = self.flovatarCommunityDust + claimableCommunityDust.amount
      if claimableCommunityDust.amount > 0.0 {
        self.flovatarsWithDust.append(id)
      }
    }
    let componentIds = FlovatarInbox.getFlovatarComponentIDs(id: id)
    if componentIds.length > 0 {
      self.flovatarComponents = self.flovatarComponents.concat(componentIds)
      self.flovatarsWithComponents.append(id)
      self.flovatarComponentCounts.append(componentIds.length)
    }
  }

  access(all) fun childFlovatar(_ id: UInt64, _ childAddress: Address) {
    if let claimableCommunityDust = FlovatarInbox.getClaimableFlovatarCommunityDust(id: id, address: childAddress) {
      self.flovatarCommunityDust = self.flovatarCommunityDust + claimableCommunityDust.amount
      if claimableCommunityDust.amount > 0.0 {
        self.childFlovatarsWithDust.append(id)
        self.childFlovatarsWithDustAddress.append(childAddress)
      }
    }
    let componentIds = FlovatarInbox.getFlovatarComponentIDs(id: id)
    if componentIds.length > 0 {
      self.childFlovatarsWithComponents.append(id)
      self.childFlovatarsWithComponentsAddress.append(childAddress)
      self.childFlovatarComponentCounts.append(componentIds.length)
    }
  }

  access(all) fun listedFlovatar(_ id: UInt64) {
    let componentIds = FlovatarInbox.getFlovatarComponentIDs(id: id)
    if componentIds.length > 0 {
      self.listedFlovatarsWithComponents.append(id)
      self.listedFlovatarComponentCounts.append(componentIds.length)
    }
  }

  access(all) fun setOwner(_ ownerAddress: Address?) { self.ownerAddress = ownerAddress }
  access(all) fun setChildren(_ childAddresses: [Address]) { self.childAddresses = childAddresses }
  access(all) fun childWithoutCollection(_ childAddress: Address) { self.childAddressesWithoutComponentCollection.append(childAddress) }
  access(all) fun setWallet(_ walletComponents: [UInt64], _ walletDust: UFix64, _ hasComponentCollection: Bool) {
    self.walletComponents = walletComponents
    self.walletDust = walletDust
    self.hasComponentCollection = hasComponentCollection
  }
}

access(all) fun hasFlobitCollection(_ address: Address): Bool {
  return getAccount(address).capabilities.borrow<&{FlovatarComponent.CollectionPublic}>(FlovatarComponent.CollectionPublicPath) != nil
}

access(all) fun claimables(_ address: Address): Claimables {
    let account = getAccount(address)
    let authAccount = getAuthAccount<auth(Storage) &Account>(address)
    let c = Claimables(address)

    if let flovatarCollection = account.capabilities.borrow<&{Flovatar.CollectionPublic}>(Flovatar.CollectionPublicPath) {
        for id in flovatarCollection.getIDs() {
            c.ownFlovatar(id)
        }
    }

    if let saleCollection = account.capabilities.borrow<&FlovatarMarketplace.SaleCollection>(FlovatarMarketplace.CollectionPublicPath) {
        for id in saleCollection.getFlovatarIDs() {
            c.listedFlovatar(id)
        }
    }

    if let manager = authAccount.storage.borrow<&HybridCustody.Manager>(from: HybridCustody.ManagerStoragePath) {
        let childAddresses = manager.getChildAddresses()
        c.setChildren(childAddresses)
        for childAddress in childAddresses {
            if let flovatarChildCollection = getAccount(childAddress).capabilities.borrow<&{Flovatar.CollectionPublic}>(Flovatar.CollectionPublicPath) {
                let before = c.childFlovatarsWithComponents.length
                for id in flovatarChildCollection.getIDs() {
                    c.childFlovatar(id, childAddress)
                }
                if c.childFlovatarsWithComponents.length > before && !hasFlobitCollection(childAddress) {
                    c.childWithoutCollection(childAddress)
                }
            }
        }
    }

    if let o = authAccount.storage.borrow<&HybridCustody.OwnedAccount>(from: HybridCustody.OwnedAccountStoragePath) {
        let parentAddr: [Address] = o.getParentAddresses()
        if parentAddr.length > 0 {
            c.setOwner(parentAddr[0])
        }
    }

    c.setWallet(FlovatarInbox.getWalletComponentIDs(address: address), FlovatarInbox.getWalletDustBalance(address: address), hasFlobitCollection(address))
    return c
}
`;
