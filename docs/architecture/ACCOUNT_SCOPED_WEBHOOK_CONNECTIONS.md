# Account-Scoped Webhook Connections and Voucher Event Delivery

## Purpose

Account-scoped webhook connections let an issuer notify an external system when a
voucher lifecycle event has reached an authoritative state. The first supported
event is `payment.collected` for payable and settlement vouchers.

The feature separates two concerns:

- The immutable voucher instruction declares which event should be delivered and
  which account-owned connection should receive it.
- The account integration stores endpoint identity, authentication, permissions,
  and credential rotation outside the voucher instruction.

The existing `feedback.webhook` field keeps its redemption and payout-feedback
meaning. It is not reused for payment lifecycle events.

## Account owner workflow

An authenticated account owner opens **Cockpit → Integrations** and can:

1. Create a connection with a key, display name, HTTPS base URL, authentication
   type, secret, allowed events, and allowed methods.
2. Send a non-financial connection test.
3. Suspend a connection when delivery should stop temporarily.
4. Rotate the endpoint or credentials, which increments its configuration version.
5. Revoke a connection permanently.

Secrets are accepted once and are never returned in the page, API response,
voucher instruction, preview, event body, or logs. Connections are owner-scoped;
an owner cannot view or mutate another account's connection by changing an ID in
the request.

## Voucher declaration

Issuance may include an execution subscription such as:

```json
{
  "execution": {
    "schema": "voucher.execution.v2",
    "events": {
      "subscriptions": [
        {
          "event": "payment.collected",
          "delivery": {
            "method": "POST",
            "connection": "unosure-prod",
            "path": "/x-change/payment-events",
            "payload": {
              "external_reference": "{{external_reference}}",
              "pay_code": "{{pay_code}}",
              "amount_minor": "{{amount_minor}}",
              "currency": "{{currency}}",
              "occurred_at": "{{occurred_at}}"
            }
          }
        }
      ]
    }
  }
}
```

The `connection` key is resolved only within the voucher issuer's account. The
approved connection configuration version is pinned when the voucher is issued.
Runtime substitutions come from the fixed allow-list: `event_id`, `event_type`,
`external_reference`, `pay_code`, `amount_minor`, `currency`, and `occurred_at`.
No expression evaluation, provider payload, claimant evidence, or secret is
available to a subscription template.

Supported delivery methods are `POST`, `GET`, `PUT`, and `PATCH`. `GET` payloads
must be non-sensitive query values; JSON bodies are used for the other methods.
There is no literal `UPDATE` method.

## Delivery lifecycle

`payment.collected` is emitted only after the provider evidence has been verified
and the collection accounting transaction has committed:

1. The collection is committed.
2. The immutable subscription is resolved.
3. The issuer-owned connection and pinned version are resolved.
4. A durable outbox delivery is created.
5. A queue worker sends the request.
6. The response status, attempt count, retry time, and safe destination metadata
   are recorded.

The event ID is durable and receivers should deduplicate on that ID. A duplicate
worker run cannot create a second collection or second lifecycle event. Delivery
uses bounded exponential backoff. A suspended or revoked connection prevents new
delivery but preserves the event and its history for review.

## Security boundary

Connections require HTTPS and reject literal IPs, private or loopback networks,
unsafe DNS destinations, credentials in URLs, query strings on the base URL,
fragments, redirects, and invalid paths. Arbitrary `Authorization` headers are
not accepted; bearer authentication is configured through the connection profile.

Generated headers include:

- `X-XChange-Event`
- `X-XChange-Event-ID`
- `X-XChange-Timestamp`
- `X-XChange-Signature` when HMAC authentication is configured

Account owners and authorized operators are the only users who can manage a
connection. Partner API clients may select connections belonging to their bound
issuer account only.

## Cockpit endpoints

These routes are authenticated, CSRF-protected browser routes; they are not
standalone public APIs:

| Method | Path | Purpose |
| --- | --- | --- |
| GET | `/x/cockpit/integrations` | List the signed-in owner's connections |
| POST | `/x/cockpit/integrations` | Create a connection |
| POST | `/x/cockpit/integrations/{connection}/test` | Send a non-financial test event |
| POST | `/x/cockpit/integrations/{connection}/suspend` | Suspend delivery |
| POST | `/x/cockpit/integrations/{connection}/rotate` | Replace endpoint or credentials |
| POST | `/x/cockpit/integrations/{connection}/revoke` | Revoke the connection |

The route actions are throttled. The owner is derived from the authenticated
session; an issuer ID supplied by the browser is never trusted.

## Operational acceptance

The package acceptance suite covers subscription validation, account isolation,
unsafe destinations, durable outbox creation, signed delivery, suspension, and
replay idempotency. Host acceptance must additionally verify that webhook tables
are migrated, the worker is running, and the account owner can reach the
Integrations page.

The current release does not perform a live financial transaction as part of
webhook acceptance. A real receiver should be tested with a non-financial
connection test before enabling a production payment subscription.
