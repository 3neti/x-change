# Instant Pay Code issuance

## Compass

x-change owns the issuer's consent, holds, Pay Code identity, and redemption
readiness. emi-core carries provider evidence and emi-netbank reports what the
bank verified. Payout owns transfer verification and Treasury follow-up.

## Plan

- Keep shared issuance on its existing synchronous 0019 ledger reserve and
  fee path. Return an issued, redeemable Pay Code in the response.
- For a commissioned dedicated Cockpit issuance, bind one locked Pay Code to
  the frozen reserve in the hold transaction. Return the stamp and claim link
  with Preparing funds. Replays reuse the same voucher ID and code.
- Keep the existing durable worker, idempotent DIRECT submission and Treasury
  posting gates. Finish normal voucher generation against the same locked
  record only after Treasury posting. Preserve holds during ambiguous bank
  results. Release holds and close the locked code on definitive rejection.
- Exercise shared and dedicated paths in a local Payout lifecycle scenario
  with isolated state, fake provider evidence and no live transfer. Include
  claim rejection before escrow, delayed activation, replay, posting and fee
  checks, and stamp opening in the original browser tab. Keep production
  configuration and the payout-wide switches unchanged.

## Running the fixture on a local host

Use a disposable SQLite database named
`xchange_instant_issuance_fixture_<suffix>.sqlite`, the testing environment,
the NetBank deployment profile, the synchronous queue and local storage. Leave
payout-wide submission and returns disabled. Use the installed package or the
documented temporary Composer path manifest.

Run migrations and prepare the fixture with
`php artisan xchange:lifecycle:prepare --seed --user-float=0.00 --no-interaction`.
Use the reported test user ID as the issuer. The dedicated half leaves its
test voucher in the disposable database, so use a fresh database for each run.

```bash
php artisan xchange:lifecycle:run instant_pay_code_issuance \
  --issuer=2 --no-claim --json --no-interaction
```

The shared half reports a redeemable Pay Code before rolling back the shared
fixture. The dedicated half reports the stamp descriptor before submission,
the blocked claim while bank evidence is missing, and activation of the same
code after the simulated settlement. Cockpit component tests exercise opening
the stamp and updating the funding label.
