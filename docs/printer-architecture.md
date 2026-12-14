# Printer integration architecture

## Status and compatibility findings

The application is a React/Vite web app with a Laravel API hosted in the cloud.
Restaurant waiters and cashiers access it through browsers on Android or
Windows devices. The printer is an Xprinter XP-58IIH. The recommended topology
uses a local print agent or Android bridge; the cloud server never connects
directly to the restaurant's Bluetooth printer.

The official [Xprinter XP-58IIH product specification](https://www.xprinter.net/product/596.html)
lists USB and USB+Bluetooth interfaces and gives 57.5 mm paper, 48 mm print
width and 32-column Font A output. The project's initial task named XP-58IIB;
this architecture follows the owner's later identification of XP-58IIH. The
specification does not identify the Bluetooth profile, pairing procedure or
command set for the actual unit, so physical compatibility remains
**unverified**.
The [Web Bluetooth API](https://developer.mozilla.org/en-US/docs/Web/API/Web_Bluetooth_API)
is limited in browser availability and connects to Bluetooth Low Energy GATT
peripherals; it is not a generic Bluetooth Classic serial/RFCOMM interface.
Do not use it as a universal Xprinter connection. Since the confirmed client
targets include both Android and iPhone, do not rely on browser Bluetooth as
the shared printing path.

The code provides an isolated 58 mm ESC/POS document formatter for
preparation tickets, paid receipt snapshots and diagnostic test documents.
The formatter is a serialization boundary only. The target architecture uses
the local agent to submit formatted bytes to the printer.

The admin dashboard can save a printer name, connection-type label and enabled
flag per station. A saved/enabled printer is not a connected or verified device.
Existing queued dispatches are not rerouted when the record changes.

The local agent stores or receives the printer MAC, outgoing Bluetooth SPP port,
`esc_pos` protocol and 58 mm paper width. Waiter confirmation creates one
immutable station ticket dispatch in the cloud. The local agent polls and
claims that dispatch, then writes the formatted ESC/POS bytes to the paired
printer. Mobile and tablet browsers do not need browser Bluetooth permissions.

The owner permits an **authorized manual retry** after a failed or uncertain
print, with an explicit warning that the original may still print. This
supersedes the previous no-reprint requirement. The system must never
automatically resend a submitted attempt.

| Destination | Document |
|---|---|
| Kitchen | Kitchen items on the newly created Kitchen ticket only. |
| Bar | Bar items on the newly created Bar ticket only. |
| Grilling Area | Grilling items on the newly created Grilling ticket only. |
| Cashier | Customer receipt only after a successful recorded payment. |

## Recommended topology

```text
Cloud Hosting Server
    React frontend + Laravel API + database
    | transactional ticket/receipt + durable dispatch/outbox
    | Internet / HTTPS
    v
Restaurant Android / Windows Devices
    Browser running the ROS-POS
    | local printing connection
    v
Local Print Agent / Android Bridge
    Connects to the Bluetooth printer
    v
Xprinter XP-58IIH
```

The browser uses HTTPS to call the cloud API. The local print agent polls the
cloud, claims a dispatch, writes to the paired printer, and reports the result.
The cloud server does not open a local COM port. Browser print dialogs and
browser Bluetooth are not used.

Before enabling printing, confirm the XP-58IIH's actual interface option and
firmware, Bluetooth profile and command set, pairing/driver requirements,
station-to-device assignments, and Android/iPhone OS and Chrome versions. Test
the actual hardware with the deployment's chosen agent and verify paper
output, disconnect handling and duplicate-attempt behavior. Until then, all
physical printing combinations are unverified.

### Formatter boundary

`App\Services\EscPosDocumentFormatter` creates conservative 32-column text
documents using ESC/POS initialization, alignment and emphasis bytes. It
transliterates unsupported Unicode to printable ASCII (with `₱` represented
as `PHP`), wraps long lines, preserves ticket station contents, emits receipt
payment details, and feeds paper without issuing a cutter command. Its
diagnostic output is explicitly marked as a test and not an order or receipt.
This output is unsubmitted data: do not mark a dispatch as submitted or
acknowledged merely because formatting succeeded.

The target local agent receives this formatted output and writes it to the
printer. Formatting success does not prove that paper printed. A saved printer
record is not a connection test; physical output must be verified on the exact
device, printer firmware and Bluetooth pairing.

## Documents and dispatches

1. When staff verify an order, create separate immutable station tickets
   containing only their routed items, modifier snapshots, notes, quantities,
   table reference and order number.
2. In the same database transaction, create one logical `print_dispatches`
   record per ticket. Repeated verification, event delivery or API requests
   must not create another ticket or initial dispatch for the same event.
   After commit, the local agent claims and submits the ticket document.
3. When a payment is successfully recorded, atomically create the receipt
   snapshot and its single logical dispatch. Pending, failed or declined
   payment must never create a paid receipt dispatch.
4. Receipt snapshots include restaurant details, receipt and order/table
   references, items and modifiers, amounts, configured charges and taxes,
   payment method, tender/change or reference when applicable, cashier and
   transaction time.
5. Dispatch work is durable and consumed only after the transaction commits.
   The cloud and agent must deduplicate by immutable attempt ID; browser
   refreshes, queue redelivery and reconnects do not create new attempts.

## Attempts and failure handling

Each logical dispatch has one automatic initial attempt. A separate
`print_attempts` record is proposed for each initial or explicitly authorized
manual attempt. Attempt identifiers and payload snapshots are immutable.
Attempt events are append-only and distinguish:

- `queued`: created, not yet handed to the adapter.
- `claimed`: a worker/agent has a time-limited claim, but no submission has
  been initiated. Lease recovery must fence stale workers.
- `submitted`: the durable state was recorded immediately before the
  irreversible handoff. Do not automatically submit this attempt again.
- `acknowledged`: the adapter or printer acknowledged receipt where supported;
  this is **not proof** that paper printed.
- `failed`: a known error, with the point of failure and sanitized details.
- `uncertain`: delivery or physical outcome cannot be established.

Use an atomic claim and compare-and-set/fencing token. The local agent marks
the dispatch `submitted` immediately before the irreversible printer handoff
and does not automatically resend it. A worker or agent crash after the
submission boundary, a lost acknowledgement, or an expired in-flight attempt
must be marked uncertain, not automatically resent. The proposed attempt
ledger and agent API are not implemented yet.

If a printer is offline, unconfigured or an attempt fails or becomes
uncertain, retain the document, show **Print Failed / Needs Attention** at
the relevant station, and notify authorized managers. An acknowledged print
is not marked physically printed unless the hardware provides reliable proof.
Exactly-once physical printing is not achievable in general: a crash can
leave no copy, and a delayed original can print after a manual retry.

## Manual Print button

- Show a Print/Retry action on the relevant failed or uncertain document
  only to users with an explicit retry permission and the appropriate
  station/document access. Exact role grants are **TBD**.
- Show the document ID, station, previous attempt outcome and a warning:
  **“The previous attempt may already have printed. Retrying can create a
  duplicate physical copy.”** Require explicit confirmation and a reason.
- Do not offer a retry while an attempt is queued or actively in flight, or
  for an acknowledged successful attempt. When a timeout is classified as
  uncertain, the warning must still explain that an old delivery may arrive
  later. Staff should inspect the printer and resolve connectivity first.
- The server checks authorization and eligibility, locks the logical
  dispatch, validates its expected version, and creates a new immutable
  attempt and audit event in one transaction. Use an `Idempotency-Key`;
  repeating the same request returns the same result, not a new attempt.
  Concurrent requests with different keys must not create multiple active
  attempts.
- Route the retry to the currently approved printer for the same station and
  record both the original and actual destination. Retain the same document
  snapshot and identifier; label a retry as a copy where supported. Receipt
  wording and any legal requirements need owner review.
- A retry is a new human-authorized attempt, not a new ticket, bill, payment,
  receipt or logical dispatch. Each attempt remains at-most-once at the
  submission boundary and may itself need attention.

## Data and API changes required

The existing migration creates `printers`, `print_dispatches` and
`print_dispatch_events`, with one dispatch per ticket or receipt. It does
**not** support the proposed manual-attempt lifecycle yet. Before coding,
add a migration for `print_attempts` with:

- Foreign key to the dispatch (`RESTRICT`), attempt sequence, unique attempt
  identifier, kind (`automatic` or `manual`), state, claim/fencing data,
  immutable destination/document snapshots and lifecycle timestamps.
- Nullable requesting user and reason for automatic attempts; a required
  actor, reason and explicit duplicate-warning confirmation for manual
  attempts. Store sanitized failure details and actor/event history.
- Unique `(dispatch_id, attempt_number)`, one automatic attempt per dispatch,
  and at most one active attempt per dispatch. MySQL may enforce conditional
  uniqueness using generated nullable keys plus unique indexes; validate the
  exact state transitions transactionally.
- A unique idempotency record scoped to the caller, retry operation and key;
  reject reuse with different input. Keep the existing unique ticket/receipt
  dispatch keys.

Proposed API: `POST /api/v1/print-dispatches/{dispatch}/retry`, with
`Idempotency-Key`, expected dispatch version, reason and an explicit
duplicate-risk confirmation. Return the new attempt's ID and status; return
`403` for missing permission, `409` for stale state or an in-flight attempt,
and `422` for invalid input. Status, setup, diagnostic and alert endpoints
are described in [api.md](api.md). None is implemented.

## Security and operations

- Give each agent a unique, revocable credential scoped to its restaurant and
  allowed station printers. Pair agents through an authorized setup flow;
  support credential rotation and revocation. No agent or printer secrets
  belong in React, logs or print payloads.
- Use TLS with normal certificate validation. Limit cloud and agent network
  access, authenticate both sides as appropriate to the final transport, and
  do not expose printer ports directly to the public internet.
- Restrict printer settings and test/diagnostic access to authorized
  administrators/managers. Diagnostic test pages are separate from ticket or
  receipt retries and have their own audit events.
- Record attempt ID, document ID, station, configured and actual printer,
  actor, reason, warning confirmation, timestamps, state and sanitized error.
  Limit access to receipt/payment data and define audit/ledger retention.
- Monitor agent connectivity and dispatch backlog. If the cloud or site
  connection is down, preserve durable queued work and show the outage.
  Confirm offline ordering and staff contingency procedures separately.

## Current implementation status

The current repository:

- Creates durable logical print dispatches for station tickets and paid
  receipts.
- Formats 58 mm ESC/POS ticket and receipt documents.
- Stores printer configuration records in the database.
- Has a local-only Windows COM-port adapter prototype.
- Does not yet expose an authenticated local-agent API.
- Does not yet poll, claim, acknowledge, or report dispatch results from a
  separate restaurant device.
- Does not yet support a local Android bridge.

The direct Windows COM-port adapter must not be used as the cloud-hosted
printing architecture. It is retained only as a local prototype. The target
deployment is the cloud API plus a restaurant-local print agent or Android
bridge described above.

## Verification before rollout

- Verify each actual printer model, firmware, network setup, supported
  protocol, paper size, cutter behavior, and whether an on-site agent or
  vendor cloud service is supported.
- Test mixed orders and paid receipts, station isolation, authorization,
  offline printers, duplicate events, browser refresh, worker/agent restarts,
  lost acknowledgements, stale claims and concurrent manual retry requests.
- Test that a failed or uncertain attempt can be manually retried only after
  warning and authorization; ensure no retries occur automatically.
- Test receipt/copy labeling and verify that no failed/pending payment can
  generate a paid receipt. Confirm manager alerts and audit records.
