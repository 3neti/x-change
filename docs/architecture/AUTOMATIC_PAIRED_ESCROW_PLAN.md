# Automatic escrow issuance for 0068 → 0019

## Compass

emi-core carries bank evidence. emi-netbank verifies each bank ledger.
x-change owns the scoped pilot, the audited Collect fallback, and the
exactly-once Treasury posting and Pay Code issuance. Cockpit opens the stamp
after the original issuance succeeds.

## Plan

- Use the existing commissioned owner, account link and frozen bank route.
  Enable the paired-ledger path with
  `XCHANGE_RESERVE_PAIRED_LEDGER_VERIFICATION_ENABLED` only after verifying
  authenticated NetBank evidence. Leave both payout-wide switches off.
- Verify the exact transfer ID, reference, accounts, customer, PHP amount and
  DIRECT rail on one settled debit and one settled credit. A pending Credit
  detail may coexist with a settled debit. Missing, pending, conflicting or
  duplicate bank evidence cannot authorize Treasury posting.
- Use the existing budget, retries, request lock, Treasury posting and
  issuance handoff. Leave a verified debit pending while awaiting the credit
  and offer the audited Collect fallback. Paired-ledger mode requires both
  entries even if a separate settled-debit liquidity cap is configured.
- Use transaction 534778168 (Pay Code 5BAQ) as a sanitized fixture for the
  observed status split. Add delayed settled destination evidence to the
  fixture, then verify one posting, one Pay Code and automatic stamp opening.
  Verify replay, failures, scope and audited fallback. Before commissioning,
  check whether live account history can actually provide the settled
  destination record, using only existing transactions. No live transfer.
