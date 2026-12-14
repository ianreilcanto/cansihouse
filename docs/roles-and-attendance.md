# Roles, permissions and attendance enforcement

## Status

Self-service Time In, Time Out and attendance history are implemented, as is
the transactional `RequireActiveAttendance` middleware for operational
changes. Customer-access, order, station, discount and cash
mutations use the gate after authentication and authorization. Ordering
remains disabled by default.
Read-only attendance monitoring is implemented; corrections and exports are
not implemented.

The database has seven seeded role names and the `menu.categories.manage`,
`menu.items.manage` and `tables.manage` permissions, initially granted to
`admin` and `manager`. `customer.sessions.approve` is initially granted to
admin, manager and server. The seeder also grants `orders.manage` to manager
and server, `payments.process` and `cashier.orders.manage` to cashier, `discounts.approve` to manager,
and station update permissions to the matching station roles. These
operational routes are disabled by default.
`attendance.view`, `reports.view`, `printers.manage` and `audit.view` are
initially granted to admin and manager.
`users.manage` is also initially granted to admin and manager. Staff management
is available off duty; it supports profile, active status and operational
role assignment, but not permission-grant administration. Only the admin role
may reset any staff password, including its own, after confirming the acting
administrator's password; reset invalidates the target's sessions.
Assigning the manager role delegates its permissions, including `users.manage`.
The acting user's own account and accounts with admin or other non-operational
roles cannot be edited here. Staff must time out before deactivation; existing
sessions are invalidated even if the account is subsequently reactivated.
Seeder reruns do not restore previously revoked permission grants.

## Roles

| Stored role | Responsibilities |
|---|---|
| `admin` | Manage users, permissions, restaurant settings, menu, tables, printers, attendance and reports, according to assigned permissions. |
| `manager` | Manage permitted restaurant settings, menu, attendance and reports; may perform operational work only when separately permitted. |
| `server` | Waiter/server functions: view, verify, route, edit and serve permitted orders, and request bill-out. |
| `kitchen` | View and advance Kitchen preparation work only. |
| `bar` | View and advance Bar preparation work only. |
| `grilling` | View and advance Grilling Area preparation work only. |
| `cashier` | Submit and route own batches for open tables, review bill-out, record authorized payments and view permitted receipts. |

Roles grant only their assigned permissions; a role name alone must not
silently grant unrestricted access. Customer QR access is a separate,
table-scoped customer session, not a staff role. Multiple staff roles are
possible, subject to the attendance rule below.

## Proposed permissions

The following table contains proposed fine-grained permissions, not the
implemented `orders.manage` aggregate gate. `A` = admin, `M` = manager, `E` = server,
`K` = kitchen, `B` = bar, `G` = grilling and `C` = cashier. A dash means no
default grant. Actual access must be checked by backend policy and may be
restricted further by station, record and order state.

| Permission | A | M | E | K | B | G | C | Scope |
|---|---|---|---|---|---|---|---|---|
| `attendance.self` | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | Own time-in, time-out and history only. |
| `attendance.view` | ✓ | ✓ | — | — | — | — | — | Read-only employee work sessions; implemented. |
| `attendance.correct` | ✓ | ✓ | — | — | — | — | — | Corrections with reason and audit trail. |
| `attendance.export` | ✓ | ✓ | — | — | — | — | — | Attendance CSV export. |
| `orders.view` | ✓ | ✓ | ✓ | — | — | — | — | Server-facing order details and queues. |
| `orders.verify` | — | ✓ | ✓ | — | — | — | — | Verify orders and route items. |
| `orders.edit` | — | ✓ | ✓ | — | — | — | — | Edit only where order state and policy permit. |
| `orders.serve` | — | ✓ | ✓ | — | — | — | — | Mark eligible ready items served. |
| `orders.bill_out` | — | ✓ | ✓ | — | — | — | — | Request bill-out when eligible. |
| `station.kitchen.view`, `station.kitchen.update` | — | — | — | ✓ | — | — | — | Kitchen tickets and transitions only. |
| `station.bar.view`, `station.bar.update` | — | — | — | — | ✓ | — | — | Bar tickets and transitions only. |
| `station.grilling.view`, `station.grilling.update` | — | — | — | — | — | ✓ | — | Grilling tickets and transitions only. |
| `bills.view` | ✓ | ✓ | — | — | — | — | ✓ | Review permitted bills and receipts. |
| `payments.process` | — | — | — | — | — | — | ✓ | Record or initiate an approved payment. |
| `cashier.orders.manage` | — | — | — | — | — | — | ✓ | Submit and route own batches on open, unpaid tables; implemented. |
| `menu.categories.manage` | ✓ | ✓ | — | — | — | — | — | Category management; this permission is implemented. |
| `menu.items.manage` | ✓ | ✓ | — | — | — | — | — | Items, pricing, modifiers and schedules; implemented. |
| `tables.manage` | ✓ | ✓ | — | — | — | — | — | Tables, zones and QR issuance/replacement are implemented. |
| `customer.sessions.approve` | ✓ | ✓ | ✓ | — | — | — | — | Open/end dining sessions; the historical permission name is retained. |
| `users.manage` | ✓ | ✓ | — | — | — | — | — | Operational staff accounts and role assignment; implemented. |
| `roles.manage` | ✓ | — | — | — | — | — | — | Role and permission-grant administration; proposed. |
| `settings.manage` | ✓ | ✓ | — | — | — | — | — | Restaurant and payment-method settings. |
| `printers.manage` | ✓ | ✓ | — | — | — | — | — | Printer records; physical setup and diagnostics are not implemented. |
| `reports.view`, `audit.view` | ✓ | ✓ | — | — | — | — | — | Sales/order reports and safe audit records; implemented. |

