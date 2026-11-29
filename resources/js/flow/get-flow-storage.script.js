import * as fcl from "@onflow/fcl"
import * as t from "@onflow/types"

// FLOW balance + storage used of an account (resources/js/app/claim-plan.mjs: how big a claim batch the wallet's FLOW
// can pay for, and how much FLOW to add when it can't). Read-only.
export async function getFlowStorageScript(address) {
    if (address == null) return null

    return await fcl
        .query({
            cadence: `
import FlowToken from 0xFlowToken

access(all) fun main(address: Address): {String: AnyStruct} {
    let account = getAccount(address)
    var balance = 0.0
    if let vault = account.capabilities.borrow<&FlowToken.Vault>(/public/flowTokenBalance) {
        balance = vault.balance
    }
    return {
        "address": address,
        "balance": balance,
        "storageUsed": account.storage.used
    }
}
`,
            args: (arg, t) => [
                arg(address, t.Address)
            ]
        });
}
