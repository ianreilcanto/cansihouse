# Waiter, Cashier, and Preparation Station Configuration

This guide explains how to configure staff accounts and printing for:

- Waiter / Server
- Cashier
- Kitchen
- Bar
- Grilling Area

The target printing architecture is:

```text
Cloud Laravel API
    -> durable ticket/receipt dispatch
    -> restaurant device
    -> local print agent / Android bridge
    -> Bluetooth printer
```

The waiter, cashier, and preparation-station browsers do not connect directly
to the printer. They use the ROS-POS API. A local print agent or Android
bridge performs the physical Bluetooth connection.

## 1. Roles and access

The application uses separate staff roles:

| Role | Main use | Main screen |
|---|---|---|
| `server` | Waiter / Server | `/server` |
| `cashier` | Cashier | `/server` |
| `kitchen` | Kitchen station | `/server` |
| `bar` | Bar station | `/server` |
| `grilling` | Grilling Area station | `/server` |
| `admin` / `manager` | Staff, menu, table, and printer configuration | `/admin` |

A role name alone does not grant unrestricted access. The backend checks
permissions and the staff's active attendance session.

## 2. Create staff accounts

An authorized Admin or Manager creates staff accounts in:

**Admin Dashboard -> Staff**

For each account:

1. Enter the employee name and identifier.
2. Enter the username and password.
3. Select the correct role.
4. Activate the account.
5. Save the account.

Use one account per person. Do not share a staff account because the backend
records the acting user for orders, payments, attendance, and audit history.

The role assignment determines the available operational tabs:

- `server`: Waiter / Server order tab
- `cashier`: Cashier, customer-order, and take-order tabs
- `kitchen`: Kitchen station tab
- `bar`: Bar station tab
- `grilling`: Grilling Area station tab

An account may have multiple roles when the restaurant intentionally permits
that person to perform multiple jobs.

## 3. Waiter / Server configuration

### Account and permission

Create a staff account with the `server` role.

The server role provides:

- View and verify customer batches
- Route items to their configured preparation destination
- Edit permitted order items
- Mark eligible ready items served
- Request bill-out

The server account must have the implemented `orders.manage` permission,
which the default server role receives.

### Attendance

The server must time in before operational changes.

On `/server`:

1. Sign in with the server account.
2. Open the attendance control.
3. Select Time In.
4. Confirm the active session.

The server cannot verify, edit, serve, or request bill-out while off duty if
the attendance restriction applies.

### Waiter workflow

The waiter uses:

**Staff operations -> Waiter / Server**

The waiter:

1. Reviews incoming customer batches.
2. Checks table, items, quantities, modifiers, notes, and station routing.
3. Selects **Verify and route batch**.
4. Checks the order queue for preparation progress.
5. Marks ready items served.
6. Sends a fully served order to the cashier.

The waiter does not configure or pair a printer. The cloud creates the
station ticket dispatch after verification, and the local print agent handles
the physical print.

### Waiter device setup

For an Android or Windows browser:

- Open the ROS-POS staff URL.
- Sign in with the server account.
- Allow the browser to keep the staff session.
- Use `/server` for operations.
- Do not use browser Bluetooth or a browser print dialog.
- Do not install printer credentials in the React frontend.

The waiter device only needs Internet/HTTPS access to the cloud API.

## 4. Preparation station configuration

Preparation stations are:

- Kitchen
- Bar
- Grilling Area

Each station uses a separate staff role and station permission:

| Station | Role | Permission |
|---|---|---|
| Kitchen | `kitchen` | `station.kitchen.update` |
| Bar | `bar` | `station.bar.update` |
| Grilling Area | `grilling` | `station.grilling.update` |

### Create a station account

In **Admin Dashboard -> Staff**:

1. Create the station employee account.
2. Assign only the matching role.
3. Activate the account.
4. Save.

For example, a Kitchen employee must have the `kitchen` role. The account
must not have the `bar` or `grilling` role unless the restaurant deliberately
allows cross-station access.

### Station attendance

The station employee must time in before updating preparation status.

The station employee uses `/server` and selects the matching station tab:

- Kitchen
- Bar
- Grilling Area

The station screen displays:

- New
- Preparing
- Ready
- Cancelled

The station employee:

1. Starts a new item.
2. Marks preparing items ready.
3. Refreshes the queue after changes.

The station screen is restricted to its own station. Kitchen users cannot
modify Bar or Grilling Area items.

### Preparation station device setup

For a tablet or phone:

1. Open the ROS-POS staff URL.
2. Sign in with the matching station account.
3. Time in.
4. Select the station tab.
5. Keep the screen in the station view.

The station browser does not need printer configuration. The local agent
receives the station's queued ticket dispatch and prints it to the assigned
printer.

### Preparation station printer assignment

Printer assignment is by station:

- Kitchen ticket -> Kitchen printer
- Bar ticket -> Bar printer
- Grilling Area ticket -> Grilling Area printer

The printer assignment is not selected by the waiter or station employee.
It is configured by an authorized Admin/Manager and/or the local agent.

The current repository has a printer configuration screen and logical
dispatch records, but the authenticated local-agent API is not implemented.
Until that API exists, physical printing must remain disabled or be treated
as a local prototype.

## 5. Cashier configuration

### Account and permission

Create a staff account with the `cashier` role.

The cashier role provides:

