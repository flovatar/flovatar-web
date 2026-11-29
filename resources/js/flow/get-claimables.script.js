import * as fcl from "@onflow/fcl"
import * as t from "@onflow/types"
import {CLAIMABLES_IMPORTS, CLAIMABLES_BODY} from "./claimables.cadence"

export async function getClaimablesScript(address) {
    if (address == null) return null

    return await fcl
        .query({
            cadence: CLAIMABLES_IMPORTS + CLAIMABLES_BODY + `
access(all) fun main(address: Address): Claimables {
    return claimables(address)
}
`,
            args: (arg, t) => [
                arg(address, t.Address)
            ],
        });

}
