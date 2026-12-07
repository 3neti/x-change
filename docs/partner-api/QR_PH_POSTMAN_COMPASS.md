# Partner QR Ph demonstration compass

- OpenAPI and x-change package code are the source of truth; Postman simulates a generic client.
- Issuance funding and the customer's payable QR are separate transactions. A pending or ambiguous result is never authority to repeat payment or dispense.
- Use one durable sale reference, independently stable issuance and payment-attempt idempotency keys, and verify settlement before recording a simulated dispense.
- Sign and verify the exact webhook bytes, deduplicate event IDs, and distinguish collection success from physical delivery.
- Local fixture evidence: Partner payable issuance, QR creation and replay, delayed provider observation, one collection, and attempt status passed. Account event subscription in Partner issuance currently fails request validation because legacy event wildcard rules also apply to `subscriptions`; resolve and test this before release.
- The existing voucher subscription branch is uncommitted and based on an older v2 contract. Its subscription shape is useful, but its subscriptions-only event object cannot replace the current executable-event model. Merge additively and retain both sets of safeguards.
- A POST webhook signature defect was reproduced with slash-containing JSON: the signed bytes differed from the re-encoded request. JSON-body delivery now sends the stored signed bytes; the focused delivery tests pass. GET signature semantics still require separate review.
- Live payout, actual WebhookRelay delivery, and physical dispensing are not yet verified.
