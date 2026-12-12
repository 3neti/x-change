# Cockpit Machines compass

- x-api owns reusable device registrations and registry contracts.
- Vendor adapters own protocol field mapping, authentication, callback handling, optional field hints and endpoint descriptions. Jetinno maps its machine identifier to Device ID and supplies product and amount in the signed request.
- x-change owns account authorization, the Cockpit experience, payment execution and saved sale records.
- Hosts own deployment, protocol credentials, approved callback hosts and connection configuration.

Keep vendor field names and product registration out of Cockpit. Preserve one sale per order identity and keep settled payments distinct from dispensing results. A replacement device must pass an unpaid QR check before operators use it for paid testing.
