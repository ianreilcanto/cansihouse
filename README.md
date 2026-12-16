# Cansi House 3 restaurant ordering system

This project provides a restaurant ordering workflow with QR table assignment,
waiter-verified customer orders, station queues and cash settlement.
The documentation hub is [docs/README.md](docs/README.md), with a concise
[system overview](docs/overview.md).
The project instructions are in `.github/copilot-instructions.md`.
The frontend uses React and JavaScript with Vite and Material UI.
The endpoint contract and implementation status are in [docs/api.md](docs/api.md).
The proposed MySQL schema is in [docs/database-design.md](docs/database-design.md).
The role and attendance rules are in [docs/roles-and-attendance.md](docs/roles-and-attendance.md).
The proposed printer integration is in [docs/printer-architecture.md](docs/printer-architecture.md).
The proposed order lifecycle is in [docs/order-lifecycle.md](docs/order-lifecycle.md).
The standalone React Native Android cashier and waiter app implementation brief
is in [docs/copilot-react-native-android-cashier-waiter-task.md](docs/copilot-react-native-android-cashier-waiter-task.md).
The Android app and its setup instructions are in [mobile/](mobile/README.md).
Namecheap Stellar Plus deployment guidance is in
[docs/namecheap-stellar-plus-deployment.md](docs/namecheap-stellar-plus-deployment.md).
Some administrative and reporting endpoints remain proposals; see the API
contract for their status.

## Requirements

- PHP 8.3 or later with the extensions required by Laravel, including
  `pdo_mysql`
- Composer
- Node.js and npm (see `frontend/package.json` for the Vite version)
- MySQL 8.0.16 or later

## Set up the backend

1. Install and start MySQL, and create an empty database named `rospos` and
   a database user with permissions for it. If using a different database name,
   change `DB_DATABASE` below.
2. In PowerShell, from the project root:

   ```powershell
   Set-Location .\backend
   composer install
   if (-not (Test-Path .env)) {
       Copy-Item .env.example .env
       php artisan key:generate
   }
   ```

   Set `DB_HOST`,
   `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, and `DB_PASSWORD` in `backend\.env`
   to match your local MySQL setup. Never commit `.env` or credentials.
3. Run migrations and start Laravel:

   ```powershell
   php artisan migrate
   php artisan serve
   ```

   Review the target database and back it up before migrating an existing
   installation. MySQL DDL is not transactional; an interrupted migration may
   require inspecting and repairing partially created tables before retrying.

Laravel is normally available at `http://127.0.0.1:8000`. Its homepage is a
public API overview with selected endpoints; the full internal reference remains
in the project documentation. Its `/up` health route checks that the
application boots; it does not verify the database.

## Initial restaurant setup

After running migrations, seed the confirmed restaurant name, PHP currency,
Asia/Manila timezone and staff role names:

```powershell
php artisan db:seed
php artisan app:create-admin
```

Run the administrator command in an interactive terminal. Enter `admin` as
the username, the administrator's email, and a password of at least 12
characters when prompted. The password is not echoed or stored in source.
The seeder preserves existing restaurant settings and does not create users,
menu items, dining tables or printer configurations. It creates a Cash
payment method if one does not already exist.

To import the menu from the supplied Cansi House 3 menu images, first review
the target database and back it up, then run:

```powershell
php artisan db:seed --class=CansiHouseMenuSeeder
```

This separate, one-time import requires an empty menu catalog and PHP currency;
it stops without changing existing catalog records rather than overwriting them.
Rice meals require one rice and one side selection. Pasta is available daily
from 2 PM until 6 PM in the restaurant timezone. Grilling-station items and
grilled rice meals route to grilling, drinks to bar and other dishes to
kitchen; review these assignments in menu management. Holiday food trays are
separate items and are available without a seasonal schedule until configured.
Two chicken rice meals have no code because the supplied poster labels both
M19; confirm their codes before assigning them. Older meals omitted from the
selected posters are retained, with conflicting codes removed. The social-media free
drink promotion is not automatically applied, and the menu images are not
uploaded as individual item photos.

For an existing catalog created from the earlier Cansi House seed, review the
selected menu and back up the database before using the explicit update command:

```powershell
php artisan menu:update-cansi-house admin
```

Replace `admin` with the authorized administrator's username; the command
records that user as the audit actor. It updates matching items by category
and name, records price history, adds missing items and preserves historical
orders. It does not remove older meals or change their availability. Missing
expected categories, archived matches, duplicate names or conflicting codes
stop the transaction. This is a deliberate menu import, not a routine
deployment command: rerunning it can overwrite later price or code edits.
Review the changes and station assignments before enabling ordering.

