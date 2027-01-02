# DIRECT escrow activation policy

## Plan

1. Ship an instance-wide YAML policy with `lenient` as the explicit example and default. `stringent` requires a settled source debit. Reject malformed policy files.
2. Keep Cockpit affordability, the dedicated hold, immediate locked stamp, and the bank submission lifecycle. Under the lenient policy, the worker may activate an existing locked Pay Code when the structured NetBank inspector verifies the exact Pending DIRECT transaction against the frozen reserve request. Record the receiving-side credit as pending and reconcile it separately. Audited Collect remains available for a matching posted credit.
3. Persist the accepted evidence with the original reserve, post escrow, and activate the existing code exactly once. Preserve the bank's Pending status in the evidence and retain the existing rejection and conflict gates.
4. Journal funds held, locked code preparation, DIRECT submission, Collect evidence, gate decision, Treasury posting and code activation under the reserve correlation ID.
5. Test QDZB and TK75, replay, and the stringent and conflict cases with fixture banking. Keep both payout-wide switches and the capped advance off, and leave 2EKZ's return held.

## Compass

x-change owns the instance policy, Treasury authority, escrow posting and activation. emi-core owns the provider contracts. emi-netbank owns the interpretation of bank records. x-journal records what happened and why. Only accept authenticated, transaction-specific evidence. Do not infer a posted credit from a balance change.

## Commissioning

Use `commissioning/manifests/direct-escrow-activation.yaml` as the template.
Set `XCHANGE_DIRECT_ESCROW_POLICY_FILE` to the absolute path of the host's local YAML file. Run `php artisan xchange:reserve:preview-direct-policy` to validate and review the effective policy and operational switches. The worker and audited Collect action both read the policy. An omitted file setting uses the package default. A configured file must contain the expected schema and an explicit supported policy.

The YAML governs what evidence can activate an existing Pay Code. The legacy
transaction-scoped cap is separate. With that cap off, lenient mode can activate
the code before the receiving bank credit is observable, so the shared account
may temporarily have less cash than its recorded obligations. The reconciliation
worker keeps the credit pending until its bank evidence matches, and flags
conflicting evidence for review. Commissioning the policy does not turn on
payout-wide submissions or automatic returns.
For NetBank Collect, use Treasury's audited action with the actual posted credit. A saved review whose only failure was Pending settlement may be reviewed again for the same reserve under the lenient policy. The prior confirmation remains in the journal.
