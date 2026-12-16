# AI Task: React Native Android Cashier and Waiter App

## Objective

Create a separate Android app in React Native for the existing ROS-POS
cashier and waiter/server workflows. This is a native staff client for the
existing Laravel system, not a replacement for the web app or a new POS
backend. Keep the app isolated from `frontend/` and reuse the existing API
and its server-side business rules.

Before implementation, read:

- `README.md`
- `.github/copilot-instructions.md`
- `docs/overview.md`
- `docs/api.md`
- `docs/order-lifecycle.md`
- `docs/roles-and-attendance.md`
- `docs/printer-architecture.md`
- `docs/local-print-agent-architecture.md`

Inspect the live Laravel routes, middleware, resources, and migrations as
well. The API document describes intended contracts and may distinguish
implemented endpoints from proposals. Verify every route used by the app.

## Platform and app boundary

- Build for Android using React Native. Inspect the repository and available
  build tooling first, then choose and document a maintained React Native
  setup that supports the required Android native capabilities. Do not assume
  Expo Go can provide a capability that requires a custom native build.
- Put the mobile app in its own directory (recommended: `mobile/`) with its
  own package manifest, Android project/build configuration, and setup guide.
  Do not move, replace, or destabilize `frontend/` or `backend/`.
- Support the `server` (Waiter / Server) and `cashier` roles, including users
  with both roles. Show only screens/actions permitted by the current user's
  effective permissions. The backend remains authoritative.
- Scope this app to waiter and cashier operations. Do not build customer QR
  ordering, kitchen/bar/grilling station clients, or administration unless a
  necessary dependency is explicitly justified by the existing workflow.
- Use touch-friendly layouts suitable for phones and tablets, clear loading,
  empty, offline, stale-data, validation, and permission-denied states, and
  accessible labels and contrast. Use Asia/Manila for restaurant-facing date
  and time display while respecting timestamps and timezone information
  returned by the API.

## Resolve native authentication before building operational screens

The current staff API uses Laravel Sanctum first-party session cookies and
CSRF protection. The web flow obtains `/sanctum/csrf-cookie`, sends cookies,
and requires an Origin or Referer covered by `SANCTUM_STATEFUL_DOMAINS`.
The documented API does not currently promise a native-app authentication
flow or bearer tokens. A React Native client is not automatically a trusted
first-party browser.

Make native authentication the first technical milestone:

1. Trace the current login, session, CSRF, CORS, cookie, logout, and
   `auth:sanctum` middleware behavior in the backend.
2. Determine a secure, supportable Android authentication design that works
   with the existing authorization and account-disable/session-invalidation
   behavior. Prefer the smallest backend change that fits this project.
3. Do not spoof a browser Origin, disable CSRF/CORS protections, put staff
   passwords in persistent storage, or invent a client-only authentication
   bypass. Do not assume bearer authentication works just because Sanctum is
   installed; confirm token issuance, revocation, expiry, scopes/abilities,
   and middleware behavior in this codebase.
4. If the existing API cannot support a safe native flow, implement the
   narrowly scoped backend support and document its security model, or stop
   at a concrete design proposal if a required policy decision cannot be
   inferred. Keep web login behavior working. Never weaken web or customer
   authentication to make the app connect.
5. Store any issued native credential using Android-backed secure storage,
   never ordinary async preferences or logs. Clear it on logout and handle
   expired/revoked credentials by returning to login. Do not cache passwords.

Document required backend environment, CORS, HTTPS, and deployment changes.
Use HTTPS for non-local deployments. Keep API base URLs configurable per
build/environment and do not commit production endpoints or credentials.

## Existing workflows to implement

### Shared staff behavior

- Login by the supported staff credential flow and fetch `/auth/me` for the
  authenticated user, roles, and effective permissions.
- Support explicit logout and handle `401`, `403`, `409`, `422`, `429`, and
  ordering-disabled (`503`) responses with useful, non-sensitive messages.
- Present attendance state and Time In / Time Out where applicable. Managers,
  servers, and cashiers without the admin role need active attendance for
  operational mutations. Do not treat a locally cached attendance flag as
  authorization; refresh the server state and explain `attendance_required`.
  Clocking out does not log the user out.
- Operational order progress currently uses polling (the web client polls
  every 10 seconds). Use a conservative configurable polling interval, pause
  or reduce polling when backgrounded, avoid overlapping requests, and refresh
  after mutations. Do not claim real-time updates.
- Use the existing API response and money formats. Send decimal amounts as
  strings only where the API requires them; never calculate an authoritative
  bill, price, discount, change, or payment result on the device.
- Persist an idempotency key and the exact request context for an in-flight
  order or payment so an uncertain retry reuses the same key and payload.
  Do not blindly repeat a mutation after timeout. Offer a status/order refresh
  and a safe retry path. Avoid storing sensitive data unnecessarily.

### Waiter / Server

