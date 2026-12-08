# Partner API: getting started

Use the Partner API to add Pay Code payments to a POS or another application. For a guided, manually controlled run, import the [POS payment collection](../../resources/api/x-change-pos-payment.postman_collection.json) and its [environment template](../../resources/api/x-change-pos-payment.postman_environment.json). See the [Postman guide](POS_POSTMAN_GUIDE.md) for the complete walkthrough and the [API reference](README.md) for other journeys.

## Before you start

1. Obtain access to an enabled x-change instance and create a client in **Cockpit → API Clients**. Save its secret securely. Confirm the account's enabled payment provider, available funds and issuance fees.
2. Set `base_url`, `client_id` and `client_secret` in a private Postman environment. For the full collection grant `pay-codes:estimate`, `pay-codes:issue`, `pay-codes:pay`, `pay-codes:read` and `pay-codes:cancel`. Request only the scopes your integration needs.
3. Set `sale_amount` in PHP and, if the client cannot issue unbound Pay Codes, an allowed `payer_mobile` in collection variables. The default payment provider is `netbank`. The POS calculates the price and owns the sale.
4. For webhook feedback, configure an account-owned connection in Cockpit, then set its name in `webhook_connection`. It must support POST and `payment.collected`. The destination URL belongs to the connection, not the issuance request. Webhooks are optional; status reads remain available.

## Payment journey

| Step | Request | What to keep |
| --- | --- | --- |
| Authenticate | `POST /oauth/token` using client credentials | Token until expiry; renew when needed. |
| Estimate | `POST /api/partner/v1/pay-code-estimates` | Review the estimated fee; this does not issue a Pay Code. |
| Issue | `POST /api/partner/v1/pay-codes` | A unique `external_reference`, stable issuance idempotency key and returned Pay Code. Issuance may charge a fee. |
| Create QR | `POST /api/partner/v1/pay-codes/{code}/payment-attempts` with `{"provider":"netbank"}` | A separate stable QR idempotency key, attempt reference, amount and currency. Show the QR and ask the customer to pay once. |
| Check | `GET /api/partner/v1/pay-codes/{code}/payment-attempts/{reference}` | The latest persisted attempt status. This does not trigger a provider check. |
| Fulfill | React to confirmed collection | Persist fulfillment against your sale and perform it once, even if a webhook and polling both report success. |

All Partner API requests use `Authorization: Bearer <token>` and `Accept: application/json`. Write requests use JSON and the required `Idempotency-Key`. Amounts in the issuance request are PHP major units; the attempt and event `amount_minor` use minor units (₱10.00 is `1000`). Inspect the deployed instance's OpenAPI specification for the authoritative request and response schemas.

## Understand the result

- `settled`: collection completed. Verify the Pay Code, attempt, amount, currency and sale before fulfillment.
- `verified_settlement_pending`: payment evidence was verified but collection is incomplete. Do not ask the customer to pay again; allow recovery.
- `review_required`: conflicting or ambiguous evidence needs review. Do not fulfill or take another payment without resolving it.
- `credited_to_client_funds`: funds were credited to Client Funds, not collected against this Pay Code; it is not a successful POS sale.
- Waiting, expiry, a timeout or an unavailable service does not establish that no payment occurred. Preserve the sale and request identifiers and recover its outcome.

## Webhook and connectivity recovery

An account-scoped `payment.collected` subscription can be included in the voucher execution instruction when issuing, using a configured connection. See the [connection guide](../architecture/ACCOUNT_SCOPED_WEBHOOK_CONNECTIONS.md) for the instruction, payload templates and signature handling. Verify any configured signature over the exact received bytes and timestamp, match the event to your sale, persist it and deduplicate deliveries. The other optional Partner payment-event mechanism is configured by an operator and is distinct; see [payment notifications and API boundaries](README.md#payment-notifications-and-api-boundaries).

When a request times out, retry the same request with its original idempotency key. Keep your external reference, Pay Code and attempt reference in durable storage; Postman variables are only demonstration state. Reconnect and read the attempt status, and reconcile delayed webhooks. A QR that expired or a lost response may still have been paid: resolve the outcome before creating another attempt or cancelling. The collection's simulated completion does not control a physical device.

Never put credentials or access tokens in URLs or shared collections. Use a testing environment first and explicitly authorize any live payment.
