# Existing Application Baseline

**Inspection date:** 2026-12-02  
**Inspection type:** Read-only source and documentation review

This report records the application state observed before any feature work.
It is a static inspection, not a claim that the application was started or
that every workflow was exercised against a live database.

## Repository and change-control state

- The workspace contains `backend/`, `frontend/`, `docs/`, `.github/`, and
  project-level `README.md`.
- Git commands from the workspace failed because no `.git` metadata was
  present in the workspace or its inspected parent. The current branch,
  working-tree status, and baseline commit therefore could not be established.
- `frontend/.env.local` was present and was not opened. Backend `.env` was
  likewise not read. No credentials or environment values were inspected.
- No migration, database command, test, build, deployment, or application
  source change was performed during inspection.

## Application structure and stack

- **Backend:** Laravel 13 (`^13.17`), PHP `^8.3`, Sanctum `^4.5`, with
  JSON routes in `backend/routes/api.php` and services under
  `backend/app/Services/`.
- **Frontend:** React 19, JavaScript, Vite 8, React Router 7 and Material UI 9.
  The application dispatches `/order` to the customer app, `/server` to staff
  operations, and other paths to the admin app. API calls are centralized in
  `frontend/src/api.js`.
- The existing theme centralizes primary burgundy, gold, warm background,
  text and success colors in `frontend/src/theme.js`.
- The backend has two Eloquent models (`User` and `MenuCategory`). Most
  operational and catalog persistence currently uses Laravel's database
  query builder rather than a model-per-entity structure.
- PHPUnit is configured to use an in-memory SQLite database. Project setup
  documentation describes MySQL as the intended deployment database.

## Database baseline

There are three Laravel foundation migrations and twelve application
migrations. The application migrations define or extend:

- User, role, permission and role-permission assignments.
- Restaurant settings, table zones, dining tables, QR codes, customer table
  sessions and dining sessions.
- Menu categories/items, price history, modifier groups/options and
  availability rules.
- Orders, item/modifier snapshots, customer/staff order batches, preparation
  tickets and ticket items, status histories and edit logs.
- Bills, bill/order links, payment methods, payments, payment events and
  receipt snapshots.
- Printer records, logical print dispatches and print-dispatch events.
- Attendance sessions/events/corrections, idempotency records and audit logs.

The existing migration history includes additive application migrations and
data/schema transitions; notably the final migration renames the stored
`employee` role to `server`. These are existing project files and were not
modified or executed. No live database schema, migration status, or production
data was inspected, so this report does not verify which migrations have run
in any deployed environment.

## Existing workflows and boundaries

### Authentication and authorization

- Staff use first-party session-cookie authentication with CSRF protection,
  login throttling, active-account checks and session-version invalidation.
- Authorization is based on role-to-permission records and Laravel gates.
  Seeded roles include `admin`, `manager`, `server`, `kitchen`, `bar`,
  `grilling` and `cashier`.
- Manager, server and cashier operational mutations require an active
  attendance session. Permission checks remain separate from that attendance
  check.
- Customer access is a separate table-scoped cookie established by exchanging
  a QR token; it does not require a staff account.

### Tables, QR and customer ordering

- Staff can manage zones/tables, issue or replace QR codes, and open/end
  dining sessions. QR values are returned once; the stored token is hashed.
- A scan opens an available table or joins its unpaid dining session.
  Customers at the same table/session share one order and can submit separate
  batches.
- Customer menu/catalog data is loaded from the database, including category
  hierarchy, availability, modifiers and item revisions. The backend
  revalidates the menu and calculates prices/totals; stale menu revisions are
  rejected for customer review.
- Customer, staff and cashier order submissions use idempotency records.
  Customer batches wait for server verification; cashier-submitted batches
  are verified and routed immediately.
- Ordering is disabled by default through `ORDERING_ENABLED`.

### Server, preparation and cashier

- Servers can view active shared orders, make limited quantity/note changes
  before verification, add batches, verify and route them, serve ready item lines,
  and send fully served orders to bill-out.
- Verification creates independent Kitchen, Bar and Grilling tickets based
  on each item's saved menu destination. Station access is permission-gated;
  line transitions are independently recorded and station queues are
  polled by the frontend.
- Cashiers can add orders for open tables, review pending bills, request
  discounts and record full cash payments. A different manager can approve or
  reject a discount request. Successful cash settlement records a payment,
  completes the order, snapshots a receipt and closes customer access.
- Staff must manually end/reset the paid dining session before the table can
  be reused. Table operational availability is not directly editable.
- Implemented pricing currently treats prices as tax-inclusive, adds no
  service charge, and supports cash only. GCash, split payment, refund and
  void flows are not implemented.

### Admin, menu, reports and attendance

- Admin screens provide table/zone management, dynamic category and item
  management, modifier groups/assignments, availability schedules, price
  history, bulk item availability/activation, menu preview, staff management,
  customer-session management, reports, audit logs and printer records.
- Category/item changes and supported master-data changes are audited.
  Category/item archiving preserves referenced historical order snapshots.
- Implemented reports cover completed-payment sales, orders and read-only
  employee attendance sessions. Attendance supports self-service time-in,
  time-out and history, plus manager/admin date-range and employee/status
  monitoring.
- Attendance corrections, CSV export, shift schedules, lateness rules and
  payroll calculations are not implemented.

## Printing state

- The database supports one logical print dispatch per preparation ticket or
  paid receipt. Order verification and successful payment create queued
  dispatch records with snapshots.
- The UI explicitly reports that physical printing is unavailable. The admin
  printer screen stores station, name, connection-type label and enabled
  state only; it does not configure a device connection, run diagnostics,
  dispatch to hardware, alert on failures, or support manual retry.
- The printer architecture document requires hardware/deployment confirmation
  and a future attempt model before adding physical printing or retries.

## Existing verification assets

- Backend feature tests cover authentication, role migration, staff
  management, tables/catalog, QR access, order lifecycle, station isolation,
  cashier settlement, attendance enforcement, reports/audit and schema
  constraints.
- PHPUnit's configured database is in-memory SQLite. MySQL-specific
  constraint tests are explicitly skipped on non-MySQL connections.
- Frontend scripts include `npm run lint`, `npm run build`, and a Node test
  for QR-origin validation. None was run for this baseline inspection.

## Preservation notes for subsequent work

1. Treat all existing migrations and workflows above as protected. New schema
   work should use new migrations and must not rewrite executed migrations.
2. Keep additions behind new endpoints/components or backward-compatible
   extensions. Do not change existing authentication, permission grants,
   routes, response shapes, pricing/payment behavior, or deployment settings
   without explicit approval.
3. Keep the existing source of truth for orders, payments, table sessions,
   menu data and permissions; do not create duplicate domain records to add a
   workflow.
4. Validate future migrations against the intended database and inspect their
   SQL before application. No database state has been verified by this
   baseline.
5. Before claiming regression safety, run the focused relevant tests and
   suitable application checks in a development/staging environment. This
   static report is not a runtime regression result.
