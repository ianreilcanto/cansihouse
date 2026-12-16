# Restaurant ordering API contract

## Status

The staff authentication (web sessions and Android bearer tokens), self-service attendance, core restaurant
master-data and QR customer menu access endpoints below are implemented.
Customer order submission, order, station, discount and cash endpoints are
implemented behind `ORDERING_ENABLED`, which defaults to false. Other module
endpoints remain proposals, not working routes. Laravel also exposes a public
API overview at `/` and a `GET /up` health check; `/up` does not verify
database connectivity.

The API is intended to use JSON and MySQL, with paths under `/api/v1`.
Business rules marked **TBD** require owner approval. Do not treat examples
or role descriptions as an implementation or as production authorization.

## Common conventions

- Web staff authentication uses Laravel Sanctum's first-party session cookies.
  Android staff authentication uses a short-lived Sanctum personal access token.
  Staff endpoints require an authenticated user and a backend policy or
  permission check; the role names below are shorthand, not a substitute for
  policies.
  Admin/manager access to operational stations also requires permission.
- Attendance-restricted roles must be timed in for operational mutations unless
  the user also has the admin role. This exemption does not grant permissions.
- Customer endpoints do not require a staff account. A QR exchange issues a
  table- and dining-session-scoped, HTTP-only customer cookie. Scanning opens
  an available table automatically, or joins its existing unpaid session.
  Anyone with the QR, including a photo, can view and add to the shared order.
  Waiters verify each submitted batch before preparation. Access is revoked when an authorized
  staff member ends the dining session or the QR is replaced. There is no
  fixed server-side expiry; the browser cookie has a one-year maximum and can
  be discarded earlier. If lost, the customer must scan again.
  Cash settlement revokes access and blocks new joins after payment.
- Send QR tokens in a request body rather than in API URLs. Treat QR tokens
  and customer session credentials as secrets and exclude them from logs.
  The QR landing URL and token handling must also be designed to avoid
  leakage through browser history, referrers and analytics.
- List endpoints support pagination and return `data` plus `meta` and `links`.
  Supported filters are specified per module. Timestamps are ISO 8601 UTC;
  display and date filters use the configured restaurant timezone.
- Successful single-resource responses use `{ "data": { ... } }`. Errors use
  `{ "message": "...", "errors": { "field": ["..."] } }` where field errors
  apply. Use `401` for missing/invalid authentication, `403` for forbidden
  actions, `404` for missing or inaccessible resources, `409` for conflicts
  and stale state, and `422` for invalid input. Successful creation returns
  `201`; deletion or revocation may return `204`.
- Monetary values in JSON are decimal strings, with the restaurant currency
  supplied separately. The backend calculates prices, modifiers, taxes,
  service charges and totals; clients cannot authorize or set those values.
- Order creation and payment recording require an `Idempotency-Key` header.
  Scope keys to the caller and operation, persist their outcomes, return the
  original result for the same key and payload, and reject reuse with a
  different payload. Ticket dispatches have separate durable uniqueness
  constraints.
- State-changing endpoints validate transitions and permissions server-side,
  record the actor and timestamp, and use transactions and concurrency
  protection. Invalid transitions are rejected rather than silently accepted.
- IDs below identify resources, not authorization. All object access must be
  checked against the authenticated staff user or customer session.

## Authentication and current user

| Method | Path | Access | Purpose |
|---|---|---|---|
| POST | `/auth/login` | First-party session | Authenticate staff by username and establish a session. |
| POST | `/auth/logout` | Staff | Invalidate the current session. |
| GET | `/auth/me` | Staff | Return current user and effective permissions. |
| POST | `/auth/mobile-login` | Public, throttled | Issue a 30-day Android token to active server/cashier staff. |
| GET | `/auth/mobile-me` | Android bearer token | Return the token holder and effective permissions. |
| POST | `/auth/mobile-logout` | Android bearer token | Revoke the current Android token. |