The default service charge is zero until the restaurant's rule is confirmed.
Staff authentication, self-service attendance, core restaurant master-data
management and QR customer menu access are implemented. The seeder grants new `tables.manage` and
`menu.items.manage` permissions to admin and manager when those permissions
are first created, and `customer.sessions.approve` to admin, manager and
server. It does not restore previously revoked grants. Existing
installations must run `php artisan db:seed` to add these permissions.
The server workflow uses `orders.manage`, initially granted to manager and
server, and requires an active attendance session for changes unless the user
has the admin role. The admin role does not itself grant operational permissions.
Cashier ordering uses `cashier.orders.manage`, initially granted to cashier.
The dashboard uses `attendance.view`, `reports.view`, `printers.manage` and
`audit.view`, initially granted to admin and manager.
Staff management uses `users.manage`, initially granted to admin and manager
when first seeded. Assigning the manager role also delegates its permissions,
including staff management. Previously revoked permission grants are not restored.
After backing up an existing database, run `php artisan migrate` before
using customer access and run `php artisan db:seed` to add new permissions
and Cash if absent. Ordering defaults to disabled: after reviewing staff
permissions, station coverage and the limitations below, set
`ORDERING_ENABLED=true` in `backend\.env` and restart Laravel. If configuration
is cached, rebuild it after changing the environment. The seeder does not
reactivate an existing inactive Cash method or restore revoked grants.

## Start the frontend

In another PowerShell terminal, from the project root:

```powershell
Set-Location .\frontend
npm.cmd install
npm.cmd run dev
```

Open the local URL printed by Vite and sign in to manage zones, tables,
categories, items, modifiers and schedules. Use the sidebar on desktop or the
navigation button on mobile. In Tables, issue and
download a QR code using a phone-accessible HTTPS origin (not localhost).
Set `VITE_CUSTOMER_ORIGIN` in `frontend\.env.local` to that origin before
starting Vite or building the frontend; if unset, QR codes use the current
browser origin. The address must be an origin without a path and must also
be listed by host and port in `SANCTUM_STATEFUL_DOMAINS`. QR issuance rejects
localhost addresses before replacing an existing code.

For local network testing only, find the computer's Wi-Fi IPv4 address with
`ipconfig`, start Vite with `npm.cmd run dev -- --host 0.0.0.0`, and use the
same Wi-Fi on the phone. For example, if the IP is `192.168.1.10` and Vite
uses port 5173, set `VITE_CUSTOMER_ORIGIN=http://192.168.1.10:5173`, and add
`192.168.1.10:5173` to the comma-separated `SANCTUM_STATEFUL_DOMAINS` in
`backend\.env` (preserve existing entries). Restart Vite after changing its
environment; restart Laravel and rebuild cached configuration if necessary.
Allow the Vite port through the local firewall if needed. If the IP or port
changes, update both settings; previously printed QR codes retain the old
address. Reissuing a QR invalidates the old code and its customer access.
Plain HTTP exposes credentials and orders to the network and is not suitable
for real customer use; use HTTPS with properly configured secure cookies and
trusted proxies in production.

Tables, zones, categories, menu items and modifier groups are
displayed 10 per page; item bulk selections remain selected across pages and
filters until cleared or updated. Categories and modifier groups can be
filtered by name and active status; categories also have a visibility filter.
Staff management supports creating, viewing and editing staff, filtering by
name, username, email or employee identifier, role and status, and paginating
results. An initial password must be at least 12 characters and no more than
72 bytes. The Waiter / Server role is stored as `server`. Only operational roles (including manager) can be assigned; one's
own account and accounts with admin or other non-operational roles are
read-only for profile editing. Only administrators can reset passwords for any
staff account, including administrators and their own account, from Staff
management. The administrator confirms their own password; the reset signs out
the target's existing sessions. Staff who forget a password should contact an
administrator. Passwords are not sent by email, so communicate them securely.
Staff must time out before deactivation, which invalidates their existing
sessions even if their account is later reactivated.
The role migration renames the former `employee` role in place, preserving
staff assignments and existing permission grants, including revoked grants.
If a separate `server` role already exists, migration stops for manual review
instead of merging potentially different permissions.
Scanning an available table's QR automatically starts its dining
session and assigns the table. Customers browse, place orders and follow their
shared order using the responsive menu, search, item options and cart dialog; a waiter
must verify each batch before preparation. Staff can
end a session on Customer access; unfinished orders block closing. Managers
and servers without the admin role must time in for this action. Reissuing a QR invalidates the
old QR and its customer access. The cart is temporary; an uncertain submission is retained in browser
session storage for retry with the same key. Check with staff before clearing it.

The phone-optimized `/server` screen supports incoming-batch verification,
quantity and note edits before verification, adding menu items, serving ready
lines and sending eligible bills to the cashier. It is also accessible on a
desktop. Collapsible Order Progress cards show ready lines even when other
items are still preparing. Waiters and cashiers can mark preparing lines
ready and ready lines served. Each action
serves a complete order line, including its full quantity. New items form a separate batch and are routed automatically when
verified. An uncertain addition can be retried with the same request; check
the order before clearing an unresolved retry.

For a customer who cannot use a phone, a permitted waiter can use the **Take
order** floating button in the Waiter / Server workspace. A permitted cashier can use
the **Take order** tab; **Customer orders** shows order progress. Select an available table and open it for the party, or
select an existing open, unpaid table, then add items and submit. Restricted
non-admin users must be timed in. The table
must have an active QR even though the customer does not need to scan it.
Waiter submissions await verification in the order list; cashier submissions
are verified and routed immediately. Check the table or order before retrying
an uncertain action.

