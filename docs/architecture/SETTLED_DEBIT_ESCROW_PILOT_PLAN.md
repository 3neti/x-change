# Settled-debit escrow pilot

## Compass

- emi-core defines the bank-facing evidence and balance contracts.
- emi-netbank interprets NetBank transfer, ledger, and fee evidence through those contracts.
- x-change owns pilot eligibility, liquidity allocation, Treasury posting, delayed credit reconciliation, and Cockpit status.

## Scope

The pilot applies to Francesca's commissioned NetBank route from 113-001-00006-8 to 113-001-00001-9. Both payout-wide switches stay off. Exercise the flow with fixtures before enabling it. Do not submit a live transfer as part of implementation or acceptance.

## Evidence and issuance

1. Reuse the original reserve request and provider transaction ID. Verify the settled source debit and transfer detail through emi-core, matching the frozen reference, both account numbers, amount in minor units, PHP currency, and DIRECT rail.
2. Require explicit fee evidence compatible with the existing zero-fee Treasury posting. The current emi-core debit verifier explicitly leaves ambiguous fees unresolved. The NetBank adapter can report a verified debit when a fee field echoes the principal. Extend the EMI evidence contract and provider implementation to distinguish confirmed zero fees from ambiguous evidence before allowing early posting. Pending or unavailable evidence keeps the request pending. Conflicting evidence requires review.
3. Allocate spare verified 0019 liquidity and persist the exposure as part of the guarded Treasury transition. Post the reserve and issue the existing Pay Code exactly once. Record settled source debit and allocated shared liquidity as the verification basis. The existing Cockpit issuance handoff opens the stamp when issuance finishes.

## Liquidity and later credit

- Bind a fresh, authenticated 0019 available balance to its Treasury resource. Protect existing obligations, count each obligation once, and exclude the expected credit until verified.
- Serialize cap allocation against the shared resource. The allocation must fit both spare liquidity and the configured aggregate pilot cap. Count unreconciled exposure even after redemption. Stale or insufficient liquidity leaves the transfer on the existing exact two-ledger path.
- Reconcile through budgeted EMI reads using the frozen transfer identity. A matching destination credit closes the exposure once and creates no second posting or Pay Code. Missing credit leaves exposure open. Conflicting evidence requires review. Preserve the original issuance and reconciliation evidence separately.

## Fixture acceptance

- Exact settled debit and confirmed zero fees can issue once on the commissioned route with spare liquidity. Wrong destination, amount, rail, transaction, or reference, unavailable evidence, and ambiguous fees cannot early-issue.
- Stale balances and a full cap fall back to exact two-ledger verification. Concurrent issuance requests cannot allocate the same available capacity.
- Replay preserves one reserve and one Pay Code. Delayed credit frees capacity once, including after redemption. Conflicting credit enters review without repeating a posting.
- Cockpit opens the stamp after issuance. Both payout-wide switches stay off throughout the fixtures.

## Local implementation

The default cap is zero. A positive `XCHANGE_RESERVE_SETTLED_DEBIT_CAP_MINOR` can enable early posting only for the existing commissioned route, with both payout-wide switches off and an adapter implementing the optional emi-core zero-fee verifier. Deploy the compatible EMI packages before commissioning this setting.

The admission check uses an authenticated balance sampled within 30 seconds and locks the shared Treasury resource and inventory while allocating. It uses the larger of positive inventory or positive position balances as protected obligations. It discounts the bank snapshot by the maximum unverified inbound amount, including the current transfer, so an early-visible credit cannot fund its own admission. This is a conservative cash floor.

The minute recovery worker checks issued exposures using the strict two-ledger provider. A conflicting result retains the exposure for review. Turning the cap back to zero prevents new early postings while issued exposures remain eligible for reconciliation.
