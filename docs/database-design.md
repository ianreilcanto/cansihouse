# Proposed MySQL database design

## Status and scope

This design supports the [proposed API](api.md) and the project instructions.
Laravel migration files implement the schema foundation; staff authentication
and core master-data management APIs are implemented. Operational APIs,
most authorization and workflow services, and printing remain outstanding. The files
must be applied with `php artisan migrate` before the tables exist.

The initial design assumes one restaurant. Multi-branch support, shared
orders, partial serving, bill splitting, payment integrations and printer
hardware require owner decisions before implementation.

## Conventions

- Use InnoDB and `utf8mb4`. Primary keys are unsigned `BIGINT` (`id`) unless
  otherwise noted; foreign keys use exactly the same type as their targets.
- Store timestamps in UTC using `DATETIME(6)`; convert to the restaurant
  timezone for display, schedules and reports. Date-range queries use
  timezone-aware boundaries converted to UTC.
- Store money as `DECIMAL(12,2)` and percentages as `DECIMAL(7,4)`, not
  floating point. Validate currency, rounding, ranges and all monetary
  calculations on the server. Snapshot the currency and applied charges.
- Tables have `created_at` and `updated_at` unless described as append-only.
  `deleted_at` means soft deletion. Archive referenced catalog and staff
  records rather than hard-delete them.
- `RESTRICT` below means `ON DELETE RESTRICT`; `SET NULL` requires a
  nullable foreign key. Use `ON UPDATE RESTRICT` for identifiers. Preserve
  orders, bills, payments, receipts, histories and attendance records.
- `status` and `station` are validated values, not client authority. The
  supported preparation stations are `kitchen`, `bar` and `grilling`;
  printer configuration additionally supports `cashier`.
- Database checks described below require MySQL 8.0.16 or later; verify the
  deployed server version before migrations. The MySQL-specific checks are
  not installed when running SQLite tests. Service-layer validation and
  authorization remain mandatory even when a database constraint exists.

## Relationship overview

```text
users >--< roles >--< permissions
table_zones 1--* dining_tables 1--* table_qr_codes
dining_tables 1--* customer_table_sessions 1--* orders
menu_categories 1--* menu_items
menu_categories 1--* menu_categories (parent)
menu_items >--< modifier_groups >--* modifier_options
menu_categories >--< modifier_groups
orders 1--* order_items 1--* order_item_modifiers
orders 1--* preparation_tickets 1--* preparation_ticket_items
order_items 1--* preparation_ticket_items
bills >--< orders; bills 1--* payments; bills 1--0..1 receipts
preparation_tickets 1--0..1 print_dispatches
receipts 1--0..1 print_dispatches
users 1--* attendance_sessions 1--* attendance_events / attendance_corrections
```

`1--0..1` describes the database maximum. Application transactions must
create the required print dispatch along with each ticket or paid receipt.

## Access and restaurant settings

| Table | Proposed columns and constraints |
|---|---|
| `users` | Existing Laravel fields; nullable unique username and employee identifier, active flag and optional `deleted_at`. Store password hashes, never passwords. Username authentication remains to be implemented. |
| `roles` | `id`, unique `name`, description. |
| `permissions` | `id`, unique `name`, description. |
| `role_user` | `user_id` → `users.id`, `role_id` → `roles.id`; composite primary key. |
| `permission_role` | `permission_id` → `permissions.id`, `role_id` → `roles.id`; composite primary key. |
| `restaurant_settings` | One configured restaurant row: name, address/contact details, currency code, IANA timezone, service-charge settings and menu display settings. |

Use `RESTRICT` for staff records referenced by history. Assignment rows may
use `CASCADE` when a role, permission or user is legitimately removed, but
authorization and history must not depend on retaining pivot rows. Sanctum
token/session tables, if used, follow the chosen authentication mode.

## Tables and customer access

