# Audited NetBank escrow returns

## Plan

1. Commission a pilot only after fixture acceptance. Scope manual returns to explicitly selected bank account links and keep automatic return submission off.
2. On cancellation or expiry of an eligible unclaimed reserve-backed Pay Code, close the claim and atomically move the released principal into the existing return hold. Present its return reference as awaiting operator action.
3. A Treasury operator uses that exact reference to check for an existing DIRECT return before submitting one through NetBank. If the submission outcome is uncertain, investigate the same reference. Never create a second return to resolve an uncertain submission.
4. Confirm the completed Collect credit against the frozen return, the settled DIRECT transaction details and the matching source debit. Record the operator, NetBank transaction identity and Collect evidence reference in x-journal.
5. Claim the provider transaction and use the existing return posting to restore the originating Client Funds in one transaction. Replays return the same result. Verify expiry, cancellation, mismatches and replay in fixtures before changing payout.

## Compass

- The shared escrow holds principal until the bank return is verified.
- One terminal obligation has one return and one Treasury posting.
- The operator attests to the Collect record. The application verifies the independent NetBank debit and frozen request.
- Cancelling a Pay Code ends its claim. Returning funds is a separate state.
- Keep automatic return submission off during the pilot. A read-only confirmation never submits bank transfers.

## Operator procedure

Use emi-core v2.6.0 and emi-netbank v2.9.0 or compatible later releases. Set `XCHANGE_MANUAL_RETURN_ACCOUNT_LINKS` to the approved bank account link IDs and `XCHANGE_MANUAL_RETURN_OPERATOR_IDS` to the assigned Treasury operators. Keep `XCHANGE_RESERVE_TRANSFER_RETURNS_ENABLED` off. Restrict access to Laravel Cloud command execution to authorized operators. The operator ID records the person attesting to the Collect evidence.

Inspect an existing hold with `php artisan xchange:reserve:confirm-manual-return RETURN_REFERENCE --operator=OPERATOR_ID`. After locating the exact Collect credit for the frozen return, execute `php artisan xchange:reserve:confirm-manual-return RETURN_REFERENCE NETBANK_TRANSACTION_ID --operator=OPERATOR_ID --confirm-collect`. This command only reads NetBank. It never sends the return. If the reference, route, debit, amount, or credit fails verification, leave the hold in place and investigate the original transaction.
