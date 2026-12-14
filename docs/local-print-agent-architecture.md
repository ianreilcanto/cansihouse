# Local Print Agent Architecture

This document defines the recommended printing architecture for the Cansi
House 3 ROS-POS.

The architecture is:

```text
Cloud Hosting Server
React frontend + Laravel API + database
            |
            | Internet / HTTPS
            v
Restaurant Android / Windows Devices
Browser running the ROS-POS
            |
            | Local printing connection
            v
Local Print Agent / Android Bridge
Connects to the Bluetooth printer
            |
            v
Xprinter XP-58IIH
```

The cloud server does not connect directly to the restaurant printer. The
restaurant device runs a trusted local print agent or Android bridge that
connects to the printer over Bluetooth.

## 1. Why this architecture is required

The waiter and cashier browsers run on restaurant Android or Windows devices.
The POS backend is hosted in the cloud. A cloud server cannot safely or
reliably access a local Bluetooth COM port on the restaurant device.

The browser must not be responsible for direct Bluetooth printing:

- Browser Bluetooth support differs between Android and iPhone.
- Bluetooth Classic SPP is not a universal browser API.
- Browser permissions and device pairing are not dependable for a shared POS.
- A browser page refresh or reconnect must not create a duplicate print.

The local print agent/Android bridge separates the cloud API from the physical
printer transport.

## 2. Components

### Cloud Hosting Server

The cloud server contains:

- React frontend
- Laravel API
- Database
- Ticket and receipt snapshots
- Durable print dispatch records
- Print dispatch status and audit history

The cloud server:

1. Creates an immutable station ticket or receipt.
2. Creates one durable logical print dispatch for the document.
3. Stores the document payload and target station.
4. Makes queued dispatches available to the restaurant's local agent.
5. Records agent acknowledgement, failure, or uncertain outcome.

The cloud server never writes to the restaurant's local COM port.

### Restaurant Android / Windows Devices

The restaurant device:

- Runs the React POS in a browser.
- Uses HTTPS to call the cloud Laravel API.
- Runs or connects to the local print agent/Android bridge.
- Does not need browser Bluetooth permissions.

The browser and local agent may be on the same Android or Windows device, but
they are separate processes. The browser calls the cloud API; the local agent
uses a local or authenticated bridge connection to receive print work.

### Local Print Agent / Android Bridge

The local agent is the only component that communicates with the printer.

It:

- Authenticates to the cloud print-agent API.
- Polls for queued dispatches assigned to its restaurant/station.
- Downloads the immutable document payload.
- Claims one dispatch at a time.
- Writes ESC/POS bytes to the configured Bluetooth printer.
- Reports `submitted`, `failed`, or `uncertain` to the cloud.
- Keeps a local durable attempt ledger.
- Never automatically resends a submitted attempt.

The exact Android bridge or Windows local service implementation depends on
the device and Bluetooth driver. The architecture does not assume that a
browser can directly access Bluetooth Classic SPP.

### Xprinter XP-58IIH

The printer is paired to the restaurant device or local agent using the
confirmed Bluetooth Classic SPP connection.

Confirmed values supplied by the restaurant:

- Printer: Printer001 (Xprinter XP-58IIH)
- Bluetooth MAC: `DC:0D:30:20:40:6A`
- Outgoing Bluetooth SPP port: `COM4`
- Incoming Bluetooth SPP port: `COM3`
- Protocol: ESC/POS
- Paper width: 58 mm

The outgoing SPP port, `COM4`, is the print connection. `COM3` is the incoming
port and must not be used for printing.

## 3. Print flow

### Waiter confirms an order

1. The waiter confirms/routes a batch in the browser.
2. Laravel creates separate Kitchen, Bar, and/or Grilling Area tickets.
3. Laravel creates one logical print dispatch per ticket.
4. The dispatch remains queued in the cloud database.
5. The local print agent polls the cloud API and receives the queued dispatch.
6. The agent claims the dispatch and writes the ESC/POS document to the
   paired printer.
7. The agent reports the result to the cloud.

A mixed order produces separate dispatches and separate station tickets.
Kitchen, Bar, and Grilling Area items do not leak into another station's
ticket.

### Cashier completes payment

1. The cashier records a successful cash payment.
2. Laravel records the payment and creates the paid receipt snapshot.
3. Laravel creates one receipt print dispatch.
4. The local print agent receives and prints the receipt.

Failed, pending, or declined payments do not create a paid receipt dispatch.
Printer availability does not change a successful payment status.

## 4. Durable dispatch and at-most-one submission

The cloud database is the source of truth.

Each logical dispatch has:

