# Dedicated machine-payment verifier compass

- x-change owns check orchestration, payment state, settlement, telemetry and the authorization outbox; the provider remains authoritative for payment evidence.
- A supervised verifier prompts the existing idempotent engine. It never credits, settles, or authorizes dispensing independently.
- Shared cache leadership and per-attempt locks protect multiple processes, retries and manual checks. Lease loss must stop dispatch before another leader takes over.
- Shared provider limits and slow recovery remain in force. A missing or delayed payment observation is not proof of nonpayment.
- Payment authorization is distinct from physical dispensing; only the vendor's subsequent dispensing result establishes that outcome.
- Hosts own process supervision, worker sizing, credentials and commissioning. Fast verification is opt-in; no production change is implied by implementing it.
- Instrument only operational identifiers and timestamps, never credentials, QR content, raw provider payloads or unnecessary personal information.