| Table | Proposed columns and constraints |
|---|---|
| `table_zones` | `id`, unique name, sort order, active flag. |
| `dining_tables` | `id`, `zone_id` → `table_zones.id` (`RESTRICT`), unique table name/number, capacity, active flag, availability state, `deleted_at`. Capacity must be positive. |
| `table_qr_codes` | `id`, `dining_table_id` → `dining_tables.id` (`RESTRICT`), unique token hash, generated/revoked timestamps; optional creator/revoker → `users.id` (`RESTRICT`). |
| `customer_table_sessions` | `id`, `dining_table_id` → `dining_tables.id` and `table_qr_code_id` → `table_qr_codes.id` (`RESTRICT`), unique session credential hash, confirmation, expiry and revocation timestamps. |

The `dining_sessions` table records the table, opening time, nullable opening
actor and whether it was opened by QR, as well as nullable
ending actor/time. Customer sessions link to it with a table-matching composite
foreign key. Legacy confirmation and approval fields are retained for history,
but do not gate the QR ordering workflow.
Generate high-entropy QR and session credentials; store only their hashes.
Anyone holding the QR can join the shared order; waiters verify customer batches before
preparation. Staff may end a dining session, revoking its customer sessions.
Successful cash payment also ends the dining session and revokes its customer
access; the next party opens a separate session. Customer
sessions are access credentials, distinct from the shared dining session.

## Menu catalog

| Table | Proposed columns and constraints |
|---|---|
| `menu_categories` | `id`, nullable `parent_id` → `menu_categories.id` (`RESTRICT`), unique slug, name, description, image path, sort order, active/visible flags, `deleted_at`. |
| `menu_items` | `id`, `category_id` → `menu_categories.id` (`RESTRICT`), optional code, name, description, image path, current price, destination, sort order, featured, active and available flags, `deleted_at`. |
| `menu_item_price_history` | Append-only `id`, `menu_item_id` → `menu_items.id` (`RESTRICT`), old/new price, effective timestamp, actor → `users.id` (`RESTRICT`). |
| `modifier_groups` | `id`, name, minimum and maximum selections, active flag, sort order, `deleted_at`. A minimum above zero indicates required selection. |
| `modifier_options` | `id`, `modifier_group_id` → `modifier_groups.id` (`RESTRICT`), name, price adjustment, active flag, sort order, `deleted_at`. |
| `category_modifier_groups` | `category_id` → `menu_categories.id`, `modifier_group_id` → `modifier_groups.id`; composite primary key; both `RESTRICT`. |
| `item_modifier_groups` | `menu_item_id` → `menu_items.id`, `modifier_group_id` → `modifier_groups.id`; composite primary key; both `RESTRICT`. |
| `menu_availability_rules` | `id`, nullable `category_id` → `menu_categories.id` and nullable `menu_item_id` → `menu_items.id` (both `RESTRICT`), weekday, local start/end times, optional date range, outside-window display mode. Exactly one owner is required. |

