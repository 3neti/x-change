# Machine-Sale QR Contract (Stage 1)

`CreateMachineSale` is the package-owned boundary for commissioned machine
sales. The host supplies the machine order identity and receives a
provider-authoritative QR value; the host does not decode the PNG, reconstruct
an EMV payload, or manufacture a payment URL.

Machine sales are payable collection vouchers: the persisted instruction uses
`cash.amount: 0` and places the amount to collect in `target_amount`. This is
the same zero-principal convention used by the Partner API for payable
vouchers, not a disbursement.

## Result

`MachineSaleQrData` contains the sale reference, Pay Code, payment-attempt
reference, `qrContent`, `qrFormat`, and a replay flag. For Jetinno JL500 the
registered policy requires provider-generated `emv_payload` content of at most
128 characters. The separately commissioned `jetinno-cloud-175` policy permits
175 characters; this does not establish compatibility with a physical device.

The client must carry an explicit commissioned `machine_display_channel` in
its server-controlled mandate. There is no implicit global channel fallback.
The policy is resolved once for a new sale and persisted as an immutable
`machine_display_policy` snapshot. It records the policy identifier and
version, channel, limit, allowed formats, provider-content requirement,
resolved format, provider-generated flag, content hash, and timestamp. The
Native display content remains in the encrypted Payment Attempt instruction
record. When the commissioned cloud policy permits on-demand provider decoding,
the decoded value is transient: the sale stores only its hash. Replays decode
the original QR again and verify that hash.

For NetBank PNGs, the host must explicitly configure the approved decoder via
`X_CHANGE_NETBANK_QR_DECODER` and set `JETINNO_MAX_QR_CONTENT_LENGTH=175` for
the cloud connection. The decoder class is supplied by the installed provider
package. Decoding verifies the amount, currency, destination, and dynamic P2M
type against the frozen attempt; it does not confirm payment or move funds.
Keep the default 128-character limit until the channel is commissioned.

Replays use the stored snapshot and original instruction. A policy change is
prospective and cannot alter an existing sale.

## Safe rejection

Missing, empty, unsupported, non-provider-generated, or over-limit display
content moves the sale to `review_required`. The Pay Code, payment attempt,
provider evidence, policy decision, and safe failure classification remain
linked and discoverable. No machine QR result or authorization outbox record
is returned. A duplicate request returns the same recovery-required failure;
it does not create another financial record or provider instruction.

Operators must use the existing cancellation, refund-review, or recovery
workflow. A rejected sale cannot record a successful dispensing result.

## Authorization delivery compatibility

The existing public delivery contract remains:

```php
deliver(MachineSale $sale): void
```

An additive reference-aware contract is available for an explicitly bound
transport:

```php
deliver(MachineSaleAuthorizationDeliveryData $delivery): void
```

The job selects the reference-aware transport only when the container has an
explicit binding and the resolved object implements the contract. Otherwise it
uses the legacy transport unchanged. Both paths share one durable outbox
record and its stable delivery reference. Retries are therefore at-least-once
until the receiving machine confirms deduplication by that reference or by a
documented stable order identity such as `deviceNo + orderNo`.

## Physical JL500 gate

```text
Jetinno sends getQrCode
→ x-IoT records qrFormat and policy evidence internally
→ x-IoT returns qrCode = qrContent unchanged to Jetinno
→ JL500 renders qrCode
→ supported QR Ph wallet/bank app scans it
→ x-change independently verifies payment
→ one effective PAYSUCCESS is accepted only when Jetinno deduplication is confirmed
→ machine reports dispensing result
```

Stage 2, the capability-gated external Partner API field for machine display
content, is intentionally separate and is not included in this release.
