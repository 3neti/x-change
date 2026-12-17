# Campaign shirt claim plan

## Current payout pricing

A read-only quote in payout on 2026-12-17 used the effective billable
`pay-code` catalog v6 and the existing zero-face-value, mobile-bound
collection completion instructions. It returned PHP 0.80 per Pay Code.
Full Name (`inputs.fields.name`) was PHP 0.30 and mobile validation
(`cash.validation.mobile`) was PHP 0.50. The three proposed shirt input
keys were absent from that catalog. The quote did not issue a Pay Code or
charge anyone.

## Form and campaign behavior

1. Keep the existing reusable QR, settled payment recognition, one completion
   Pay Code per payment, and SMS link to the existing claim endpoint.
2. Add a campaign option that freezes allowed colors and sizes with the
   completion instructions. The generic Form Flow handler captures required
   Name, Color and Size and optional Remarks on one screen. A campaign may
   preselect allowed choices such as Blue and XL. Freeze the defaults with the
   lists and let the claimant change them. Use **Continue**
   on intermediate steps and **Save shirt details** on submission.
3. Validate Color and Size against the frozen choices on the server and bound
   the remarks length. Save the answers to the claim associated with this
   recognition. Display them on the matching paid row in Cockpit and mark it
   **Claimed** after successful submission. Paid rows may await shirt details.
4. Existing name-only campaigns and already issued claims retain their
   instructions. A second payment from the same mobile can have different
   answers through its own claim.

## Tariffs and commissioning

| Component | Catalog key | Unit price |
| --- | --- | ---: |
| Full Name | `inputs.fields.name` | PHP 0.30, verified |
| Color | `inputs.fields.color` | PHP 0.30, approved for commissioning |
| Size | `inputs.fields.size` | PHP 0.30, approved for commissioning |
| Remarks | `inputs.fields.remarks` | PHP 0.30, approved for commissioning |

The owner approved PHP 0.30 per new field. Under the existing
issuance pricing model, charge each enabled input once per issued Pay Code.
Remarks is optional to answer. If enabled and priced as proposed, its charge
is part of the issuance quote even when it is left blank. The proposed
mobile-bound quote totals PHP 1.70 if all other components remain the same.
The shirt price and the issuer's completion costs are separate.

1. Register the input keys through voucher instruction validation, the campaign
   completion mapper and commercial pricing. Reuse the generic handler for
   presentation and server validation.
2. Create an immutable successor to the effective payout price list. Add the
   three input items and their component economics and allocations. Confirm
   the approved unit prices, who pays the fee, the billing mode, and the
   associated offering, waterfall and pricing approval state before activation.
   Preserve payout’s internal Pay Code product allocation. For environments
   using an external allocation, obtain an approved recipient designation
   scoped to all three new items.
   The operator needs the `commercial.campaign_shirts.commission_pricing`
   capability. Run `x-change:commercial:commission-campaign-shirt-pricing`
   with the designated operator and authorization reference. For an external
   allocation, also pass the approved designation reference. The command rolls back if either quote or its allocation fails.
3. Preview the effective offering and pricing configuration with the campaign
   option off. Current quote construction filters out absent ordinary input
   keys. Require the campaign readiness check to block enabling a field unless
   the quote includes its approved line. Treat an intentionally free field as
   an explicit zero tariff and verify that its line is retained.
4. Run a read-only issuance quote in payout against the commissioned offering
   using the exact completion instructions. Verify the quantity, currency,
   catalog version, payer, named tariff lines and total, including the
   mobile-bound and OTP fallback variants. Verify the current Name-only path
   separately. Confirm the issuer can cover the resulting cost through the
   normal issuance checks.
5. Set `XCHANGE_CAMPAIGN_SHIRT_CLAIM_ENABLED=true` only after the quote gate
   and fixture lifecycle pass. For
   payout acceptance, use a controlled test campaign and inspect two paid
   rows from two equal payments on one QR. Verify distinct claims, answers
   and SMS references with automatic reconciliation.

## Required tests

- Compare the current Name-only issuance quote with the shirt claim quote.
  Assert the precise tariff lines and amounts in minor units, the full total
  and fee treatment. Cover missing or deprecated tariff items, approved zero
  pricing if used, and quote handling when Remarks is blank.
- A missing or mismatched quote line blocks campaign activation before any
  customer can use the QR for this form. The test should use the same
  instruction builder as live completion issuance.
- Exercise invalid choices, editable default color and size, repeat submission, existing name-only claims,
  two claims from the same payer mobile, and the same paid-row association
  after provider evidence is replayed.
