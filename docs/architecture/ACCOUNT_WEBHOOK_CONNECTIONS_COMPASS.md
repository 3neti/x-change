# Account-Scoped Webhook Connections Compass

Voucher instructions declare immutable lifecycle subscriptions under `execution.events`.
Account-owned webhook connections hold endpoint identity, credentials, permissions, and
rotation state. The execution engine emits `payment.collected` only after authoritative
collection and accounting commit, then records a durable outbox event before delivery.

Connections are owner-scoped and never expose secrets in instructions, previews, logs, or
callback bodies. Delivery is limited to HTTPS, approved methods, fixed runtime variables,
bounded retries, and safe destinations. Receivers deduplicate using the durable event ID.
