# Dedicated machine-payment verifier plan

Status: implementation in progress; local and fixture-backed work only. Production commissioning and a live payment remain gated by review, release, host adoption, and operational readiness.

1. Run an opt-in supervised verifier independently of the general scheduler. Select recent unpaid machine sales at a bounded interval and batch size, coordinate leaders using a renewable shared lock, and recover after termination or lease loss.
2. Dispatch checks to an isolated machine-payment queue while retaining the existing authoritative verification, unique-job and per-payment locks, provider rate limits, settlement, retry and ordinary scheduled recovery. Never infer nonpayment from missing evidence.
3. Record non-sensitive check source, dispatch and worker timing, outcome and health signals, including skipped or deferred work. Preserve the separate machine-authorization outbox and dispensing result.
4. Cover cadence, lease ownership and takeover, queue failures, overlapping triggers, provider limits, delayed evidence, callback retry, and lifecycle behavior with fixtures. Verify compatibility with the existing Jetinno kit.
5. Verify host resources, process supervision, scheduler and queue health locally and in testing before enabling the verifier on payout. Only then run one authorized controlled payment and report stage-by-stage timestamps, without using the manual check during timing.

NetBank webhook payload validation and commissioning remain independent. Do not weaken payment matching, expose credentials, or use raw provider payloads as telemetry. A single observed timing is not a service-level guarantee.

## Local operation and commissioning

The dedicated verifier is disabled by default. On a host with a shared cache supporting owner-aware renewable locks, an enabled NetBank provider, and a supervised worker listening to `x-change-machine-payments`, opt in with `XCHANGE_MACHINE_SALES_DEDICATED_VERIFIER_ENABLED=true` and supervise `php artisan xchange:payments:machine-verifier --no-interaction`. The default interval is ten seconds, the leader lease is 120 seconds and the active sale window remains 180 seconds. Override the interval, lease, queue and batch through the corresponding `XCHANGE_MACHINE_SALES_VERIFIER_*` and `XCHANGE_MACHINE_SALES_FAST_VERIFICATION_*` settings only after verifying worker capacity and the shared NetBank provider limit.

Run `php artisan xchange:payments:machine-verifier-health --json --no-interaction` to inspect the last successful cycle, separate queue-worker heartbeat, queue size and age of the oldest pending job and due check. Heartbeats show recent execution, not future availability or provider responsiveness; inspect provider and callback health separately. The heartbeat warning age defaults to three intervals and can be changed with `XCHANGE_MACHINE_SALES_VERIFIER_HEARTBEAT_WARNING_SECONDS`. A synchronous queue cannot prove an independent worker. The former ten-second scheduler is suppressed while the dedicated verifier is enabled; the ordinary scheduled reconciliation remains enabled according to its existing configuration. `--once` runs one cycle for fixtures and commissioning. Never test an unpaid production QR without an explicitly authorized test.

The verifier first enqueues a lightweight worker heartbeat. Without a recent independent worker heartbeat it pauses new fast payment jobs; newly issued orders use the existing initial check on the ordinary funding queue. An already queued fast job can still hold its uniqueness lock until it runs or its lock expires, so recovery is bounded by that existing lock duration rather than instantaneous.

Operational logs identify the fast trigger, a dispatch request, queue acceptance or a uniqueness skip, worker queue wait, provider-rate deferrals, provider-call duration, and completion status. A dispatch request by itself is not evidence that a unique job was actually queued. The payment-attempt events and authorization outbox remain the authoritative records for verified, settled and delivered stages. Production worker and process supervision must still be verified before commissioning.