- Submit and route own batches for open unpaid tables
- Review bill-out orders
- Record authorized cash payment
- View permitted transactions and receipts

The default cashier role receives:

- `payments.process`
- `cashier.orders.manage`

### Cashier attendance

The cashier must time in before operational changes.

On `/server`:

1. Sign in with the cashier account.
2. Time in.
3. Open the Cashier tab.

### Cashier workflow

The cashier uses:

**Staff operations -> Cashier**

The cashier:

1. Reviews bills sent by waiters.
2. Checks the bill and amount due.
3. Records the cash payment.
4. Reviews the completed transaction and receipt snapshot.

The cashier can also use **Take order** for an already-open unpaid table.
Cashier-created batches are verified and routed immediately.

The cashier browser does not configure or pair a printer. The cloud creates
one receipt dispatch after a successful payment. The local print agent prints
that receipt.

### Cashier printer assignment

The cashier printer receives only paid receipt dispatches:

- Successful payment -> receipt dispatch
- Pending payment -> no paid receipt dispatch
- Failed payment -> no paid receipt dispatch
- Declined payment -> no paid receipt dispatch

The cashier printer is separate from the Kitchen, Bar, and Grilling Area
printers.

## 6. Admin printer configuration

Authorized Admin/Manager users configure printer records in:

**Admin Dashboard -> Printers**

The station records are:

- Kitchen
- Bar
- Grilling Area
- Cashier

For each record:

1. Set the printer name.
2. Select the connection type.
3. For Bluetooth, enter the printer MAC.
4. Enter the local transport address or COM port where applicable.
5. Confirm ESC/POS protocol.
6. Confirm 58 mm paper width.
7. Enable the record.
8. Save.

Important:

- A saved/enabled printer record does not prove the printer is connected.
- The cloud server does not directly connect to the restaurant's Bluetooth
  printer.
- The local agent must report connection and diagnostic status separately.
- Existing queued dispatches are not rerouted when a printer record changes.

The current UI includes direct Windows COM-port fields, but that adapter is
only a local prototype. The target deployment is the local print agent or
Android bridge described in
[Local Print Agent Architecture](local-print-agent-architecture.md).

## 7. Local agent configuration

The local print agent or Android bridge is configured on the restaurant
device. It is not configured in the waiter, cashier, or station browser.

The agent configuration should include:

- Restaurant/tenant ID
- Agent credential
- Allowed stations
- Printer name
- Bluetooth MAC or Android device address
- Windows outgoing SPP COM port when used
- ESC/POS protocol
- 58 mm paper width
- Agent enabled state

The agent:

1. Authenticates to the cloud.
2. Polls for queued work assigned to its restaurant/stations.
3. Claims one dispatch.
4. Writes ESC/POS bytes to the paired printer.
5. Reports submitted, failed, or uncertain status.
6. Keeps a durable local ledger.

The agent credential must be revocable and must not be placed in React source,
browser storage, logs, or print payloads.

## 8. Recommended configuration matrix

| User/device | Role | Station access | Printer behavior |
|---|---|---|---|
| Waiter phone/tablet | `server` | Waiter / Server | No printer setup; verifies and routes tickets |
| Kitchen tablet | `kitchen` | Kitchen only | Local agent prints Kitchen tickets |
| Bar tablet | `bar` | Bar only | Local agent prints Bar tickets |
| Grilling tablet | `grilling` | Grilling Area only | Local agent prints Grilling Area tickets |
| Cashier tablet/PC | `cashier` | Cashier and take-order tabs | Local agent prints paid receipts |
| Admin/Manager PC | `admin` / `manager` | Printer and staff management | Configures records and agent setup |

If the restaurant uses one physical printer for multiple stations, the local
agent may assign multiple station dispatches to that printer. However, the
cloud should still create separate station tickets and dispatches.

## 9. Operational checks

Before production use:

1. Create and test one server account.
2. Create and test one Kitchen account.
3. Create and test one Bar account.
4. Create and test one Grilling Area account.
5. Create and test one Cashier account.
6. Confirm each account sees only its intended tabs.
7. Confirm attendance is required for operational changes.
8. Confirm a mixed order creates separate station tickets.
9. Confirm the local agent receives only the assigned station dispatch.
10. Confirm a successful payment creates one receipt dispatch.
11. Confirm failed/pending payment creates no paid receipt dispatch.
12. Confirm browser refresh or agent restart does not duplicate printing.
13. Confirm the agent credential can be revoked.

## 10. Troubleshooting

| Symptom | Likely cause | Action |
|---|---|---|
| Server account cannot verify | Wrong role or attendance inactive | Check `server` role and Time In |
| Kitchen account sees no Kitchen tab | Missing `station.kitchen.update` permission | Check role and permission assignment |
| Kitchen account sees Bar items | Wrong role or permission | Remove Bar access and refresh the session |
| Cashier cannot process payment | Missing `payments.process` | Check cashier role and permission |
| Waiter cannot send bill-out | Wrong role or order not fully served | Check server role and order status |
| Printer does not receive ticket | Agent not connected or not assigned | Check agent status and station assignment |
| Receipt does not print | Payment was not successful | Check payment status |
| Duplicate print occurs | Automatic retry or agent replay | Stop retries and inspect agent dispatch ledger |

The browser's print status is not proof of physical printing. The local agent
and printer connection must report the actual submission and failure state.

