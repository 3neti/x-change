# Disbursable issuance and escrow

## Compass

An issuer confirms a priced instruction once. X-Change owns the decision about where to reserve principal, the commercial fee, the funding order, and the resulting Pay Code. Account selection comes from the authenticated issuer in Quick Generate and the bound issuer in the Partner API. An account-backed Fund and Issue order freezes that selection when it requests external funding.

| Phase | Shared bank account | Dedicated bank account |
| --- | --- | --- |
| Confirm | Check owner, price, available Client Funds and issuance policy. | Check the same terms against the selected account and its Treasury connection. |
| Secure escrow | Use the local Treasury reservation in the issuance transaction. There is no bank-to-bank transfer. | Hold principal and the quoted fee, freeze the transfer reference and shared escrow destination, then submit through the existing reserve worker after commit under commissioned controls. |
| Finalize | Commit the voucher, principal reservation and fee through the shared issuance action. | Require matching settled provider evidence, post the reserve to Treasury and issue against the posted principal. Claim disbursement uses the frozen shared escrow source. |
| Complete | Return the existing Pay Code and receipt. | Return the existing reserve reference while pending and expose the Pay Code after issuance. Uncertain transfers retain their hold for reconciliation. |

EMI Core supplies the account-transfer and settlement evidence contracts. EMI NetBank interprets its provider records. The two X-Change strategies reuse these contracts and the existing audited settlement policy. The separate sandbox peer remains subject to its commissioned account mapping and allocation controls.

## Entry points

- **Quick Generate** selects the strategy on the server. A commissioned dedicated account can use Fund and Issue for its funding shortfall when dedicated on-demand funding is enabled.
- **Fund and Issue** first holds the available Client Funds and collects the external funding required by the accepted quote. Verify Now and the scheduled worker check the same intent. Verified payment resumes the original order. The strategy uses its frozen funding connection even if the issuer selected another account while payment was pending.
- **Partner API** uses the same strategies for account-backed direct issuance and account-funded continuation. For a direct dedicated issuance, POST to the existing pay-codes endpoint with the external reference and Idempotency-Key. HTTP 202 includes the reserve reference and status URL. Poll with the pay-codes:read scope or repeat the original POST with the identical key and instructions. A Pay Code is usable once issuance commits. Partner quotas and external references remain reserved across this interval.

## Acceptance and rollout

Exercise the local shared reservation, dedicated transfer, charged fee, delayed settlement, lost response, changed account preference, changed request on replay and duplicate workers with provider fixtures. Interleave Verify Now with a worker that owns the funding-intent lock. Check one settlement, one linked reserve for dedicated funds, one issuance and the original result on replay.

The additive migration links a Partner reservation to one dedicated reserve transfer. Apply it before consumers or workers use this code. Rollout and bank commissioning are separate decisions.
