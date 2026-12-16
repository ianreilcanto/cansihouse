# System overview

ROS-POS is a single-restaurant ordering and operations app for Cansi House 3. It supports QR-based customer ordering, staff-assisted ordering, kitchen/bar/grilling preparation queues, cashier settlement and administrative management. The configured currency is PHP and the restaurant timezone is Asia/Manila.

## Components

| Component | Location | Responsibility |
|---|---|---|
| Staff and customer web app | `frontend/` | React single-page application built with Vite and Material UI. Provides administration, server, customer, station and cashier screens. |
| Android staff app | `mobile/` | Standalone React Native app for waiter/server and cashier workflows, using the same Laravel API. |
| JSON API | `backend/` | Laravel application with versioned routes under `/api/v1`, web session and Android bearer-token authentication, business rules and database access. |
| Relational database | MySQL | Stores staff, permissions, restaurant setup, menu, table sessions, orders, preparation, bills, payments, attendance and audit history. |

During local development, Vite proxies `/api` and `/sanctum` to Laravel at `127.0.0.1:8000`. The frontend uses first-party cookies and CSRF protection; it does not authenticate API calls with bearer tokens. See [setup](../README.md) and the [API reference](api.md#authentication-and-current-user).

## User areas

- **Administrator and manager:** manage menu, tables, zones, staff and settings; view permitted dashboard, reports, attendance and audit information. Access is controlled by permissions, not the role label alone.
- **Server:** access customer tables, help submit orders, verify customer order batches, serve ready lines and request bills. Restricted operational actions require an active attendance session.
- **Kitchen, bar and grilling:** prepare assigned order lines in station queues and mark them ready.
- **Cashier:** submit staff-assisted batches, review bills, record cash payment and review completed transactions.
- **Customer:** scan a table QR, browse the available menu, submit items and follow shared order progress. A server verifies customer-submitted batches before preparation.

Roles and permission grants are seeded by `backend/database/seeders/DatabaseSeeder.php`. See [roles and attendance](roles-and-attendance.md).

## Main order flow

```text
QR scan or staff opens table
        |
Customer submits a batch -- or -- staff submits a batch
        |                            |
Server verifies customer batch     Staff batch is routed
        +--------------+-------------+
                       |
              Station preparation
                       |
               Server serves lines
                       |
                Bill sent to cashier
                       |
                 Cash payment
                       |
         Dining session is closed
```

This is the normal implemented flow; permission checks, attendance requirements and state transitions are enforced by the API. See [order lifecycle](order-lifecycle.md) for details and edge cases.

## Implementation status

| Area | Current status |
|---|---|
| Staff login, attendance and role/permission checks | Implemented |
| Menu, table/zone and staff management | Implemented |
| QR customer access, menu, ordering and order progress | Implemented; ordering is disabled by default and requires `ORDERING_ENABLED=true` |
| Server, station and cashier ordering workflows | Implemented behind the ordering feature flag |
| Cash settlement, attendance views, reports, printer configuration and audit views | Implemented to the extent described in the API reference; printing itself is not connected to hardware |
| Payment methods other than cash, refunds, printer hardware, multi-branch support | Not implemented |
| Endpoints and workflows explicitly marked proposed in the API reference | Proposal only |

An endpoint can be present in a design document without existing in the application. The source of truth for API availability is [docs/api.md](api.md), checked against [backend/routes/api.php](../backend/routes/api.php).

## Code map

- `frontend/src/App.jsx` and `AdminDashboard.jsx`: staff-facing application and dashboard.
- `frontend/src/CustomerApp.jsx`: QR customer menu and ordering experience.
- `frontend/src/ServerApp.jsx`, `CashierOrderPanel.jsx`, `OperationPanels.jsx`: staff ordering, cashier and preparation workflows.
- `frontend/src/api.js`: API client and session/CSRF request handling.
- `backend/routes/api.php`: API route declarations and middleware boundaries.
- `backend/app/Http/Controllers/`: request handling by feature.
- `backend/app/Services/`: order, customer access, billing, attendance, money and other business rules.
- `backend/database/migrations/` and `database/seeders/`: schema evolution and initial roles/settings.
- `backend/tests/` and `frontend/src/*.test.js`: automated checks.

## Related references

Use the [documentation index](README.md) for API, database, deployment and workflow references. Use the root [README](../README.md) for installation and startup instructions.