- A unique immutable dispatch ID.
- A ticket or receipt owner.
- A station.
- An immutable payload snapshot.
- A printer destination snapshot.
- A state and timestamps.
- Append-only dispatch events.

The local agent must use the immutable dispatch ID as its attempt ID.

The required state sequence is:

```text
queued -> claimed -> submitted
                  -> failed
                  -> uncertain
```

Rules:

- A queued dispatch may be claimed by only one active agent.
- The agent records `submitted` before the irreversible printer handoff.
- A repeated API request for the same dispatch ID must not create a second
  automatic submission.
- Browser refresh, reconnect, application restart, or queue redelivery must
  not print the same dispatch again.
- A known write failure is recorded as `failed`.
- A lost acknowledgement or unknown outcome is recorded as `uncertain`.
- An automatic submission is never retried by the server or agent.
- A separately authorized manual retry requires an explicit duplicate-copy
  warning and audit record.

Exactly-once physical printing cannot be guaranteed. A printer may print
after an acknowledgement is lost, or a write may fail before paper prints.

## 5. Agent authentication and security

The local agent must use a dedicated, revocable credential:

- Agent credential is scoped to one restaurant.
- Agent credential is scoped to its allowed station printers.
- The agent uses HTTPS to the cloud API.
- The cloud validates normal TLS certificates.
- Printer credentials and Bluetooth details remain on the restaurant device.
- The browser never receives or stores the agent credential.
- The cloud never exposes printer secrets in API responses or logs.
- The agent does not expose printer ports to the public internet.

The cloud should support agent registration, credential rotation, revocation,
and status. Agent setup is limited to authorized Admin/Manager users.

## 6. Local agent responsibilities

The local agent should:

1. Authenticate to the cloud.
2. Poll for queued dispatches.
3. Validate the dispatch station and printer assignment.
4. Claim the dispatch with a server-side compare-and-set operation.
5. Format or validate the immutable ESC/POS payload.
6. Write the payload to the paired printer.
7. Report the result to the cloud.
8. Keep a durable local ledger keyed by dispatch ID.
9. Recover safely after restart without resubmitting a submitted dispatch.

For Windows, the local service may use the outgoing Bluetooth SPP COM port.
For Android, the Android bridge uses the confirmed Bluetooth Classic SPP
transport or a vendor-supported native API. Browser Bluetooth is not the
shared transport.

## 7. Printer configuration

Printer configuration belongs to the local agent and/or authorized cloud
printer record:

- Station: Kitchen, Bar, Grilling Area, or Cashier
- Printer name
- Bluetooth MAC
- Outgoing SPP port or Android device address
- Protocol: ESC/POS
- Paper width: 58 mm
- Enabled/disabled state
- Agent ID

The cloud must not assume that a saved printer record is connected or verified.
The local agent must report connection and diagnostic status separately.

## 8. Current implementation status

The existing direct Windows COM-port implementation is a local-only prototype.
It does not match the recommended cloud-hosted architecture because the
cloud/Laravel process tries to open COM4 directly.

The target architecture requires:

- Cloud-side durable dispatch queue
- Authenticated local agent API
- Agent registration and revocation
- Agent polling and claim
- Local durable attempt ledger
- Agent result reporting
- Android bridge or Windows local service
- Manual retry policy and audit

Until these components are implemented, physical printing should remain
disabled or clearly marked as a local prototype. Do not claim that a browser
or cloud server is directly printing to the restaurant Bluetooth printer.

The existing cloud database already creates one logical dispatch per ticket
or paid receipt. The missing pieces are the authenticated agent API and the
restaurant-local transport:

- `POST /agent/register` or an equivalent authorized setup operation
- `GET /agent/dispatches` for assigned queued work
- `POST /agent/dispatches/{dispatch}/claim`
- `POST /agent/dispatches/{dispatch}/result`
- Agent credential rotation and revocation
- Local durable attempt ledger
- Android/Windows transport-specific printer adapter

The exact route names are proposed and must be finalized during implementation.

## 9. Acceptance checks

The architecture is complete when:

1. A mixed waiter order creates separate station dispatches.
2. The cloud queue contains exactly one dispatch per ticket.
3. The local agent receives only its assigned station dispatches.
4. A browser refresh does not create a duplicate dispatch or print.
5. A local agent restart does not automatically resubmit a submitted attempt.
6. A printer failure is visible in the cloud and is not automatically retried.
7. A successful cash payment creates exactly one receipt dispatch.
8. Failed/pending payment does not create a paid receipt dispatch.
9. The agent credential can be revoked.
10. The Android and Windows deployment paths are verified on the exact device,
    OS, Bluetooth profile, printer firmware, and ESC/POS character set.