These paths are prefixed with `/api/v1`. The web session flow first obtains a CSRF cookie from
`GET /sanctum/csrf-cookie`. For subsequent state-changing requests, send
the URL-decoded `XSRF-TOKEN` cookie as the `X-XSRF-TOKEN` header, and
include cookies. First-party API requests must have an `Origin` or `Referer`
matching `SANCTUM_STATEFUL_DOMAINS`. Login accepts JSON
`{ "username": "...", "password": "..." }`. `GET /auth/me` returns the
user's `id`, `name`, `username`, `email`, `roles` and `permissions` in
`data`. Login is limited per username/IP and per IP; excessive attempts
return `429`.

The Android login accepts the same username/password credentials and throttling
as web login, but does not create a browser session. It issues a Sanctum token
with the `staff-mobile` ability and a 30-day expiry only to active users with
the `server` or `cashier` role. The app sends `Authorization: Bearer <token>`;
`mobile-me` verifies that token, and `mobile-logout` deletes it. Tokens carry
the current staff session version and are rejected after deactivation or
administrator password reset increments that version. Store the plain token
only in Android secure storage; it is returned once at login. Staff operation
routes accept either this bearer token or the existing first-party browser
session. Customer routes remain session-scoped and do not accept staff tokens.

Only administrators can reset staff passwords; there is no self-service
password-change endpoint. Disabled or soft-deleted accounts cannot sign in or
retain API access. Passwords must never be exposed or logged. Web staff
authentication remains session-based; Android bearer tokens are limited to
the mobile staff flow described above. The initial `menu.categories.manage`, `menu.items.manage`,
`tables.manage` and `users.manage` permissions are granted to admin and manager when first seeded;
`customer.sessions.approve` is granted to admin, manager and server.
New installations also seed operational permissions for managers, servers,
cashiers and their respective preparation stations; those routes are disabled
by default. Re-running the seeder does not restore revoked grants.

Local development uses the Vite proxy described in the README. On Namecheap,
the production frontend calls the HTTPS API subdomain directly. Configure exact
CORS origins, credential support, the shared `.cansihouse.com` cookie domain
and `SANCTUM_STATEFUL_DOMAINS` for the deployment before enabling it.
Never accept a client-supplied role as evidence of authorization.
For QR links, `VITE_CUSTOMER_ORIGIN` can specify a phone-accessible frontend
origin independently of the administrator's browser address. Its exact host
and port must be included in `SANCTUM_STATEFUL_DOMAINS`; use HTTPS outside
trusted local testing. Existing printed QR codes retain their original address.

## Customer table session and menu

| Method | Path | Access | Purpose |
|---|---|---|---|
| POST | `/customer/table-sessions` | Public | Exchange an active QR token for a table-scoped session and table details. |
| GET | `/customer/table-session` | Customer session | Retrieve the current assigned table. |
| GET | `/customer/menu/categories` | Customer session | List active, visible categories and their hierarchy in display order. |
| GET | `/customer/menu/items` | Customer session | List visible items; filter by category and availability. |
| GET | `/customer/menu/items/{item}` | Customer session | Show item details, price, modifiers and availability. |

Implemented: `POST /customer/table-sessions`, `GET /customer/table-session`,
and `GET /customer/menu` (the latter
returns categories, items and modifiers together). The other menu paths above
remain proposals. Staff with `customer.sessions.approve` use
`GET /staff/customer-access/tables`, `POST /staff/customer-access/tables/{table}/open`,
and `POST /staff/customer-access/tables/{table}/end`. Mutations
enforce attendance for restricted roles. Admins/managers with `tables.manage`
issue a code with `POST /admin/tables/{table}/qr-codes`; its token is returned
only once, and issuing a new code revokes old codes and their access.
Scans automatically open available tables when no session or unfinished order
exists. Successful cash payment ends the session and revokes its customer access;
the next party starts a new session. Sessions may also be closed manually if
there is no unfinished order. The former table confirmation
and customer access decision endpoints are removed.

The QR's token is in the `/order#qr=...` URL fragment, not sent to the server
as a URL. The frontend removes the fragment before requests and exchanges the
token in a POST body. Use an HTTPS origin reachable from customer phones,
never localhost. Customers may submit their cart when ordering is enabled.

