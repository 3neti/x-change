# Generic POS payment compass

- x-change's Partner OpenAPI and actual endpoint behavior govern this collection; the POS owns products, quantities, inventory and fulfillment.
- One sale has a durable external reference and separate stable issuance, QR and cancellation idempotency keys. Preserve them after timeouts, restarts and retries. A new sale or attempt must be a deliberate decision after resolving the existing one.
- An estimate precedes issuance. A live issuance can charge the issuer even if the customer never pays. Display the fee and make the issuing request a separate, explicit step.
- QR creation is not payment; customer reports, timeouts, missing webhooks and expired QR codes do not prove non-payment. Never ask for a second payment while the outcome is uncertain.
- A settled attempt and a `payment.collected` event are authoritative signals with distinct delivery channels. Status reads persisted state and does not itself query NetBank; background monitoring and reconciliation remain necessary.
- Match the sale, currency and appropriate amount. Handle duplicate webhooks and repeated status checks idempotently. The Postman completion step is a local simulation, not a physical fulfillment command or durable POS ledger.
- Real webhook subscriptions use a previously configured, account-owned connection and its supported event, method and path. The webhook endpoint is not a Partner API connection-management feature. Preserve x-change's runtime payload placeholders through Postman substitution.
- A reliable POS validates webhook authenticity, persists event IDs and sale state durably, acknowledges only after durable recording, and reconciles delivery failures and machine faults. A 200 response from a test inbox proves receipt, not physical delivery.
- C5FL live evidence on 2026-12-08: QR created, PHP 10.00 settled, attempt status returned `settled`, and Webhook Relay returned 200 for `payment.collected`. This does not prove physical fulfillment or all production failure modes.
