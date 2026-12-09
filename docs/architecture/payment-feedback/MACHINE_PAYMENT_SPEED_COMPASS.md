# Machine payment speed compass

- x-change owns payment-attempt state, authoritative matching, settlement, monitoring, machine-sale state, and the authorization outbox.
- emi-netbank owns provider-specific webhook authentication and normalization; provider notifications are hints until independently verified.
- Vendor drivers own protocol translation. Do not assume Jetinno supports an undocumented check command.
- Hosts own secrets, provider registration, worker and scheduler provisioning, and commissioning.
- Every trigger converges on the same locked, idempotent payment attempt and frozen sale. A duplicate signal must never produce a second credit or dispense authorization.
- Payment confirmation is not dispensing. Preserve the machine's separate dispensing result, and recover safely when notifications or callbacks fail.
- Faster detection must be bounded and measurable; do not weaken evidence, access control, provider limits or late-payment reconciliation.