Menu responses exclude hidden/inactive categories and their items, respect
configured schedules, and omit empty categories unless configured otherwise.
Availability, modifier choices and price must be revalidated when ordering.
The QR determines the table; changing to another table is not supported.

## Customer orders

| Method | Path | Access | Purpose |
|---|---|---|---|
| POST | `/customer/orders` | Customer session | Place an order for the session's table, awaiting waiter verification. |
| GET | `/customer/order` | Customer session | Retrieve the shared order for the current dining session, or `data: null`. |

With the feature disabled, these order endpoints return `503 ordering_unavailable`
for a valid session. `GET /customer/orders/{order}` is not implemented.

Order request (with `Idempotency-Key`):

```json
{
  "items": [
    {
      "menu_item_id": 42,
      "quantity": 2,
      "revision": "item-revision-from-menu",
      "modifier_option_ids": [7, 9],
      "notes": "No onions"
    }
  ],
  "notes": "Please serve together"
}
```

The server resolves the table from the session, snapshots item and modifier
names and prices, and calculates totals in a transaction. The per-item revision
detects menu changes and is not a client-provided price.
Return a conflict requiring cart review if relevant menu prices or
availability changed. New order references use a readable sequence such as
`ORD-000001`; existing order references remain unchanged. The response includes the order reference, item
batch ID and status. The shared-order response includes item and modifier
snapshots and statuses without exposing other customers' identities.
See [order-lifecycle.md](order-lifecycle.md).

## Waiter/server orders and service

These endpoints require `orders.manage` and the ordering
feature flag. Mutations also require active attendance for managers and
servers unless the user has the admin role. The phone-optimized screen is
`/server`; it works on desktop too.

| Method | Path | Purpose |
|---|---|---|
| GET | `/staff/orders` | List active shared orders, batches, items and modifiers. |
| GET | `/staff/menu` | List available menu items and revision hashes for additions. |
| POST | `/staff/dining-sessions/{dining}/orders` | Submit a waiter-entered first order or addition, awaiting verification. |
| POST | `/staff/orders/{order}/batches` | Add menu items as a new batch, using the same body and idempotency header as customer submission. |
| PATCH | `/staff/orders/{order}/items/{item}` | Set `quantity`, `notes` and the current order `version` before verification. |
| POST | `/staff/batches/{batch}/verify` | Verify and route the batch to item-assigned stations. An optional `version` rejects stale views. |
| POST | `/staff/orders/{order}/serve` | Serve eligible items; record actor and timestamp. |
| POST | `/staff/orders/{order}/bill-out` | Send an eligible order to the cashier queue. |

Verification creates tickets only for the items destined for each station.
Staff may change quantity and notes only while the batch is awaiting
verification; prices are recalculated from saved snapshots, and edits are
audited. Station is assigned from the menu and cannot be changed in these
requests. New additions form a separate batch, even if earlier items are
already verified. Existing verified items cannot be edited. Partial serving
is supported, and bill-out requires every non-cancelled item to be served. Combining orders
into bills remains **TBD**.

Waiter-entered orders use the customer order body and `Idempotency-Key`. They
may create the first shared order on an open, unpaid dining session; the
waiter must verify the batch before station tickets are created. Retry an
uncertain submission with the same key, payload and dining-session ID.

## Cashier order entry

These endpoints require `cashier.orders.manage` and the ordering feature flag;
submission also requires active attendance for restricted roles, except admins.

| Method | Path | Purpose |
|---|---|---|
| GET | `/cashier/order-tables` | List active, open, unpaid table sessions that can accept orders. |
| GET | `/cashier/order-menu` | List the menu with revision hashes. |
| POST | `/cashier/dining-sessions/{dining}/orders` | Submit and immediately verify and route the cashier's own batch. |

Submission uses the customer order body and `Idempotency-Key`. It can create
the first shared order or add a new batch to an existing one; it cannot add
to an order after bill-out. Pricing and menu revisions are
checked server-side. Creation, verification, station tickets and queued print
jobs commit together. Customer and other staff batches remain unchanged.
Retry an uncertain result with the same key, payload and dining-session ID;
completed replays remain available after the session is paid or closed.
Waiters or managers still serve items and request bill-out.

