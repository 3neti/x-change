# Partner QR Ph Postman demonstration plan

Build a generic, package-owned Postman collection from the Partner OpenAPI contract. Demonstrate one payable issuance, one customer QR, verified collection and an account-scoped `payment.collected` notification. Preserve one sale reference and stable idempotency keys throughout recovery.

Before payout, validate Partner issuance of an account-owned event subscription, webhook signature and delivery, duplicate handling, and the generated collection with fixtures. Publish and adopt the package, verify testing, then commission the explicitly authorized payout demonstration. The user pays one agreed nominal amount after reviewing the QR and destination.

The `codex/execution-event-subscriptions` voucher work specifies typed `execution.events.subscriptions` and account-owned connections. Integrate that design additively onto the current voucher main and released v2 contract: preserve existing executable event definitions, settlement, value flow, document requirements and fail-closed execution guards. Coordinate with the owner of the existing uncommitted work rather than overwriting it. Then adapt x-change request validation and normalizer, prove subscriptions survive DTO round trips, and verify the exact webhook bytes and HMAC in the full issuance-to-delivery fixture.

The proposed temporary receiver is the WebhookRelay bin at `https://bin.webhookrelay.com/v1/webhooks/46cd7358-7181-4313-885c-db573bd23fe0`. Reconfirm its availability and configuration before use; its events are public and expire. Do not put secrets or customer information in the collection or test payload.
