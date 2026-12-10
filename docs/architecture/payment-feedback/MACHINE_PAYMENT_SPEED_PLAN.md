# Machine payment detection plan

The dedicated verifier work supersedes the scheduler-only portion of this historical plan. See [Dedicated machine-payment verifier plan](DEDICATED_MACHINE_VERIFIER_PLAN.md) and its [compass](DEDICATED_MACHINE_VERIFIER_COMPASS.md) for the current implementation and commissioning gates.

Status: implementation in progress. This work is separate from the postponed UI-based Verify Now plan. The fast scheduler and Partner API check are local, disabled or unreleased work; they are not commissioned for live use.

1. Reuse the existing authoritative payment verification and settlement action for webhook, immediate checks and short-interval monitoring. Never create a replacement payment attempt on a retry.
2. Review the existing authenticated NetBank funding webhook, its durable receipt and routing. Enable a machine-payment wake-up only when a unique payment attempt can be identified from authenticated evidence; retain provider verification and reconciliation for missed notifications. Confirm production webhook registration and event fields with NetBank before commissioning.
3. Add bounded, configurable fast checks for active unpaid machine sales, with one in-flight check per attempt, provider limits, backoff, and existing slower recovery after the active window.
4. Provide an authenticated, rate-limited immediate check of an existing machine order, without inventing a Jetinno protocol extension. Return accurate in-progress, awaiting, verified, settled, review and unavailable states; never treat missing evidence as a failure or as permission to create another payment.
5. Send the existing durable, retryable machine authorization after settlement. Confirm callback delivery and record physical dispense only on the vendor's separate result.
6. Test concurrent triggers, duplicate evidence, delayed notifications, ambiguous and failed provider checks, retries, and timing metrics with fixtures. Establish a production measurement baseline before selecting an operating interval or latency target.

Do not enable new live provider traffic or deploy without commissioning and the normal release gates. Do not change the postponed Verify Now UI.

## Current investigation

The existing funding webhook persists authenticated receipts and queues Funding Intent verification. Its NetBank adapter currently normalizes only an event type, without a VCA or transaction identifier. The receiver now returns HTTP 200 for an authenticated, durably recorded NetBank receipt, as described by NetBank's documentation; other providers retain HTTP 202. NetBank states non-200 responses are not retried. Confirm the actual registered notification contract, IP handling through Cloud proxies, payload format, acknowledgment behavior, and availability before enabling the live path. Never assign an unidentifiable notification to a machine sale. A redacted incoming-credit payload has been requested from NetBank support.

The draft `POST /machine-sales/{device}/{order}/payment-check` is a Partner API endpoint scoped to the sale's OAuth client, not a Jetinno A5 command. Its OpenAPI contract and shared provider-rate control are implemented. Complete generated collection integration, ambiguity and concurrency coverage, and an end-to-end settlement test before release. A Jetinno client needs an agreed way to invoke it.

The opt-in fast scheduler runs the existing unique verification job every ten seconds for a bounded window of recent, unpaid machine sales. Verify scheduler behavior in Laravel Cloud, rate limits, concurrent deployments, backlog fairness and worker availability before enabling it.