### Opening a table for staff order entry

| Method | Path | Purpose |
|---|---|---|
| GET | `/staff-ordering/tables` | List available tables and eligible open, unpaid sessions. |
| POST | `/staff-ordering/tables/{table}/open` | Open an available table for a party. |

These endpoints require either `orders.manage` or `cashier.orders.manage`
and the ordering feature flag. Opening requires active attendance for
restricted roles, except admins, and applies the existing table-opening checks: the table
must be active and available, have an active QR, and have no open session or
unfinished order. The customer need not scan the QR. An open session remains
available for a customer to join by QR. If opening returns an uncertain result,
refresh and check the table before trying again.

## Preparation progress and item cancellation

| Method | Path | Purpose |
|---|---|---|
| GET | `/order-progress` | List active orders, item states and station destinations for staff with `orders.manage`, `cashier.orders.manage` or `payments.process`. |
| POST | `/order-progress/orders/{order}/items/{item}/ready` | Mark a preparing line ready. |
| POST | `/order-progress/orders/{order}/items/{item}/served` | Mark a ready line served. |
| POST | `/cashier/orders/{order}/items/{item}/cancel` | Cancel a whole new or preparing line before bill-out; requires the cashier role and `payments.process`, plus attendance for restricted non-admins. |

Progress returns `data` and the restaurant `timezone`; timestamps are UTC ISO
8601, and each order includes its current `version` and `assigned_waiter`
(nullable). The assignment is the first server-role user to explicitly verify
a batch; cashier automatic verification does not assign a waiter. Existing
orders are not backfilled. The new assignment migration must be applied
before the updated progress or verification code is used. Review and back up
the target database first; rollback drops all new assignment records.

Ready and served actions require `orders.manage`, or the cashier role plus
`cashier.orders.manage` or `payments.process`, as well as active attendance
for restricted roles. They operate on whole item lines, reuse station and
serving transitions, and record actor and timestamp in existing histories.
An older `new` line must be started by its station first. Repeated, cancelled,
or otherwise invalid transitions return `409`. Cancelled orders remain
visible until their dining session is reset. The waiter and cashier
views poll approximately every 10 seconds. Cancellation accepts
`{"version": 1, "reason": "Customer request"}`. Stale versions, repeated
requests and ineligible states return `409`; a nonblank reason is required.
Cancellation preserves snapshots and audit history, reduces the server-side
total and excludes the line from bills and paid receipts. Cancelling the last
active line cancels the order, but staff must still reset the dining session.

## Preparation stations

`{station}` is one of `kitchen`, `bar` or `grilling`. A station user may only
access their authorized station and its items. The response must not expose
items from other stations.

| Method | Path | Purpose |
|---|---|---|
| GET | `/stations/{station}/tickets` | List the station's active tickets and items. |
| POST | `/stations/{station}/tickets/{ticket}/items/{item}/start` | Start preparing one ticket item. |
| POST | `/stations/{station}/tickets/{ticket}/items/{item}/ready` | Mark one preparing ticket item ready. |
| POST | `/stations/{station}/tickets/{ticket}/start` | Transition eligible new work to preparing. |
| POST | `/stations/{station}/tickets/{ticket}/ready` | Transition eligible preparing work to ready. |

Newly verified ticket items start in `preparing`; `start` remains available
for older items still in `new`. The queue also returns cancelled lines while
their dining session remains open, so station staff can see cancellations.
The item ID is the station ticket item ID returned by the queue, not the
order item ID. Each item advances independently; a waiter may serve ready
items while others are still being prepared. Ticket-level actions remain
available for tickets whose items are all in the required state. Station
mutations enforce attendance for users with restricted roles. Repeated or
concurrent actions do not duplicate transition history or printing.
The target architecture queues one station document in the cloud after waiter
verification. A local print agent/Android bridge claims and submits it to the
paired Bluetooth printer. The cloud dispatch state becomes `submitted`
immediately before the agent's irreversible printer handoff. A known write
failure becomes `failed`; the server and agent do not automatically retry it.