The order cards show the first waiter who verifies a batch as the assigned
waiter. Cashier verification does not assign a waiter. Existing orders are
not backfilled and show “Not assigned” until a waiter verifies a later batch.

Bill and receipt numbers are readable (for example `BILL-000012`, `RCT-000012`).
Admins with printer-management permission can change the prefixes and number
length in the Admin dashboard **Numbering** tab. Changes apply to new bills and
receipts only; existing numbers are unchanged.
Order progress uses the existing 10-second polling, not instant broadcasting.
The staff operations and Customer access screens show non-administrators their
attendance status and refresh it every 10 seconds; Time in is green. Attendance
actions remain validated by the server. Administrator attendance controls are
hidden, and any existing administrator attendance sessions remain unchanged.
The new waiter-assignment migration must be reviewed and applied to a backed-up
staging database before using the updated verification and progress screens.
Its rollback drops the new assignment records; do not roll it back casually.

The Material UI Dashboard provides a current-day overview and employee attendance monitoring,
completed-payment sales reports, order reports, printer records and audit logs.
Reports use the restaurant timezone; sales count completed payments, while
orders are grouped by their creation date. Attendance is read-only and is not
a payroll report. Printer records do not connect to hardware: printing,
diagnostics and retries remain unavailable. Audit details expose only
allowlisted fields for supported actions.

New orders receive a readable number such as `ORD-000001`; existing order
numbers and receipt snapshots are not changed.

The same staff screen provides separate Kitchen, Bar and Grilling queues
optimized for phones and tablets. Each station separates New, Preparing and
Ready order lines; mixed-status tickets appear in each relevant view.
Station staff can start preparation and
mark individual ticket items ready independently. The tablet-friendly cashier
screen can create and route their own batches for an already-open, unpaid table,
including the table's first order. They can review items, options and prices
before submitting. Customer batches still require waiter verification; a waiter
serves items and requests bill-out. An uncertain cashier order must be retried
with the same request or checked before clearing it. The cashier screen also
shows bills sent by waiters, processes cash payments and lets cashiers
review completed transactions and receipt snapshots. Manager discount review
is available according to permissions. Cash is the only supported
payment method; GCash is unavailable. The recommended printing architecture
uses a cloud-hosted Laravel API, restaurant Android/Windows browser devices,
and a local print agent/Android bridge. The cloud queues one ESC/POS dispatch
per station ticket; the local agent writes to the paired Bluetooth printer.
The existing direct Windows COM-port prototype does not match this target
architecture and must not be treated as a cloud-to-printer connection.
Successful cash payment automatically
ends the dining session so the table can be opened for the next party. Table
operational status remains read-only.
Image uploads are deferred.
The development server proxies `/api` and `/sanctum` to
Laravel on `127.0.0.1:8000`. Keep Laravel running on that port and use the
same frontend host throughout a browser session; localhost and the LAN IP
have separate cookies.

### Waiter login: "A first-party session is required"

This message means the backend did not classify the browser request as a
trusted frontend request. It is not a dining party-session error.

For the local LAN frontend, open the app at the exact configured URL shown
by the waiter browser. The current setup accepts either of these origins:

```text
http://2.168.254.106:5173
http://192.168.254.106:5173
```

The backend's `SANCTUM_STATEFUL_DOMAINS` must include the exact origin:

```text
2.168.254.106:5173
192.168.254.106:5173
```

If the frontend is opened from a different IP or port, add that exact
`host:port` to `SANCTUM_STATEFUL_DOMAINS`, then clear Laravel's config cache:

```powershell
php artisan config:clear
```

On the waiter phone, clear the site data/cookies for the exact frontend URL,
reload, and log in again. The login request must use the same frontend origin;
do not mix `localhost`, the LAN IP, or a production API URL during the session.

The staff and customer APIs use first-party cookies and CSRF protection.
Deploy behind HTTPS with correctly configured trusted proxies so secure cookies
are set. Customer QR tokens appear only in URL fragments, are exchanged in
request bodies, and are not stored in the database in plaintext. Keep printed
QR codes protected and do not send them to analytics or third-party services.
Anyone holding the QR, including a photo taken elsewhere, can view and add to
that table's shared order without an access-approval step. Protect QR codes;
waiters must check the table before verifying an order batch.
The customer cookie has a one-year maximum lifetime; if it is lost or expires,
the customer must scan again. Server-side access has no
fixed expiry and ends on successful payment or when staff end the session.
The staff authentication API uses Sanctum session cookies.
See [docs/api.md](docs/api.md#authentication-and-current-user) for the request
flow and production deployment requirements. `SANCTUM_STATEFUL_DOMAINS` in
`backend\.env` must include the frontend host and port. Restart Laravel after
changing environment settings.

## Checks

```powershell
Set-Location .\backend
php artisan test
```

Backend tests use an in-memory SQLite database, so they do not verify MySQL
connectivity. In a separate terminal, from the project root:

```powershell
Set-Location .\frontend
npm.cmd run lint
npm.cmd run build
```

## Next milestone

Printer hardware integration, GCash, refunds and other proposed administrative
and reporting workflows remain outstanding.
