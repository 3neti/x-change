# Cockpit Machines

Cockpit lists devices for the signed-in account. Its vocabulary is vendor-neutral: Device ID, Connection, Environment, Enabled, Last payment request, Order reference, and Result. A driver may supply an ID hint and read-only endpoint details. Record request activity after authentication and redact credentials, payloads and callback paths. A device with no recorded request shows “No request received yet”.

1. Add a product-independent device lookup and management contract in x-api. Preserve the existing catalog contract for integrations that use it.
2. Have Jetinno translate signed requests to the shared device and order fields. Resolve the registered device and its approved partner client. Validate merchant, connection, environment, callback host and amount limits before creating a sale with the signed product ID, name and price. Persist the original order and reject changes on retries. Jetinno requires no catalog entries.
3. Add owner-scoped Cockpit actions to list, add, replace and disable machines. A replacement inherits the approved connection and can be tested before disabling the original. Keep prior orders accessible for settlement and dispensing reconciliation.
4. Display the latest request time, reference and safe result. Track rejected authenticated requests as well as successful QR issuance. Never advertise last-request evidence as live online status.
5. Test account isolation, signed-product issuance without a catalog, limits, unknown and disabled devices, callback validation and retry identity. Test replacement and prior-order handling, then verify one unpaid QR from the replacement device.

Release dependency packages before x-change and adopt their exact releases in the host after CI and local verification.