## Bill-out and payments

Cashier endpoints require `payments.process`; manager review requires
`discounts.approve`. Mutations require attendance for restricted roles.

| Method | Path | Purpose |
|---|---|---|
| GET | `/cashier/bills` | List pending bills, order snapshots and discount requests. |
| GET | `/cashier/bills/{bill}/payment-status` | Check completed payment, change and receipt number. |
| GET | `/cashier/transactions` | List completed payments, newest first; optional `before_id`, `from`, `to`, `search` and `cashier` filter the results. |
| GET | `/cashier/transactions/{payment}` | Show a completed payment and its recorded receipt snapshot, if present. |
| POST | `/cashier/bills/{bill}/discount-requests` | Request a fixed or percentage discount with a reason. |
| POST | `/cashier/bills/{bill}/cash` | Record one full cash payment. |
| GET | `/manager/discount-requests` | List pending requests for review. |
| POST | `/manager/discount-requests/{discount}/decision` | Approve or reject as a different authorized reviewer; restricted non-admins must be timed in. |

Pending bills include the snapshotted `zone_name`, `zone_percentage_rate`, and
`zone_charge`. For bills issued before zone names were snapshotted,
`zone_name` is null; each linked order includes `current_zone_name`, which
may differ from the zone at bill-out.

Cash payment request example (with `Idempotency-Key`):

```json
{ "amount_tendered": "500.00", "version": 1 }
```

The version is the reviewed bill version; a stale version is rejected. Retry
an uncertain payment with the same key and payload, or check payment status
before clearing it. The server determines the amount due and change and records the cashier and
timestamp. An order is completed only after a successful recorded payment;
pending or failed payments do not complete it or produce a paid receipt.
Only cash is enabled; GCash, split payments, refunds and voids are not
implemented. Prices include tax with no added service charge. One fixed or
percentage discount may be requested; a different manager must approve it.
Pending requests are cancelled if payment completes first. Successful payment
ends the dining session and revokes its customer access, creates a receipt and
queues its print dispatch in the same transaction. A local print agent receives
the receipt dispatch after payment commit. The server and agent do not
automatically retry an attempted receipt.
Transaction pages contain up to 20 payments and return `next_before_id` when
more exist. `from` and `to` must be supplied together as inclusive
`YYYY-MM-DD` dates in the configured restaurant timezone. `search` matches
part of a bill or receipt number; `cashier` matches part of a cashier name.
Filters apply before pagination; omit them to list all completed payments.
They require `payments.process`, but do not require attendance
for read-only access. The cashier transaction view labels payment times in
UTC. A waiter or manager initiates bill-out; the cashier
reviews the resulting bill and records payment.

## Attendance

Only authorized users can access other employees' records, corrections or
exports. Attendance must not be used for payroll without a separate approved
requirement. The owner-confirmed clock-in rules and proposed permissions are
documented in [roles-and-attendance.md](roles-and-attendance.md).

| Method | Path | Access | Purpose |
|---|---|---|---|
| POST | `/attendance/time-in` | Authorized employee | Record the current user's time-in event. |
| POST | `/attendance/time-out` | Authorized employee | Record the current user's time-out event. |
| GET | `/attendance/me` | Authorized employee | View the current user's own records. |
| GET | `/admin/attendance/summary` | Attendance manager | Daily counts and active sessions. |
| GET | `/admin/attendance/sessions` | Attendance manager | Filter by date/range, employee, role and status. |
| GET | `/admin/attendance/sessions/{session}` | Attendance manager | Original punches, actors and corrections. |
| POST | `/admin/attendance/sessions/{session}/corrections` | Correction permission | Add an audited correction with a mandatory reason. |
| GET | `/admin/attendance/exports` | Export permission | Export filtered records as CSV. |

Duration is calculated from recorded timestamps; active elapsed time is not a
completed shift. Late/missing classifications require configured policies.
Correction payloads and shift-policy details are **TBD**.