Use the implemented `/staff/*`, `/staff-ordering/*`, and `/order-progress/*`
routes after verifying them against backend routes and `docs/api.md`.

- Show active orders/batches and progress, including table, readable order
  number, assigned waiter, item quantities, modifiers, notes, preparation
  station, and status.
- Support incoming batch review, eligible quantity/note edits before
  verification, batch verification, and station routing as determined by the
  server and menu configuration.
- Support waiter take-order flow: select an eligible table/session, load the
  menu, compose items and modifiers, review server-priced output, then submit
  with idempotency. Waiter-entered batches await verification.
- Show preparation progress and allow serving eligible ready lines. Serving
  applies to the whole eligible line quantity. Do not mark preparing items as
  served or imply that the entire order is complete when only some lines are
  served.
- Allow bill-out only when the server says the order is eligible. Explain
  conflicts and refresh the order before retrying.
- Do not allow item station reassignment through an API that does not support
  it. Preserve notes and modifier snapshots as returned.

### Cashier

Use the implemented `/cashier/*`, `/staff-ordering/*`, and
`/order-progress/*` routes after verifying them against backend routes and
`docs/api.md`.

- Support cashier take-order flow for open, unpaid sessions. Cashier batches
  are verified and routed immediately by the backend. Do not let this imply
  that cashiers can request waiter bill-out.
- Show bills sent by waiters, bill snapshots, line items, charges, approved
  discount state, and the server-calculated amount due.
- Support the currently implemented full cash payment flow only. Clearly
  show amount tendered, server-calculated change, payment result, receipt
  number, and completion status. GCash, split payments, refunds, and voids are
  not currently supported; do not present them as active methods.
- Support completed transactions and saved receipt snapshots using the
  existing transaction endpoints and pagination/filter contract.
- A payment is complete only when the backend confirms successful recording.
  An uncertain payment must use the same idempotency key/payload or first
  check payment status. Never optimistically clear a bill or create a local
  receipt as if it were paid.

## Printing boundary

The current worktree may contain an in-progress browser BLE adapter (for
example, `frontend/src/bluetoothPrinter.js`) and related dispatch changes.
Inspect the actual current files and their status before deciding whether to
reuse or replace any part. Browser Web Bluetooth code is not a React Native
Android transport, and the XP-58IIH's Bluetooth profile and command set remain
unverified in the architecture docs. Printer records and submitted dispatches
do not establish that a printer is connected or paper physically printed. The
documented target is a local print agent/Android bridge; inspect both printer
architecture documents before adding native printer code.

- Do not use `window.print()`, claim silent printing, or send printer ports to
  the public internet.
- Do not make successful payment depend on printer availability.
- Do not duplicate print jobs or automatically retry uncertain dispatches.
- If this task does not implement a verified Android printing path, show only the
  persisted print status/attention that the API actually exposes and state
  that physical printing remains unavailable.
- Keep connection secrets out of logs, API responses, analytics, and source.

## Engineering requirements

- Keep API transport, authentication/session management, domain models,
  screens, and reusable UI components separated. Centralize API base URL,
  request/error handling, credential handling, polling, and idempotency.
- Do not duplicate business logic from Laravel or trust role names supplied
  by local app state. Refresh effective permissions from `/auth/me` and still
  handle server authorization failures.
- Prevent stale concurrent edits: include the current order/bill version when
  required, surface conflicts, and reload server state before the user retries.
- Protect against accidental duplicate taps while retaining the ability to
  safely recover from an uncertain result.
- Keep secrets out of source control, debug output, crash reports, and
  screenshots. Do not log passwords, tokens, cookies, CSRF values, QR tokens,
  or payment details.
- Update this app's setup/build instructions and the relevant API or workflow
  documentation when backend contracts or implementation status change.
- Add only dependencies needed for the selected architecture; document
  significant native modules and Android permissions. Request only runtime
  permissions required by an implemented feature.
- Follow the repository's existing coding conventions where they apply. Do
  not modify unrelated web workflows or seed production/sample data.

## Completion criteria

1. The standalone Android project installs and builds using documented
   commands and the supported toolchain.
2. Native staff authentication is explicitly verified end-to-end, credentials
   are stored safely, and logout/expired/revoked sessions behave correctly.
3. Waiter and cashier screens reflect the implemented endpoints and role
   permissions, including off-duty read access and attendance-gated writes.
4. Order submission and cash payment handle idempotency, conflicts, stale
   state, and uncertain network results without silent duplicate operations.
5. Server responses remain authoritative for menu pricing, order status,
   bill totals, payment, change, and receipt data.
6. The app does not claim unsupported payment or physical-printing behavior.
7. Documentation lists app structure, Android setup, API/auth requirements,
   environment configuration, implemented workflows, and known limitations.
8. Report changed files, build/verification results, any backend changes and
   deployment steps, and unresolved device or policy questions. Clearly label
   physical printer compatibility as unverified unless tested on the exact
   Android device, OS version, and printer/bridge combination.