Validate `0 <= min_selections <= max_selections`, nonnegative item prices,
valid dates and weekdays, and item/modifier compatibility. Modifier price
adjustments may be signed, but resulting line totals must not be negative.
Prevent category cycles in a transaction using appropriate locking; a foreign
key alone cannot enforce acyclicity. Schedule precedence, overnight windows and
date boundaries for the administrative preview are documented in
[api.md](api.md#administration-menu); customer ordering must enforce the same
rules when implemented. The example pasta
window and all sample prices require owner approval.

## Orders, preparation and history

| Table | Proposed columns and constraints |
|---|---|
| `orders` | `id`, unique order number, `dining_table_id` → `dining_tables.id` (`RESTRICT`), nullable `customer_table_session_id` → `customer_table_sessions.id` (`RESTRICT`), status, currency, subtotal, discount, service charge, tax, total, notes, version, lifecycle timestamps and nullable staff actor references → `users.id` (`RESTRICT`). |
| `order_items` | `id`, `order_id` → `orders.id` (`RESTRICT`), nullable `menu_item_id` → `menu_items.id` (`SET NULL`), snapshots of code, name, description, unit price, destination, quantity, notes and line total; item state. Add unique `(id, order_id)` for composite references. |
| `order_item_modifiers` | `id`, `order_item_id` → `order_items.id` (`RESTRICT`), nullable `modifier_option_id` → `modifier_options.id` (`SET NULL`), group and option name snapshots, unit price-adjustment snapshot. |
| `order_status_histories` | Append-only `id`, `order_id` → `orders.id` (`RESTRICT`), old/new status, nullable actor → `users.id` (`RESTRICT`), timestamp and reason. |
| `order_item_status_histories` | Append-only `id`, `order_item_id` → `order_items.id` (`RESTRICT`), old/new status, nullable actor → `users.id` (`RESTRICT`), timestamp and reason. |
| `order_edit_logs` | Append-only `id`, `order_id` → `orders.id` (`RESTRICT`), actor → `users.id` (`RESTRICT`), timestamp, reason and before/after changes as JSON. |
| `preparation_tickets` | `id`, unique ticket number, `order_id` → `orders.id` (`RESTRICT`), station, state, created/sent timestamps; unique `(id, order_id)` for composite references. |
| `preparation_ticket_items` | `id`, `ticket_id`, `order_item_id`, `order_id`, quantity, immutable item/modifier/notes snapshots, state, served timestamp and nullable served-by actor → `users.id` (`RESTRICT`). |
| `preparation_ticket_item_histories` | Append-only `id`, `ticket_item_id` → `preparation_ticket_items.id` (`RESTRICT`), old/new state, nullable actor → `users.id` (`RESTRICT`), timestamp and reason. |

Use composite foreign keys `(ticket_id, order_id)` →
`preparation_tickets(id, order_id)` and `(order_item_id, order_id)` →
`order_items(id, order_id)` to prevent linking a ticket to another order's
item. Quantities must be positive. The service validates destination, allowed
transitions, ticket quantities and serving eligibility. Persist changes and
history atomically; do not silently rewrite already dispatched ticket
snapshots. An order's overall status must not replace independent station
states.

Lock the order row or compare its `version` on concurrent mutations. Creation,
verification and edits are transactions. If an order references a customer
session, enforce that its table matches the session's authorized table.
The owner selected shared orders and incremental batches; the current schema
needs additional dining-session and submission relationships before those
workflows can be implemented. See [order-lifecycle.md](order-lifecycle.md).

## Bills and payments

| Table | Proposed columns and constraints |
|---|---|
| `bills` | `id`, unique bill number, status, currency, subtotal, discount, service charge, tax, total, version, bill-out/completion timestamps, nullable staff actor references → `users.id` (`RESTRICT`). |
| `bill_orders` | `bill_id` → `bills.id`, `order_id` → `orders.id` (both `RESTRICT`), composite primary key and unique `order_id`. |
| `payment_methods` | `id`, unique code, name, active flag, configuration metadata without gateway secrets. |
| `payments` | `id`, `bill_id` → `bills.id`, `payment_method_id` → `payment_methods.id`, cashier → `users.id` (all `RESTRICT`), status, amount, nullable amount tendered/change/reference, timestamps. |
| `payment_events` | Append-only `id`, `payment_id` → `payments.id` (`RESTRICT`), event/status, provider event reference where relevant, timestamp, sanitized details. |
| `receipts` | `id`, unique receipt number, unique `bill_id` → `bills.id` (`RESTRICT`), immutable receipt content snapshot, issued timestamp. |

The join permits combining orders if approved; the unique `order_id` deliberately
does **not** implement split bills. Splitting would require a separately
approved allocation model and constraint changes. Lock the bill and validate
the due amount during payment; idempotency alone does not prevent different
keys from paying the same bill concurrently. Persist a successful payment,
completion, receipt snapshot and receipt dispatch atomically. Failed or
pending payments never create a paid receipt. Multiple payment records do
not imply approval for split tenders.

## Printing

| Table | Proposed columns and constraints |
|---|---|
| `printers` | `id`, unique station, connection type, non-secret configuration, encrypted secret/reference, enabled flag and diagnostic status. |
| `print_dispatches` | `id`, nullable unique `ticket_id` → `preparation_tickets.id` and nullable unique `receipt_id` → `receipts.id` (both `RESTRICT`), nullable `printer_id` → `printers.id` (`RESTRICT`), immutable station/destination and payload snapshots, state, queued/submitted/acknowledged/failed timestamps and sanitized error. Exactly one of ticket or receipt must be non-null. |
| `print_dispatch_events` | Append-only `id`, `dispatch_id` → `print_dispatches.id` (`RESTRICT`), state/event, timestamp, sanitized detail. |

Each ticket or receipt gets one dispatch record in the creating transaction.
Separate nullable unique keys plus the exactly-one-owner check prevent a
second dispatch for the same document. Resolve the appropriate printer for
the station without exposing credentials. If no printer is configured, retain
the dispatch with a null `printer_id` and flag it for attention rather than
silently losing the ticket.

The owner has approved an authorized manual retry for failed or uncertain
printing, with a duplicate-copy warning. The current schema supports only
one dispatch per document and does not yet model multiple attempts. Add a
separate attempt table and audit/idempotency constraints before implementing
the updated policy; do not remove the dispatch uniqueness constraints. See
[printer-architecture.md](printer-architecture.md). Automatic retries after
submission remain prohibited, and exactly-once physical printing cannot be
guaranteed.

## Attendance

| Table | Proposed columns and constraints |
|---|---|
| `attendance_sessions` | `id`, `user_id` → `users.id` (`RESTRICT`), work date, state and version. |
| `attendance_events` | Append-only `id`, `session_id` → `attendance_sessions.id`, subject and recording actor → `users.id` (all `RESTRICT`), event type (`time_in` or `time_out`) and server-recorded timestamp. |
| `attendance_corrections` | Append-only `id`, `session_id` → `attendance_sessions.id`, actor → `users.id` (both `RESTRICT`), original/effective values, corrected values, mandatory reason and timestamp. |

Lock the employee/session when recording punches so concurrent requests do
not create overlapping active sessions. Corrections do not overwrite original
events; calculate effective duration from the authorized correction history.
Active elapsed time is separate from completed duration. Shift schedules,
late/absence rules, overnight work-date policy and payroll are not assumed.

## Idempotency, audit and indexes

| Table | Proposed columns and constraints |
|---|---|
| `idempotency_records` | `id`, non-null caller-scope key, operation, idempotency-key hash, request hash, status and stored response/result reference; unique `(caller_scope_key, operation, idempotency_key_hash)`. |
| `audit_logs` | Append-only `id`, nullable actor → `users.id` (`RESTRICT`), action, target type and identifier, sanitized before/after values and timestamp. The generic target is intentionally not a foreign key; domain histories retain concrete foreign keys. |

The caller scope must identify an authenticated staff user or customer
session without nullable unique-key components. Save the idempotency record
and business result atomically; reject the same key with a different payload.
Define retention without expiring keys while a duplicate could still cause
financial or operational harm. Never log passwords, tokens or printer secrets.

Suggested indexes, to verify with real queries and data:

- `orders(status, created_at)` and `orders(dining_table_id, created_at)`.
- `preparation_tickets(station, state, created_at)` and
  `preparation_ticket_items(state, ticket_id)`.
- `bills(status, created_at)` and `payments(bill_id, status)`.
- `menu_categories(parent_id, is_active, is_visible, sort_order)` and
  `menu_items(category_id, is_active, is_available, sort_order)`.
- `attendance_sessions(work_date, state, user_id)` and
  `attendance_sessions(user_id, work_date)`.
- `print_dispatches(state, queued_at)` and `audit_logs(target_type, target_id, created_at)`.

## Before implementation

Confirm unresolved workflow rules and the target MySQL version before applying
the migrations or implementing authorization and transactional services.
Validate constraints and concurrency on MySQL itself; SQLite-backed tests
alone cannot establish MySQL behavior. Do not seed the supplied menu into
production until the owner verifies it.