The three self-service endpoints are implemented for authenticated active
staff. Time In returns `201`, Time Out returns `200`, and duplicate or
inconsistent punches return `409`. History is paginated and includes
`work_date`, UTC `time_in`/`time_out`, `status`, completed `duration_seconds`
or active `elapsed_seconds`. Existing corrections cause a `409` until an
effective-correction policy is implemented. `GET /admin/attendance/sessions`
is implemented as a read-only, paginated monitoring report; the other
attendance administration endpoints remain proposals.

## Administration: menu

All routes in this section require the appropriate menu-management permission.
Archive operations preserve historical order snapshots. Restrict destructive
deletion when dependent records exist.

| Method | Path | Purpose |
|---|---|---|
| GET, POST | `/admin/menu/categories` | List/filter or create categories. |
| GET, PATCH | `/admin/menu/categories/{category}` | Read or update category and display settings. |
| POST | `/admin/menu/categories/{category}/archive` | Archive a category without deleting history. |
| PUT, DELETE | `/admin/menu/categories/{category}/image` | Upload/replace or remove its image. |
| GET, POST | `/admin/menu/items` | List/filter or create items. |
| GET, PATCH | `/admin/menu/items/{item}` | Read or update item, price, destination and availability. |
| POST | `/admin/menu/items/{item}/archive` | Archive an item. |
| PUT, DELETE | `/admin/menu/items/{item}/image` | Upload/replace or remove its image. |
| GET | `/admin/menu/items/{item}/price-history` | View recorded price changes. |
| POST | `/admin/menu/items/bulk-update` | Apply an authorized bulk active/availability change. |
| GET, POST | `/admin/menu/modifier-groups` | List or create modifier groups and their options. |
| GET, PATCH | `/admin/menu/modifier-groups/{group}` | Read or update selections, options and prices. |
| POST | `/admin/menu/modifier-groups/{group}/archive` | Archive a modifier group. |
| PUT | `/admin/menu/categories/{category}/modifier-groups` | Replace category modifier-group assignments. |
| PUT | `/admin/menu/items/{item}/modifier-groups` | Replace item modifier-group assignments. |
| GET, PUT | `/admin/menu/categories/{category}/schedule` | Read or replace category serving rules. |
| GET, PUT | `/admin/menu/items/{item}/schedule` | Read or replace item serving rules. |
| GET | `/admin/menu/preview` | Preview the customer-visible menu. |

The category list, create, read, update and archive endpoints require
`menu.categories.manage`. Other menu endpoints listed above, except image
uploads, require `menu.items.manage` and are implemented. Modifier-group
assignments also support GET. Items support `search`, `category_id`,
`is_active` and `is_available` filters; category filters are `search`,
`status` (`active`, `inactive`, or `archived`) and `per_page` (1–100).
Replacing an options array archives omitted options; omit `options` to leave
them unchanged. Send money as decimal strings. The menu preview is an
administrative preview, not a customer menu endpoint.

Category updates validate unique slugs and reject circular parent relationships.
Use `sort_order` updates for ordering. Item and category changes must be
audited. Schedules use the restaurant timezone. Each category in the parent chain and
the item must satisfy its own schedule; any matching window for one owner is
sufficient, and an owner with no windows is unrestricted. Windows include the
start and exclude the end. Overnight windows belong to the day they start,
including for date-range checks. If an unsatisfied schedule has any `hidden`
rule, its items are hidden; otherwise they are unavailable. The admin preview,
customer menu and order submission enforce these rules.
The owner chose to start with an empty menu; sample data is not approved for
import.

## Administration: tables, QR, users and settings

Each route requires its corresponding administration permission.

