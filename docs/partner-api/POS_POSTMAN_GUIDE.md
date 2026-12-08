# Generic POS Partner API journey

Import `resources/api/x-change-pos-payment.postman_collection.json` and the accompanying `x-change-pos-payment.postman_environment.json`. Set `base_url`, `client_id`, and `client_secret` in the private environment. The client requires `pay-codes:estimate`, `pay-codes:issue`, `pay-codes:pay`, `pay-codes:read`, and `pay-codes:cancel` for the full journey. A client without unbound issuance permission must set `payer_mobile` to a permitted mobile. Check the issuer's funds and enabled provider before issuing.

In collection variables set `sale_amount` in PHP and, if required, `payer_mobile`. `payment_provider` defaults to `netbank`; use `qrph_simulator` only on an explicitly configured non-production simulator. The provider is frozen with the sale. Product, quantity and inventory belong in your POS: compute the sale total there. The collection estimates one sale, freezes its terms and creates an external reference with stable keys. If you change the terms, resolve the existing sale before starting a separate collection copy. Do not clear the keys after a timeout.

1. **Get access token.** The token is stored as an environment secret. Run this again when it expires. Do not share credentials or token responses.
2. **Estimate sale fee.** Read the returned price and fee. This step does not issue a Pay Code.
3. **Issue Pay Code.** Send only after approving the fee; this is a live mutation. On a timeout retry this same request with the same issue key. If the outcome remains uncertain, read the Pay Code by its external reference or seek operator assistance; do not start a second sale.
4. **Create payment QR.** The test script stores the attempt reference and visualizes the QR. Check its recipient and encoded amount before paying once. If the request times out or fails, retain and retry the same QR key; an attempt may already exist. If the attempt expires, do not assume it was unpaid: resolve late-payment exposure before deliberately creating another attempt.
5. **Check payment.** This reads persisted attempt status. It does not trigger provider verification. `settled` confirms the collection; `verified_settlement_pending`, `review_required` and `credited_to_client_funds` are not a settled Pay Code. An unavailable response or an expired/awaiting attempt does not prove the customer did not pay. Preserve the identifiers and retry the status read after connectivity returns.
6. **Simulate completing a settled sale.** This reads the same attempt and stores one local completion marker after matching the Pay Code, attempt, currency and amount from the QR response. Repeating the request leaves the marker unchanged. It does not send a command to a POS, control a device, or provide durable fulfillment tracking.

The cancellation request is an alternative **before QR creation only**. It is intentionally blocked once a QR creation request was attempted, including a timeout, because instructions may exist and later receive payment. It does not claim that a status check alone makes an already issued QR safe to cancel.

## Webhook feedback

Configure an account-owned webhook connection in Cockpit before issuing. Set optional collection variables `webhook_connection` and, only if needed, `webhook_path` (a relative path beginning with `/`). The connection must support POST and `payment.collected`. The raw webhook URL is configured on that connection, not in Partner issuance. Leave both variables empty for status-polling only.

Inspect your receiver for `payment.collected`; match `external_reference`, currency and collected amount to your sale. The event ID and event headers support deduplication and authentication. Verify the connection's configured signature over the exact received bytes and timestamp before accepting a delivery. Persist the event and sale state before returning success, and make fulfillment idempotent. A test inbox is not a production receiver; its contents may be public or expire.

Your backend, not Postman, must own durable sales, verify signed webhooks, reconcile delayed notifications, control POS devices and handle fulfillment errors or refunds. Postman collection variables are demonstration state, not a crash-safe record; retain the identifiers in your POS or another durable record. A callback and a status poll may both report the same collection; treat them as one sale.

## Starting a later sale

The collection is intentionally conservative and keeps its current sale identifiers. After the existing sale is settled and its outcome resolved, reimport a fresh copy from the package file, or clear its generated collection variables (`sale_reference`, `frozen_sale`, `issue_key`, `qr_key`, `cancel_key`, `estimate_sale_reference`, `pay_code`, `attempt_reference`, `attempt_amount_minor`, `qr_requested`, `payment_state`, `payment_amount_minor`, `payment_currency`, `completed_sale_reference`) before estimating a new sale. Duplicating a collection may also copy its variables; check them before starting. Do not clear identifiers to escape a timeout, uncertain payment, or pending reconciliation. Keep the three environment credentials and optional connection configuration private.

## Regeneration and checks

The generator validates the POS operations against the package OpenAPI document and emits the collection deterministically:

```bash
node scripts/partner-api/generate-pos-collection.mjs
node --test tests/partner-api/pos-collection.test.mjs
```

The collection is a guided client, not an automatically chained transaction runner. Each economic operation is a separate explicit Send. Run it against fixtures or testing before any live test.
