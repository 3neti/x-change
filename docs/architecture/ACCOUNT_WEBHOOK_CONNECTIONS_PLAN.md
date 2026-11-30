# Account-Scoped Webhook Connections Plan

1. Store owner-scoped connection profiles with encrypted credentials and versioned rotation.
2. Validate v2 event subscriptions against the issuer account and connection permissions.
3. Create an outbox row after committed verified payment collection and deliver it through a
   replay-safe queue job.
4. Provide an authenticated Integrations workspace for creation, suspension, revocation, and
   rotation without exposing secrets.
5. Expand delivery health, receiver testing, and additional lifecycle events only through
   additive, reviewed contracts.