| Method | Path | Purpose |
|---|---|---|
| GET, POST | `/admin/tables` | List/filter or create dining tables. |
| GET, PATCH | `/admin/tables/{table}` | View or update table, capacity, zone and status. |
| GET, POST | `/admin/table-zones` | List or create zones. |
| PATCH | `/admin/table-zones/{zone}` | Update a zone. |
| GET | `/admin/tables/{table}/qr-codes` | List QR metadata without revealing existing tokens. |
| POST | `/admin/tables/{table}/qr-codes` | Issue an unguessable QR token; return it only on creation. |
| POST | `/admin/qr-codes/{qr}/revoke` | Revoke a QR token. |
| GET, POST | `/admin/staff` | List/filter or create staff; implemented. |
| GET, PUT | `/admin/staff/{user}` | View or update a staff account; implemented. |
| POST | `/admin/staff/{user}/password` | Administrator resets a staff password; implemented. |
| GET | `/admin/staff/roles` | List assignable operational role names; implemented. |
| GET | `/admin/roles` | List roles and permissions. |
| GET, PATCH | `/admin/settings` | Read/update restaurant settings, including currency, timezone and service charge. |
| GET, POST | `/admin/payment-methods` | List or create configured payment methods. |
| PATCH | `/admin/payment-methods/{method}` | Update a payment method. |
| GET | `/admin/audit-logs` | Filter and inspect authorized audit history. |

Staff profile creation and editing require `users.manage`; staff listing and
details also allow the admin role so administrators can reset passwords.
The list accepts `search` (name,
username, email or employee identifier), `role`, `is_active`, `page` and
`per_page` (1–100). Responses are not cacheable and include roles and an
`editable` flag. Create and update require `name`, `username`, `email`,
`is_active` and at least one `roles` entry; `employee_identifier` is optional.
Creation also requires `password` and `password_confirmation`, with the password
rules above. Updates cannot change passwords. Only `manager`, `server` (Waiter / Server),
`kitchen`, `bar`, `grilling` and `cashier` are assignable; assigning manager
delegates that role's permissions, including `users.manage`. The actor cannot
edit their own account, or an account with admin or other non-assignable roles.
Deactivation returns `409` if the staff member is clocked in, and invalidates
existing sessions permanently even after reactivation. Creation and changes
are audited with account ID, status and role names only; profile fields and
passwords are excluded. Permission-grant management remains unimplemented.

The password reset endpoint requires the `admin` role, a first-party authenticated
session and the administrator's `current_password`, plus `password` and
`password_confirmation` for the target. For example:

```json
{"current_password":"<administrator password>","password":"<new password>","password_confirmation":"<new password>"}
```

New passwords require at least 12 characters, at most 72 bytes and no null
bytes. The action is limited to five attempts per administrator per minute.
The target may be any non-deleted staff account, including an administrator,
the acting administrator or an inactive account. A reset invalidates all target
sessions on their next request. Resetting one's own password immediately signs
out the current session; the response includes `signed_out: true`. Other
successful resets return `signed_out: false`. The audit records actor and target,
never password values or hashes. No email or automatic password delivery is
provided; communicate the new password securely.

Table and zone list/create/update and table detail are implemented with
`tables.manage`; table lists support `search`, `zone_id`, `is_active` and
`per_page`. New tables start `available`. Operational table status is read-only
until the table-state/reset workflow is implemented. QR revocation and settings
endpoints remain proposals except QR issuance, which replaces active codes,
and the audit log described below.

## Administration: printers and dispatches

Printer configuration and diagnostics are limited to authorized
administrators/managers. Existing printer connection secrets are not returned;
setting secrets is not implemented. The target architecture uses a local print
agent/Android bridge. The existing direct Windows COM-port adapter is a
local-only prototype and is not the recommended cloud architecture. Agent
registration, polling, diagnostics and manual retry remain **TBD**.

| Method | Path | Purpose |
|---|---|---|
| GET | `/admin/printers` | List configured Kitchen, Bar, Grilling Area and Cashier printers and status. |
| PUT | `/admin/printers/{station}` | Configure a station printer; `{station}` also permits `cashier`. |
| POST | `/admin/printers/{station}/test` | Submit an authorized diagnostic test document to the saved station printer. |
| GET | `/admin/print-dispatches` | Filter dispatch status and failures for manager attention. |
| GET | `/admin/print-dispatches/{dispatch}` | View audit details and failure information. |
| POST | `/print-dispatches/{dispatch}/retry` | Authorized, confirmed manual retry for a failed or uncertain attempt. |

