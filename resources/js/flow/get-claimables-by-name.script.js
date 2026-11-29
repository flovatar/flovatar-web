import * as fcl from "@onflow/fcl"
import * as t from "@onflow/types"
import {CLAIMABLES_IMPORTS, CLAIMABLES_BODY} from "./claimables.cadence"

export async function getClaimablesByNameScript(name) {
    if (name == null) return null

    return await fcl
        .query({
            cadence: CLAIMABLES_IMPORTS + `import FIND from 0xFind
` + CLAIMABLES_BODY + `
access(all) fun main(name: String): Claimables {
    return claimables(FIND.lookupAddress(name)!)
}
`,
            args: (arg, t) => [
                arg(name, t.String)
            ],
        });
}
