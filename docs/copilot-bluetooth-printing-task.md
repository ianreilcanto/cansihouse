# GitHub Copilot Task: Bluetooth Receipt and Preparation Printing

## Objective

Implement reliable printing for the cashier receipt and preparation tickets in
this POS. The owner has identified the printer as an Xprinter XP-58IIH and says
waiters will access the web app in Chrome on Android and iPhone. The actual
Bluetooth-equipped variant/profile is not yet confirmed. The current
application creates station tickets and cashier receipt dispatch records, but
physical printing is not implemented. Read
`docs/printer-architecture.md`, `docs/api.md`, and
`.github/copilot-instructions.md` before making changes, and keep the code and
those documents consistent.

## Hardware and platform discovery (first step)

Do not assume that every XP-58IIH unit has the optional Bluetooth interface
or uses the same Bluetooth profile. USB or Android POS app support does not
establish compatibility with this browser app on both Android and iPhone.
Before selecting an implementation or adding dependencies:

1. Treat Chrome on Android and iPhone as the owner-confirmed client targets;
   exact OS and browser versions remain to be confirmed. Make the transport
   work across both targets rather than assuming a browser API is universal.
2. Confirm the exact XP-58IIH Bluetooth-equipped variant's transport/profile,
   command language (such as ESC/POS), pairing requirements, and
   vendor-supported connection method from authoritative device
   documentation. Record sources and unresolved compatibility questions in
   the printer architecture doc.
3. Evaluate browser Bluetooth support against those exact requirements. Web
   Bluetooth support is browser/device-specific, generally targets BLE GATT,
   and does not automatically support classic Bluetooth serial/RFCOMM. Do not
   claim compatibility until verified on the intended device and printer.
4. If the printer cannot be reached safely and reliably from the intended
   browser, propose a local print agent or supported print-server bridge that
   connects outbound to the cloud and communicates locally with the printer.
   Do not expose printer ports to the public internet.

## Required behavior

- Preserve the existing station routing: each preparation ticket prints only
  at its configured station (Kitchen, Bar, or Grilling Area); a customer
  receipt prints only at Cashier after payment has been successfully recorded.
- Support separate configured printer destinations for Kitchen, Bar,
  Grilling Area, and Cashier. Do not route multiple stations through a single
  Bluetooth connection unless the selected hardware and architecture actually
  support that topology.
- Format legible 58 mm thermal output: restaurant/order/table identifiers,
  station or receipt heading, quantities, item names, modifiers, notes, totals
  and payment details appropriate to the document. Handle long text, Unicode
  limitations, paper feed, and the manual tear bar (no cutter assumption).
- Add an authorized setup/connection workflow appropriate to the chosen
  platform, including selecting/pairing a printer, assigning it to a station,
  connection state, and a separate diagnostic test print. Never store pairing
  secrets in frontend source, logs, or print payloads.
- Connect durable queued dispatches to a printer adapter. Keep immutable
  document and destination snapshots and persist attempt outcomes. Do not
  silently lose jobs on disconnect or page refresh.
- Make the submission boundary at-most-once for each attempt. Never
  automatically resend a submitted attempt after timeout, disconnect, process
  restart, or uncertain printer response. Mark uncertain outcomes for staff
  review and support only an explicitly authorized, audited manual retry with
  a duplicate-print warning, following `docs/printer-architecture.md`.
- Keep cashier payment completion independent from printer availability;
  retain the receipt and surface print attention if the printer is offline.
- Do not use `window.print()` as a substitute for station routing or claim
  silent browser printing when the browser requires user interaction.
- Protect printer setup, diagnostics, dispatch status, and manual retry with
  existing authorization rules; add narrowly scoped permissions if needed.
- Update the admin UI so it clearly distinguishes a saved printer record from
  a connected, verified printer and an actually submitted/acknowledged job.
- Update API and printer architecture documentation with the implemented
  transport, supported platforms and exact hardware constraints.

## Acceptance criteria

1. A mixed order creates and prints isolated tickets only to the relevant
   preparation stations; no item leaks to another station.
2. A cashier receipt is queued only after a successful payment and contains
   the recorded receipt number, order/table, line items, totals, method,
   tender/change where applicable, cashier, and transaction time.
3. Printer disconnects, permission denial, unsupported hardware, and lost
   acknowledgements are visible and do not cause silent or automatic duplicate
   prints. Queued/unsubmitted work remains recoverable.
4. Authorized manual retry requires an explicit duplicate-risk confirmation
   and reason, creates a separately audited attempt, and does not create a new
   ticket, payment, or receipt.
5. Printer test output is a diagnostic document and cannot be confused with a
   ticket or customer receipt.
6. Automated tests cover station isolation, paid-receipt gating, formatting,
   setup authorization, connection failure, idempotency, uncertain outcomes,
   and manual retry policy. Include a documented manual test on every claimed
   browser/OS/printer combination; do not label unverified combinations as
   supported.
7. Migrations, dependencies, and setup instructions are documented. No
   secrets, public printer ports, or unreviewed vendor-specific assumptions
   are introduced.

## Implementation notes

- Reuse the current ticket/receipt snapshots and dispatch records where
  appropriate; inspect current schema and state transitions before migrating.
- Keep printer I/O behind an adapter/service boundary so browser Bluetooth,
  a local agent, or a supported vendor service can be selected without putting
  transport-specific code in cashier/order workflows.
- Add tests only for the implementation being delivered and follow the
  repository's existing test conventions.
- Finish by summarizing the selected architecture, exact verified hardware
  combinations, files changed, migration/setup steps, and any remaining
  hardware checks. If the exact hardware or deployment is unavailable, deliver
  the safe integration boundary and mark physical compatibility as unverified.