`GET /admin/printers` and `PUT /admin/printers/{station}` are implemented
with `printers.manage`. PUT accepts `name`, `connection_type` (`network`,
`usb`, `bluetooth` or `other`), boolean `is_enabled`, and for Bluetooth
`bluetooth_mac`, `com_port`, `protocol` (`esc_pos`) and `paper_width` (`58`).
It creates or updates a station record and audits safe fields. Existing
connection details and encrypted secrets are preserved but never returned.
The target physical transport is a local print agent/Android bridge. The
cloud server queues ESC/POS ticket and receipt documents; the local agent
claims, writes, and reports results. A saved/enabled record does not prove
that the agent or printer is connected. Existing queued dispatches are not
rerouted. Browser Bluetooth, manual retry and other connection types remain
unimplemented. See [printer-architecture.md](printer-architecture.md).

`POST /admin/printers/{station}/test` is implemented with `printers.manage`.
It uses the saved station printer configuration and sends a clearly labeled
ESC/POS diagnostic document. It does not create a ticket, receipt, or print
dispatch. A successful response means the serial write was submitted; it does
not prove that paper physically printed. The result is audited as
`printer.tested`, and `diagnostic_status` becomes `submitted` or `failed`.

Create one durable dispatch per newly created station ticket or paid receipt.
Do not automatically resubmit an attempted print. The owner has approved
authorized manual retries for failed or uncertain outcomes, with a duplicate
warning and audit trail. The proposed endpoint is not implemented and needs
an attempt model, authorization, idempotency and concurrency controls first.
See [printer-architecture.md](printer-architecture.md). An acknowledgement
is not proof of physical printing.

## Reports and updates

The dashboard provides paginated, read-only endpoints below, requiring the
indicated permission. New permissions are initially granted to admin and
manager; the seeder does not restore revoked grants. Results include `data`,
`meta` (`current_page`, `last_page`, `total`) and `range` (`from`, `to`,
`timezone`). Optional `from` and `to` must be supplied together as inclusive
`YYYY-MM-DD` dates; without them the restaurant's current day is used. Date
boundaries and displayed timestamps use the restaurant timezone.

| Method | Implemented path | Permission | Meaning |
|---|---|---|---|
| GET | `/admin/reports/sales` | `reports.view` | Completed payments by payment date, with totals by currency across all matching pages. |
| GET | `/admin/reports/orders` | `reports.view` | Orders by creation date and optional `status`, with status counts. Order totals are not sales. |
| GET | `/admin/attendance/sessions` | `attendance.view` | Sessions by recorded work date; optional `employee` name/username and `status` filters. |
| GET | `/admin/audit-logs` | `audit.view` | Audit events by time; optional exact `action` and `target_type` filters. |

Attendance rows with corrections or inconsistent punches are flagged as
needing attention and do not receive a calculated duration. Corrections,
late/absence rules and payroll are not implemented. Audit results include
actor, target and action plus allowlisted before/after fields for supported
actions; unknown actions return metadata only, and secrets are never returned.
Audit events cover actions that actually record audit logs, not every order or
attendance event.

The following additional report paths remain proposals:

| Method | Path | Access | Purpose |
|---|---|---|---|
| GET | `/reports/sales` | Reporting permission | Sales totals and transactions for a date range. |
| GET | `/reports/orders` | Reporting permission | Order activity for a date range and optional filters. |
| GET | `/reports/attendance` | Attendance reporting permission | Attendance summary with authorized filters. |

Clients may poll the relevant list/detail endpoints until an approved
real-time transport is implemented. Polling interval and broadcast transport
are **TBD**. Responses must reflect persisted server state and never generate
print dispatches as a side effect of reads.

## Outstanding decisions before production

Confirm shared-order access and concurrency, manual staff orders,
combining/splitting bills, GCash integration, service charge and
tax/discount/rounding, table reset, cancellation/refund rules, employee
attendance policies, multi-branch requirements, and printer hardware and
contingency procedure. The initial menu is empty; the supplied menu names and
prices need owner approval before importing them as production data.