Proposed grants beyond the implemented permissions require review before
seeding. Permissions should be individually assignable to roles;
administrative users must not be able to grant privileges beyond their own
authorized delegation policy. Changes to roles and grants require audit.
The exact grant policy for unimplemented permissions, including whether
cashiers can edit existing order items, remains subject to approval.

## Owner-confirmed attendance rule

- **Manager, Waiter/Server and Cashier** without the admin role must have an
  active attendance session to perform operational changes. After clock-out,
  those changes are blocked again.
- Authorized read-only operational views remain available while off duty.
- Authorized managers may perform administrative tasks while off duty,
  including attendance corrections. Permission checks still apply.
- Administrators do not need an attendance session for operational changes,
  even if they also hold a restricted role. Kitchen, Bar and Grilling roles
  are exempt only when the user has no restricted role. Exemption does not
  grant any permission.
- Existing administrator attendance sessions are not automatically closed or
  altered; the attendance controls are hidden for administrators.
- Clocking out does not log the user out.

Operational changes include, when implemented, verifying/routing, editing,
serving and bill-out actions, as well as cashier order and payment actions.
A manager without the administrator role performing these actions must be clocked in.
Administrative menu, table, user, settings, printer, report and attendance
administration actions are not treated as operational changes for this rule.
Any new mutating endpoint must be explicitly classified before release;
do not infer the classification solely from its HTTP method.

## Enforcement contract

1. Authenticate the user, confirm the account is active, and authorize the
   operation and target record. A valid attendance session never substitutes
   for a permission.
2. For an attendance-restricted operational change, check the user's own
   effective active attendance session on the server. Never trust a browser
   flag or cached frontend state.
3. If no qualifying session exists, return `403` with a stable
   `attendance_required` error code and a clear message; do not make a partial
   business change. The UI can offer Time In without revealing other staff
   records.
4. Time In, Time Out, viewing one's own attendance, authentication, logout
   and administrator password resets must remain accessible to an otherwise authorized
   off-duty user. Attendance administration remains accessible to authorized
   managers while off duty.
5. Serialize Time In, Time Out and restricted mutations for the same user
   using a consistent database locking order. Recheck attendance inside the
   business transaction so a concurrent clock-out cannot race with an
   operational change. A successful clock-out blocks subsequent changes.
6. Preserve original punch events. Authorized corrections require a reason,
   actor, timestamp and before/after values. Determine the effective active
   state from the agreed correction policy, rather than silently rewriting
   original events.

The implemented gate serializes restricted mutations and punches on the user
row. Future role-assignment changes must lock that same row before changing
role assignments. The gate holds a database transaction through the action
and rolls it back on an error response; actions must not perform irreversible
external I/O inside this transaction. Authorization is still required
separately. Where the database contains any correction for a user's attendance,
the current implementation returns `409` for self-service attendance and
restricted operational changes rather than guessing the corrected state.
Corrections must not be enabled until their effective-state policy and this
limitation are addressed.

Store server-recorded timestamps in UTC and use the restaurant timezone for
display and work-date reporting. Do not infer lateness, absence, overtime or
payroll without separately configured policies.

## Decisions still needed

- Confirm how corrections affect an active session and the work date for an
  overnight session, and how to handle a missed time-out.
- Confirm the proposed permission grants and any role-delegation limits.
- Define the retention, access and export policy for attendance data.

## Acceptance checks for implementation

- Off-duty managers, servers and cashiers cannot perform restricted
  operational changes; authorized read-only views still work.
- Time In enables permitted operational changes; Time Out blocks subsequent
  changes without logging out the user.
- Managers can use authorized administration and attendance-correction
  functions off duty; users cannot view or correct other employees' records
  without the relevant permission.
- Kitchen, Bar and Grilling users remain limited to their own stations and
  are not blocked by the selected attendance requirement.
- Missing, inactive or unauthorized accounts fail regardless of attendance.
- Duplicate punches, corrections and simultaneous clock-out/operational
  requests preserve history and cannot bypass the server-side gate.
