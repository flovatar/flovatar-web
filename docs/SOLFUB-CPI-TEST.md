# Solana FUB ↔ Islands permanent link: loopback cross-program test

This test checks the browser's permanent-link commit against both real programs on a private local validator. It covers `attachmentAccounts` in `resources/js/solfub/attachment.mjs` and `fubCommitIx` in `resources/js/solfub/client.mjs`, built the same way as in `resources/js/solfub/index.js`. The programs are the real `fub.so` (localnet id `ATKC…`) and the real `islands.so` (localnet id `AQ72…`). Nothing on the Islands side is synthesized or faked.

```bash
SOLFUB_REAL_ISLANDS=1 node --test tests/js/solfub-real-islands.test.mjs   # ~2.5 min
# optional: SOLFUB_REAL_ISLANDS_PORT=28650 (uses port, +1001, +2001, +3000..3100 on 127.0.0.1)
```

Files:
- `tools/solfub/real-islands-localnet.mjs` is the fixture (world setup).
- `tests/js/solfub-real-islands.test.mjs` is the test.
- `tools/solfub/real-islands-evidence.json` is the evidence from the last run: signatures, slots, CU, account state before and after, and the full commit logs.

## Isolation

- `solana-test-validator --bind-address 127.0.0.1` runs with its own ports and a fresh `mkdtemp` ledger. On stop, the fixture sends SIGTERM, waits for the process to exit, and deletes the ledger.
- Every signer is a `Keypair.generate()` held only in memory. No keypair files and no devnet or mainnet RPC are used.
- Program binaries are read-only. Override them with `SOLFUB_PROGRAM_SO`, `SOLFUB_ISLANDS_SO`, `SOLFUB_MPL_CORE_SO`, `SOLFUB_TOKEN2022_SO` and `SOLFUB_ATA_SO`.

## World (all real instructions)

1. Create an mpl-core "Flobits" collection. It holds both the TerraKit deeds (template 592) and the FUB vouchers (589/590/591), as on Flow. Create a Token-2022 ĐUST mint with 8 decimals.
2. Set up Islands:
   - `initialize`, with `flovatar_program = default`, so deeds are checked only by collection and `template_id`.
   - `create_collection`.
   - `create_template` for sky 1, base 2, display 7, lot 9, and the disabled buildings 12/13/14.
   - `set_settings` with `fub_authority = FUB authority PDA` and `fub_building = [12, 13, 14]`.
   - `set_paused(0)`.
3. Set up FUB:
   - `initialize`, with `island_program` set to the real Islands id.
   - `set_sources`, keeping the default layout but with `attach_cpi = true`.
   - `set_operator(0)`.
4. The creator gets a real `islands::terraform` that burns one common deed and produces Island `K313/0001` (scene 1/2/7).

## What the test proves

- Wallet discovery (`chain.walletAssets`) finds the real Island as free and finds the one voucher.
- If the CPI accounts are left out, the real FUB program refuses the commit with `IslandAccountsMissing`, and the voucher stays intact.
- `attachmentAccounts` resolves the right accounts for a common Island: the Islands config, authority and collection, plus template 12, with no `oldTemplate`. Then `fubCommitIx` with 1 voucher is sent as a plain v0 transaction (no ALT) with limit `CU.commit(1)`. Measured: **697 B, 105,107 / 129,000 CU**.
- The logs show `ATKC… FubCommit` calling mpl-core `Burn` (the voucher), then **`AQ72… invoke [2]` → `AttachFub`**, which calls mpl-core `UpdatePlugin` on the Island.
- Readback after the commit:
  - `readIslandLink`: the `IslandState.fub` field is the FUB PDA.
  - The `fub` layer goes from 0 to 12.
  - The Island asset gets the attributes `fub=12` and `fub_id=<FUB PDA>`.
  - Building template usage is 1.
  - The voucher is burned. mpl-core leaves a 1-byte tombstone rather than closing the account.
  - The FUB is `building` with 25 slots.
- The link is permanent: `attachmentAccounts` throws "already has a permanent FUB", wallet discovery shows the Island as not free, and the program refuses a second commit with a fresh voucher, leaving that voucher intact.
- Extra steps on the same linked FUB: operator sync (6 ops, manifest matches the web prediction), then `fub_publish`, then `fun_mint` of 2 items. The F.U.N. goes to the buyer, the exact price in ĐUST is debited, and the Island link still holds afterwards.

## Last run (2026-12-05)

| step | signature | slot |
|---|---|---|
| fub_commit + attach_fub CPI | `cNMufVSggm3U63rJP5JrjDWzpUBnZB3FJFvfcGJ7ypGyjU4nQ5dx8XFVxhwM8Q2ZBnYFXJxvMG2FkRpVK6N1e52` | 51 (readback at 52) |
| fub_publish | `rGicpF21zqJMKVvuz2vj6ZdAhCq1b1wGHSWsc9U44nZgqJuxHFuqMG5FbduEMqFpZVhNge8KHSgT8SJUwLsodyL` | |
| fun_mint | `zojMhvjk6iejr77hpNeGHxAYPuUAkopJTXRUaqAehKkV2ka3QhQAFBfrTasGmHSmc4vQCwDJUZbWukkaSNDqQ44` | 60 |

These signatures exist only on the discarded loopback ledger.

## Not covered

- A real wallet adapter signing in a browser. The transaction is the exact browser-built one, signed with a disposable keypair.
- An Island whose `fub` layer starts with a lot, which needs `oldTemplate` and a swap. The Rust suite covers this in `commit_swaps_lot_for_building_and_checks_owner`.
- Commits of more than 14 vouchers that need `fub_absorb`.
- Epic and legendary Islands.
