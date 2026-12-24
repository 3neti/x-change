# One-time sandbox escrow allocation

The [unified issuance plan and compass](unified-escrow-issuance.md) describes Quick Generate, Fund and Issue, and the Partner API on the authoritative host.


## Plan

1. Keep payout authoritative for Francesca's 0068 Client Funds. Freeze a ₱25 principal, the accepted server-calculated fee, the sandbox identity, 0019 destination, and original issuance instructions. Reserve principal and fees in one payout transaction.
2. Give the isolated sandbox an expiring, scoped capability. Bind it to the same reserve and allow one durable claim. A replay returns the original claim receipt. Carry only the authorization across instances.
3. Keep allocated reserves outside ordinary submission and recovery queues. A future authenticated handoff will consume the claimed allocation while submitting the frozen transfer exactly once, through the authoritative payout ledger.
4. Require exact matching debit and credit before posting to shared escrow and issuing the original Pay Code. Keep the reserve held while the outcome is uncertain. Expiry may release an unclaimed allocation that never submitted. A claimed hold requires explicit reconciliation.
5. Exercise both ledger boundaries and replay with fixtures. Commission any authenticated transport and submission handoff only after fixture coverage and an independently verifiable bank credit source are in place.

## Compass

- Payout owns the spendable Client Funds balance and the principal and fee holds.
- The sandbox carries a scoped authorization and creates no local Client Funds.
- A scoped claim, bank transfer, Treasury posting, and issuance each have an independent idempotency boundary.
- Verify the exact money movement before issuing. Preserve the hold on uncertain evidence.
- Keep payout-wide submissions and automatic returns off. Run fixtures without a live provider.

## Current scope

The allocation service reserves, claims and safely expires an unclaimed hold. It uses application-internal entry points. An authenticated inter-instance transport and a claim-to-submission handoff are separate commissioning work. No bank transfer or issuance can be triggered by claiming an allocation in this implementation.

### Reserve on Issue in the 0068 sandbox

The optional automatic control quotes one PHP disbursable Pay Code with selfie and signature. Quick Generate displays the principal, issuer fee and total before Issue. The authenticated sandbox relays that one intent to Payout. Payout serializes requests on the commissioned account link and commits the principal hold, fee hold, claim and submission authorization in one database transaction. The existing reserve worker performs submission and the settlement check gates issuance.

Commission this only after the account owner authorizes ongoing issuance by the named sandbox actor. On Payout, set `XCHANGE_ESCROW_PEER_AUTO_ACTOR_ID` to that peer's sandbox user ID and `XCHANGE_ESCROW_PEER_AUTO_ACCOUNT_LINK_ID` to the approved 0068 provider account link. The existing immediate-submission pilot must match the owner, link and destination. On the 0068 sandbox enable `XCHANGE_ESCROW_SANDBOX_AUTO_ISSUE` for the existing configured owner and authenticated peer connection. Neither Payout-wide live submission nor automatic returns should be enabled.

A changed quote or insufficient funds rolls the hold back. The browser retains the order ID in its tab and can repeat the same request after a lost response. Once a reference exists it reads progress on that allocation. Operators can correlate the peer, sandbox actor and order in the allocation. A new issuance gets its own order ID. Existing preallocated holds use the original handoff.
