# Dedicated escrow sandbox lifecycle

## Plan

1. Reproduce payout's 0068 Client Funds position and shared 0019 escrow in a disposable database. Commission a synthetic issuer and enable the immediate pilot only for that account link. Keep payout-wide submissions and returns disabled.
2. Use fixture-only credentials and prevent stray HTTP requests. Exercise Cockpit issuance, the reserve worker, the released NetBank adapter, Treasury posting and Pay Code issuance. Never copy production credentials or data.
3. Run exact settlement, delayed credit, missing credit, conflicting credit, duplicate credit and provider outage scenarios. Replay the issuance request and worker. Assert at most one simulated transfer, one posting and one Pay Code.
4. Verify the original issuance view opens the stamp on completion. Run the Cockpit polling and stamp fixtures locally. A browser acceptance run on an isolated host remains the final UI check.
5. Confirm a machine-readable authoritative 0019 credit source with NetBank before commissioning unattended issuance in payout. Retain audited Collect as fallback. Apply no payout configuration change through this scenario.

## Compass

- Require independent bank evidence for both sides of the exact frozen transfer before issuing. Balance changes alone cannot establish payment identity.
- Retry verification against the original transaction and retain the original request and audit trail.
- Mirror payout's roles and routing with isolated credentials, balances and provider responses.
- emi-core defines evidence contracts. emi-netbank verifies its ledger responses. x-change owns the durable reserve, Treasury posting and issuance.
- Keep the pilot scoped to 0068 → 0019, with both payout-wide switches off.

## Run locally

From the x-change package checkout, with Composer development dependencies installed, run `composer lifecycle:escrow-sandbox`. This runs in the testing environment with an in-memory SQLite database, isolated cache and fake queue and HTTP requests. All funds and replies are synthetic. The account numbers identify only fixture records.

The fixture exercises the NetBank DIRECT response variant that echoes the principal in the fee field. That variant already requires both ledgers. Before production automation, establish exact credit evidence for other fee shapes too. Missing, ambiguous and mismatched credit rows in this fixture leave the reserve pending without issuing.
