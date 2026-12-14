# Restaurant Ordering System --- GitHub Copilot Project Instructions

## 1. Project Purpose

Build a responsive restaurant ordering and operations system using:

-   **Backend:** Laravel (PHP)
-   **Frontend:** React.js with Vite
-   **UI framework:** Material UI (MUI), using its open-source
    components
-   **Database:** MySQL
-   **Markup:** HTML5
-   **Icons:** Flaticon (use assets according to their license and
    attribution requirements)
-   **API style:** Laravel REST API returning JSON

The system must support table-based QR ordering, employee/server order
management, separate Kitchen, Bar, and Grilling Area preparation queues, ready-to-serve
management, bill-out processing, and cashier payment completion.

Treat the supplied workflow screenshots as the primary UX and process
reference. Match the workflows and screen responsibilities described
below. Do not invent additional operational rules where the screenshots
do not specify them; make uncertain rules configurable or raise them as
questions.

## 2. Core User Roles and Interfaces

Implement role-based access and interface navigation for these roles:

1.  **Customer (mobile browser)**
    -   Opens the restaurant menu by scanning the QR code assigned to a
        table.
    -   Selects/confirms the table.
    -   Browses menu categories and items.
    -   Adds items, changes quantities, removes items, adds optional
        notes, and places an order.
2.  **Employee / Server**
    -   Uses a mobile/tablet-friendly dashboard.
    -   Monitors new orders and order statuses.
    -   Verifies incoming customer orders.
    -   Routes each order item to the Kitchen, Bar, or Grilling Area.
    -   Checks ready orders and marks them as served.
    -   Sends a bill-out request to the cashier.
    -   Can edit an order if authorized as a employee or lead
        employee/cashier, consistent with configured permissions.
3.  **Kitchen**
    -   Uses a dedicated tablet view.
    -   Sees only items routed to Kitchen.
    -   Organizes items into New, Preparing, and Ready queues.
    -   Marks new items as Preparing and preparing items as Ready.
    -   Receives one automatic print attempt per new ticket/order event;
        authorized manual retries follow the printing policy below.
4.  **Bar**
    -   Uses a dedicated tablet view.
    -   Sees only items routed to Bar.
    -   Organizes items into New, Preparing, and Ready queues.
    -   Marks new items as Preparing and preparing items as Ready.
    -   Receives one automatic print attempt per new ticket/order event;
        authorized manual retries follow the printing policy below.
5.  **Cashier**
    -   Uses a dedicated cashier view.
    -   Reviews orders sent for bill-out.
    -   Accepts/processes payment.
    -   Marks the bill as paid/billed out and completes the order
        according to the configured payment workflow.
    -   Can access completed bills and reports where permitted.
6.  **Administrator / Manager**
    -   Manages menu categories, menu items, prices, availability,
        tables, QR codes, users, roles, settings, and reports.
    -   Configures service charge and other restaurant-level settings.
    -   Has access to operational views according to permissions.

## 3. Main End-to-End Workflow

The owner's confirmed shared-order, partial-serving, manager-override and
table-reset decisions are documented in `docs/order-lifecycle.md`. Follow
those decisions where earlier suggestions in this file differ; unresolved
rules remain subject to confirmation.

### 3.1 Customer QR Ordering

1.  Each restaurant table has a unique QR code.
2.  The customer scans the QR code using a mobile browser.
3.  The system opens the restaurant menu and identifies the table from
    the QR token.
4.  Show the table selection/confirmation screen.
5.  Show table zones such as Indoor and Outdoor if configured.
6.  Display table number, seating capacity, and availability.
7.  The customer confirms the selected table.
8.  Display menu categories, such as All, Main, Pasta, Pizza, Drinks,
    and Desserts. Categories must be configurable.
9.  Display menu items with image, name, price, and add-to-cart action.
10. The customer opens the cart and can:
    -   Increase or decrease item quantity.
    -   Remove an item.
    -   Add more items.
    -   Add optional order instructions/notes.
    -   Review the total.
11. The cart must support item-level routing to **Kitchen**, **Bar**, or **Grilling Area**.
    Use the menu item's configured preparation destination as the
    default. Allow a permitted staff member to change routing when
    editing an order.
12. Customer places the order.
13. Create the order and order items in a database transaction.
14. The order appears in the Employee/Server incoming orders queue for
    verification.

**Important:** Do not trust a table number, price, subtotal, service
charge, or total submitted by the browser. Resolve the table using the
QR token and calculate all monetary values on the server.

### 3.2 Employee / Server Order Verification and Routing

1.  The employee dashboard displays status counters, including:
    -   New Orders
    -   In Kitchen
    -   At Bar
    -   Ready
2.  The dashboard displays recent orders with table, order number, item
    count, amount, elapsed time, and status.
3.  The employee opens a new order and verifies the table, items,
    quantities, notes, and routing.
4.  The employee confirms/sends the order to the relevant preparation
    stations.
5.  Split order items into Kitchen, Bar, and Grilling Area tickets based on each item's
    destination.
6.  A single customer order may generate both a Kitchen ticket and a Bar
    ticket.
7.  Kitchen, Bar, and Grilling Area queues must update independently.
8.  The employee can view all orders and filter by:
    -   All Orders
    -   New Orders
    -   In Kitchen
    -   In Bar
    -   Ready
    -   Bill Out
9.  Provide search by table or order number.
10. Show order actions based on its current state and the user's
    permissions.

### 3.3 Kitchen Workflow

Kitchen tablet tabs:

-   **New:** newly routed kitchen items/tickets.
-   **Preparing:** kitchen items currently being prepared.
-   **Ready:** kitchen items completed and waiting to be served.

Actions:

-   New → Preparing
-   Preparing → Ready

Display order number, table, elapsed time, and item names/quantities. A
kitchen user must not see or modify Bar items through the Kitchen queue.

### 3.4 Bar Workflow

Bar tablet tabs:

-   **New:** newly routed bar items/tickets.
-   **Preparing:** bar items currently being prepared.
-   **Ready:** bar items completed and waiting to be served.

Actions:

-   New → Preparing
-   Preparing → Ready

Display order number, table, elapsed time, and item names/quantities. A
bar user must not see or modify Kitchen items through the Bar queue.

### 3.5 Ready to Serve

1.  Combine ready items from Kitchen and Bar into a employee-facing Ready
    to Serve view.
2.  Allow filters for All, Kitchen, and Bar ready items.
3.  Employee checks the order and marks the ready items/order as Served.
4.  Track which preparation items have been served.
5.  Do not mark an entire order served if some required items are not
    ready, unless an authorized user explicitly uses a supported
    partial-serving action.

### 3.7 Bill-Out and Cashier Workflow

1.  When the customer requests the bill, the employee sends the order to
    the cashier's Bill Out queue.
2.  The cashier sees pending bill-out orders with table, order number,
    item count, amount, and time.
3.  The cashier opens/reviews the bill and processes payment.
4.  Support payment methods configured by the restaurant (for example
    cash and supported e-wallet/card methods).
5.  After successful payment, mark the bill as paid/billed out and move
    it to Completed.
6.  Record payment amount, payment method, reference number when
    applicable, cashier, timestamp, and payment status.
7.  Do not mark an order paid merely because the cashier clicked a
    button; persist a successful payment result or an explicitly
    recorded cash payment.

### 3.8 Edit Order

Authorized employee/lead employee/cashier users can edit an order subject to
permissions and its current status.

The edit screen must support:

-   Add items.
-   Increase/decrease quantities.
-   Remove items.
-   Change item routing between Kitchen and Bar, when allowed.
-   Add/update order notes.
-   Show item subtotal, subtotal, service charge, and total.
-   Cancel changes or save changes.

Recalculate prices and totals on the server. Preserve an audit trail of
changes, including who changed the order, when, and what changed. Define
and enforce restrictions for editing items already preparing, ready,
served, or paid. Do not silently rewrite completed preparation history.

## 4. Order Status and Item Status Model

The screenshots show a high-level order journey:

`QR Scan → New Order (Employee Verifies) → Kitchen and/or Bar Preparation → Ready → Served → Bill Out (Cashier) → Completed`

Use separate statuses for the overall order and its individual
preparation items/tickets. A single order can have items at different
stations and in different preparation states.

Suggested overall order statuses (confirm exact transitions during
implementation):

-   `new`
-   `verified` or `sent_to_preparation`
-   `in_progress`
-   `ready_to_serve`
-   `served`
-   `bill_out`
-   `completed`
-   `cancelled`

Suggested preparation item/ticket statuses:

-   `new`
-   `preparing`
-   `ready`
-   `served`
-   `cancelled`

Suggested payment statuses:

-   `unpaid`
-   `pending`
-   `paid`
-   `failed`
-   `refunded`
-   `voided`

Do not use one status field to represent both the whole order and the
Kitchen/Bar/Grilling preparation state. An order with both food and drinks needs
independent Kitchen, Bar, and Grilling Area progress.

Implement status transitions through validated backend actions/services.
Reject invalid transitions and unauthorized changes. Record status
history with actor and timestamp.

## 5. Main Screens Required

### Customer mobile screens

1.  QR landing / restaurant menu.
2.  Table selection and confirmation.
3.  Menu browsing with category filters.
4.  Cart with quantity controls and item routing display.
5.  Order notes.
6.  Order confirmation / placed state.

### Employee / Server screens

1.  Dashboard with order counters and recent orders.
2.  Table selection/list with Indoor/Outdoor filters and availability.
3.  Menu / take-order screen.
4.  Cart with per-item Kitchen/Bar/Grilling Area routing.
5.  Order verification/details screen with Items and Timeline views.
6.  All Orders screen with status tabs and search.
7.  Kitchen queue view (where role permits).
8.  Bar queue view (where role permits).
9.  Ready to Serve view.
10. Send to Cashier / Bill Out view.
11. Edit Order screen.

### Kitchen screens

1.  Kitchen Orders dashboard.
2.  New queue.
3.  Preparing queue.
4.  Ready queue.
5.  Order/ticket detail.

### Bar screens

1.  Bar Orders dashboard.
2.  New queue.
3.  Preparing queue.
4.  Ready queue.
5.  Order/ticket detail.

### Cashier screens

1.  Bill Out / Pending queue.
2.  Bill details and payment processing.
3.  Completed bills.
4.  Reports, subject to permissions.

### Admin screens

1.  Dashboard.
2.  Menu categories.
3.  Menu items and item preparation destination (Kitchen/Bar).
4.  Tables and table zones.
5.  QR code management.
6.  Users, roles, and permissions.
7.  Service charge and restaurant settings.
8.  Reports and audit history.

## 6. Suggested MySQL Domain Model

Design normalized tables and Laravel migrations. Names may be adjusted
to project conventions, but preserve the relationships and data
responsibilities.

### Restaurant and access

-   `users`
-   `roles` / `permissions` (or a well-supported role/permission
    package)
-   `restaurants` (only if the system is intended to support multiple
    restaurants)
-   `restaurant_settings`

### Tables and QR

-   `dining_tables`
    -   table number/name
    -   zone (Indoor/Outdoor or configurable)
    -   seating capacity
    -   active flag
    -   current availability/status
-   `table_qr_codes`
    -   dining table foreign key
    -   secure token or token hash
    -   active/revoked state
    -   generated timestamp

Never expose sequential database IDs as the only QR authorization
mechanism. QR tokens must be unguessable and revocable.

### Menu

-   `menu_categories`
-   `menu_items`
    -   name, description, image, price
    -   category
    -   active/available flag
    -   preparation destination (`kitchen` or `bar`)
-   Optional future tables for modifiers/add-ons:
    -   `menu_item_modifiers`
    -   `menu_item_modifier_options`

### Orders

-   `orders`
    -   order number
    -   table foreign key
    -   customer/session reference if needed
    -   order status
    -   subtotal, service charge, discount, total
    -   notes
    -   created/verified/sent/served/completed timestamps as appropriate
    -   employee/user references
-   `order_items`
    -   order foreign key
    -   menu item reference
    -   item name and price snapshots
    -   quantity
    -   line total
    -   preparation destination snapshot
    -   item notes
    -   item status
-   `order_status_histories`
-   `order_item_status_histories`
-   `preparation_tickets`
    -   order reference
    -   station (`kitchen` or `bar`)
    -   ticket number
    -   status
    -   sent/printed timestamps
-   `preparation_ticket_items` (if ticket-level grouping is needed)
-   `order_edit_logs` or an equivalent auditable change history

Store price/name snapshots on order items so historical bills do not
change when menu prices or names are updated.

### Billing and payments

-   `bills` (if bill lifecycle is separate from the order lifecycle)
-   `payments`
-   `payment_transactions` or payment event records where needed
-   `payment_methods` / configured payment options

### Printing and operational events

-   `print_jobs` or ticket print event records to prevent duplicate
    print actions.
-   `audit_logs` for sensitive administrative and order-edit actions.

Use foreign keys, indexes, appropriate decimal precision for money, and
database transactions for multi-record order operations. Define deletion
rules carefully; do not hard-delete orders or payments that are part of
financial history.

## 7. Backend Architecture and API Rules

Use Laravel conventions and keep responsibilities separated:

-   Controllers: HTTP request/response orchestration only.
-   Form Requests: input validation and authorization where appropriate.
-   Services/Actions: order placement, verification, routing, status
    transitions, bill-out, payment, and editing.
-   Models: relationships, casts, and domain-level behavior where
    appropriate.
-   Policies/Gates: role and record-level authorization.
-   API Resources: stable JSON response formats.
-   Events/Listeners/Jobs: notifications, printing, and asynchronous
    work when needed.

Suggested API areas (exact routes can be designed during
implementation):

-   Authentication and current user
-   Tables and QR validation
-   Menu categories and menu items
-   Customer order creation and order lookup
-   Employee order verification and routing
-   Kitchen ticket queues and status updates
-   Bar ticket queues and status updates
-   Ready-to-serve and served actions
-   Bill-out queue and cashier payment
-   Order editing
-   Admin configuration and reports

Use Laravel Sanctum or another explicitly approved authentication
approach for staff interfaces. Customer QR ordering should use a secure
table/session mechanism appropriate to the intended public ordering
flow. Do not assume customers need staff accounts.

Validate every action on the server. Enforce role, station, order state,
and ownership/access rules. Use transactions and concurrency protection
when multiple staff members may update the same order.

## 8. Frontend Architecture and UI Rules

-   Use React functional components and hooks.
-   Use React Router for navigation.
-   Use MUI components and theme tokens for a consistent Material Design
    interface.
-   Use responsive layouts: customer ordering is mobile-first; employee,
    kitchen, bar, and cashier views must work on tablets; admin views
    should support desktop and tablet.
-   Use reusable components for status chips, order cards, item rows,
    quantity controls, dialogs, tables, and navigation.
-   Keep API calls in a dedicated service/API layer, not scattered
    throughout presentation components.
-   Keep feature-specific pages, components, hooks, and API logic
    grouped by feature.
-   Show loading, empty, success, and error states.
-   Prevent duplicate submissions by disabling or guarding actions while
    requests are processing.
-   Make destructive actions confirmable.
-   Use accessible labels, keyboard support where appropriate, and
    adequate touch target sizes.
-   Use Flaticon assets only where appropriate; use MUI icons where no
    licensed Flaticon asset is needed.
-   Do not hardcode menu items, tables, users, order counters, prices,
    or statuses in production screens. Load them from APIs.

### Visual direction from the screenshots

-   Clean, modern restaurant operations UI.
-   Strong visual separation between order states.
-   Clear status labels and counters.
-   Blue as the primary action color; use distinct, consistent status
    colors for New, Preparing/In Kitchen, At Bar, Ready, Bill Out, and
    Completed.
-   Customer interface should be simple, touch-friendly, and
    mobile-first.
-   Kitchen and Bar screens should prioritize legibility, large action
    buttons, order age, table, and item quantities.
-   Employee dashboard should prioritize order counts, recent orders,
    quick navigation, and clear next actions.
-   Cashier screen should prioritize pending bills, totals, and payment
    actions.

Treat screenshot colors as visual guidance, not fixed brand
requirements. Centralize colors and spacing in the MUI theme.

## 9. Real-Time Updates and Printing

The screenshots imply that orders should appear in staff queues
promptly. Prefer Laravel broadcasting with a supported
WebSocket/realtime provider, or implement a clearly documented polling
fallback.

-   Notify Employee when a customer submits an order.
-   Notify Kitchen and Bar when the employee verifies/routes items.
-   Update employee views when Kitchen/Bar items change state.
-   Update Ready to Serve when preparation items become ready.
-   Update Cashier when an order is sent for bill-out.
-   Prevent duplicate notifications and unintended duplicate print attempts.
-   Keep server state authoritative; frontend counters must refresh from
    persisted data.

Printing requirements shown in the screenshots: - Kitchen
receives/prints its incoming ticket once. - Bar receives/prints its
incoming ticket once. - Track print attempts and outcomes. - Provide a
authorized manual retry for failed or uncertain printing without creating
duplicate tickets, warning that duplicate physical copies are possible. -
Confirm printer/device integration requirements before choosing a
browser, network, or local print implementation.

### Automatic Printing and Authorized Manual Retry for Kitchen, Bar, Grilling Area, and Cashier

Kitchen, Bar, and Grilling Area must each be connected to their designated preparation-ticket printer. Cashier must also be connected to a designated receipt printer. Automatically create one dispatch per ticket or paid receipt, with at most one automatic submission attempt. Exactly-once physical printing cannot be guaranteed. An authorized user may manually retry a failed or uncertain attempt after acknowledging that a duplicate copy is possible.

#### Required behavior

- Each station has its own configured printer:
  - Kitchen → Kitchen printer.
  - Bar → Bar printer.
  - Grilling Area → Grilling Area printer.
  - Cashier → Cashier receipt printer.
- When a waiter verifies/routes an order, create the relevant station tickets and automatically submit each newly created ticket to its assigned printer.
- After successful payment, automatically print the customer receipt at the Cashier printer. The receipt must include the restaurant details, receipt number, order/table reference, item descriptions and quantities, subtotal, discounts/service charge/tax where configured, total, payment method, amount tendered/change where applicable, payment reference where applicable, cashier, and transaction date/time.
- A mixed order must print separate tickets at the relevant stations. For example, Kitchen items print in Kitchen, drinks print at Bar, and BBQ/grilling items print at Grilling Area.
- Print only newly created preparation tickets at Kitchen, Bar, and Grilling Area. Do not print the entire customer order at every preparation station.
- Automatically dispatch one customer receipt at Cashier only after payment has been successfully recorded. An authorized manual retry may produce an additional copy. Do not print a paid receipt for a failed, pending, or declined payment.
- Every preparation ticket and cashier receipt must have a unique, immutable identifier and a unique print-dispatch record.
- Enforce one dispatch per ticket or receipt in the backend and database. Duplicate requests, refreshes, repeated events, network retries, or multiple devices must not create another automatic attempt.
- Allow an explicitly authorized manual retry for a failed or uncertain attempt, with a duplicate-copy warning, confirmation, reason, idempotency protection, and audit history. Never retry automatically after submission.
- Record the print dispatch state and timestamps, including queued/submitted, acknowledged where supported, failed, and failure details. A printer's acknowledgement may not prove that paper physically printed; label statuses accurately.
- If the printer is offline, unavailable, or a print attempt fails or has an uncertain outcome, flag it as **Print Failed / Needs Attention** and notify an authorized manager. Never automatically resubmit; an authorized user may request a manual retry after acknowledging the duplicate risk.
- Prevent browser refreshes, reconnects, application restarts, event redelivery, and duplicate queue consumers from automatically sending the same attempt again.
- Restrict printer configuration and diagnostic access to authorized Admin/Manager users.
- Keep an audit log of the ticket ID, station, configured printer, dispatch attempt, timestamps, result, and any error details.

#### Printer setup and technical implementation

- Provide an Admin printer settings screen to configure and test the Kitchen, Bar, and Grilling Area printers.
- Confirm the actual printer models, connection type (network, USB through a local print bridge, or supported print server), and deployment environment before selecting the printing integration.
- Do not assume a normal browser print dialog can silently print to a specific receipt printer. Use a supported local print agent, network print service, or print-server integration appropriate to the confirmed hardware.
- Keep printer credentials and connection details on the server or trusted local print agent; never expose secrets in React.
- Use a durable print queue/outbox and a worker to dispatch each ticket. Enforce the unique one-time dispatch constraint transactionally when the ticket is created.
- The print worker must not automatically retry after an attempt is submitted. If delivery outcome is uncertain, mark it for attention; only an authorized manual retry may create a new attempt.
- Add automated tests proving that repeated events, duplicate API requests, worker restarts, and browser refreshes do not create a second print dispatch.

#### Required printer-related screens

1. Admin printer configuration for Kitchen, Bar, and Grilling Area.
2. Printer connection/test status.
3. Station ticket print status, including Print Failed / Needs Attention.
4. Manager-visible print failure alerts and audit history.

## 10. Business Rules and Data Integrity

1.  The backend is the source of truth for prices, totals, order status,
    permissions, and routing.
2.  A customer order can contain Kitchen items, Bar items, or both.
3.  Route each item using its configured preparation destination.
4.  Kitchen, Bar, and Grilling Area progress must be independent.
5.  An order is ready to serve only according to the configured
    readiness rule. The default should require all active preparation
    items to be ready.
6.  Track serving at item/ticket level so partial service can be
    represented accurately if enabled.
7.  Bill-out is a distinct step from preparation and serving.
8.  Completed means the payment/order completion workflow has succeeded.
9.  Editing must preserve audit history and historical price snapshots.
10. Service charge (the screenshot example shows 10%) must be
    configurable; do not hardcode 10%.
11. Currency and formatting must be configurable. The screenshots use
    Philippine peso (₱) examples, but currency should be a restaurant
    setting.
12. Use database transactions for order creation, item changes, routing,
    and payment recording.
13. Protect against duplicate order submissions and duplicate payment
    requests using idempotency or equivalent request protection.
14. Use timestamps consistently and display elapsed time in the
    restaurant's configured timezone.
15. Do not allow unauthorized users to change station statuses or
    process payments.

## 11. Testing Requirements

Create automated tests for at least:

### Customer ordering

-   Valid table QR opens the correct table.
-   Revoked/invalid QR is rejected.
-   Customer can browse menu and submit an order.
-   Server calculates totals and service charge.
-   Duplicate submission does not create duplicate orders.
-   Items are assigned to the correct preparation destination.

### Employee

-   Employee can view and verify permitted orders.
-   Verification creates the correct Kitchen and/or Bar tickets.
-   Mixed food/drink order is split correctly.
-   Unauthorized role cannot verify or edit orders.
-   Editing recalculates totals and records an audit history.

### Kitchen and Bar

-   Kitchen sees only Kitchen tickets/items.
-   Bar sees only Bar tickets/items.
-   Valid New → Preparing → Ready transitions work.
-   Invalid transitions are rejected.
-   Repeated actions do not duplicate status history or print jobs.

### Ready to Serve

-   Ready items appear in the employee view.
-   Served action records actor and timestamp.
-   Not-ready items cannot be marked served unless an explicitly
    supported partial-serving rule allows it.

### Cashier

-   Only authorized cashier users can process payment.
-   Bill-out queue includes eligible orders.
-   Successful payment marks the bill paid and order completed according
    to the defined workflow.
-   Failed payment does not complete the order.
-   Duplicate payment requests are safely handled.

### Admin employee attendance monitoring
- Authorized admins/managers can view attendance records and employee attendance history.
- Employees cannot view other employees' attendance records.
- Attendance dashboard reflects Time In and Time Out events.
- Active sessions show elapsed duration without being treated as completed shifts.
- Attendance filters return the correct employee/date/status records.
- Attendance corrections require permission and a reason, preserve original events, and create an audit record.
- Unauthorized users cannot export attendance data.

### General

-   Role and station permissions.
-   Concurrent order updates.
-   API validation and error responses.
-   Responsive UI smoke tests for mobile and tablet layouts.

## 12. GitHub Copilot Working Agreement

Before implementing a feature, Copilot should:

1.  Read this instruction file and relevant feature-specific
    instructions.
2.  Inspect the existing project structure and conventions.
3.  Identify the affected frontend, backend, database, and tests.
4.  Explain the implementation plan briefly.
5.  Implement in small, reviewable steps.
6.  Add/update migrations, validation, authorization, API resources, and
    tests as required.
7.  Update API and project documentation.
8.  Report files changed, tests run, assumptions, and remaining
    questions.

Copilot must not:

-   Generate the entire application in one unreviewed change.
-   Put all business logic in controllers or React page components.
-   Trust client-supplied totals, prices, statuses, or role identifiers.
-   Mix Kitchen, Bar, and Grilling Area preparation states into one shared status.
-   Hardcode sample screenshot data into production code.
-   Remove existing functionality without explicit instruction.
-   Add paid dependencies or services without approval.
-   Assume a payment gateway, printer model, tax rule, or legal
    compliance requirement that has not been specified.

## 13. Open Decisions to Confirm Before Production

The screenshots do not fully define these details. Ask the project owner
before implementing final business rules:

-   Can customers place multiple orders for the same table during one
    dining session?
-   Can multiple customers scan the same table QR and add to the same
    table order, or does each scan create a separate order?
-   Is table selection mandatory after QR scan, or should the QR
    automatically identify and lock the table?
-   Can employees create orders manually without a customer QR scan?
-   Can an order be partially served?
-   Can a customer request bill-out before all items are served?
-   Can multiple orders for one table be combined into one bill?
-   Can a bill be split between customers or payment methods?
-   What exact payment methods and payment gateway integrations are
    required?
-   What service charge, tax, discount, and rounding rules apply?
-   Should the table become available immediately after payment, or only
    after staff clears/resets it?
-   Which printer models and printing method are required?
-   Should the system support multiple branches or multiple independent
    restaurant businesses?
-   What are the rules for voids, refunds, cancellations, and
    complimentary items?

Do not treat these unanswered decisions as completed requirements.
Document assumptions and request approval.

## 14. Definition of Done for Each Feature

A feature is complete only when:

-   The UI matches the intended workflow and is responsive.
-   The backend endpoint validates and authorizes the action.
-   Database changes are implemented through migrations.
-   Business logic is in the appropriate service/action layer.
-   Loading, empty, success, and error states are handled.
-   Relevant automated tests pass.
-   No unrelated feature or workflow is broken.
-   Documentation and API examples are updated.
-   The implementation has been reviewed before moving to the next
    feature.


### Admin Employee Attendance Monitoring

The Admin Dashboard must include an **Employee Attendance / Time Records** section for monitoring employee/server Time In and Time Out activity.

#### Admin attendance dashboard

- Display a daily attendance summary, including:
  - Employees currently timed in.
  - Employees who have timed out.
  - Employees who have not yet timed in for the selected day.
  - Late or missing time records only if the restaurant has configured shift schedules and grace-period rules.
- Provide an attendance table with:
  - Employee name and identifier.
  - Role/position.
  - Work date.
  - Time In.
  - Time Out.
  - Attendance/session status (Active, Completed, or Missing Punch).
  - Total recorded duration for completed sessions.
- Allow administrators/managers with the correct permission to filter records by date or date range, employee, role, and session status.
- Allow an authorized administrator/manager to open an employee's attendance history.
- Provide a detail view showing the original time-in/time-out timestamps, who recorded each action, and any approved corrections.
- Support exporting attendance records to CSV only for authorized users.
- Show active sessions clearly so managers can see which employees are currently on duty.
- Refresh the dashboard when a employee times in or times out. Use the project's real-time update approach or a documented polling fallback.

#### Attendance administration and audit

- Only authorized Admin/Manager roles may view employee attendance records. Employees must not be able to view other employees' records.
- Only explicitly authorized roles may correct a missed or incorrect punch.
- Never silently overwrite original attendance events. Store corrections with the original values, corrected values, reason, administrator identity, and correction timestamp.
- Calculate work duration from server-recorded timestamps. Do not treat an active session as a completed shift; display its elapsed duration separately.
- Use the restaurant's configured timezone for display and reporting, while storing timestamps consistently in the database.
- Do not infer lateness, absence, overtime, or payroll amounts unless shift schedules, break rules, and the relevant policies have been explicitly configured.
- Attendance records are for employee monitoring and operational visibility; do not automatically use them to calculate payroll unless a separate approved payroll requirement is added.

#### Admin attendance screens

1. Attendance overview with daily summary cards.
2. Employee attendance list with filters.
3. Employee attendance history/detail.
4. Authorized attendance correction screen with mandatory reason and audit trail.
5. Attendance CSV export action for authorized users.




## 15. Menu and Order Management Based on the Supplied Cansi House 3 Menus

Use the supplied Cansi House 3 menu images as the reference for the menu structure, item naming, prices, category grouping, descriptions, meal choices, and presentation. The images are sample menu source material, not a reason to hardcode menu content into React components. Build an Admin-managed menu catalog so staff can maintain the menu without code changes.

### 15.1 Menu categories represented in the supplied menus

Create configurable menu categories and allow categories to be ordered, activated/deactivated, and assigned images. The supplied menu references include:

- Breakfast Meals
- Appetizers
- Chicken Rice Meals
- Pork & Fish Rice Meals
- A La Carte Favorites
- Pasta
- Noodles
- Vegetables
- Sinigang
- Specialties
- Nilaga
- Kadyos Baboy Langka (KBL)
- Batchoy
- Beverage Menu
- Bottled Softdrinks
- Canned Drinks
- Alcoholic Drinks
- Pitchers
- Grilling Station

Categories can be nested or grouped for display (for example, Beverage Menu with Bottled Softdrinks, Canned Drinks, Alcoholic Drinks, and Pitchers). Admin users must be able to add, rename, reorder, hide, and archive categories.

### 15.2 Menu item data

Each menu item should support:

- Item name and optional menu code (examples shown include A1–A9, L1–L10, M1–M16).
- Category and optional subcategory.
- Description.
- Current selling price in Philippine pesos (PHP), stored as a decimal amount.
- Optional food image.
- Active/inactive and available/unavailable status.
- Optional availability schedule (specific days and time ranges).
- Preparation destination: Kitchen, Bar, or Grilling Area.
- Optional featured / must-try flag.
- Optional sort/display order.
- Optional item-level notes or preparation instructions.
- Optional stock availability or inventory link.
- Effective date / price history where price changes need an audit trail.

The menu item code is a display/reference code, not the database primary key. Do not assume every item has a code.

### 15.3 Menu item options, variants, and add-ons

Support configurable modifier groups that can be attached to a menu item or a category of items. Each modifier group must support required/optional selection, minimum and maximum selections, and price adjustments.

The supplied menus show examples that require structured choices:

**Chicken Rice Meals**
- Choice of rice: Plain Rice or Garlic Rice.
- Choice of side dish: Buttered Corn & Carrots or Atchara.

**Pork & Fish Rice Meals**
- Choice of rice: Plain Rice or Garlic Rice.
- Choice of side dish: Buttered Corn & Carrots or Atchara.

**Breakfast Meals**
- Choice of egg: Sunny Side Up.
- Extras shown include Egg, Plain Rice, Garlic Rice, Tocino, Chicken Tocino, Chorizo de Cebu, Corned Beef, Bacon, Hungarian, and Boneless Bangus.

**Other menu options**
- Allow optional add-ons and extras with their own prices.
- Allow a customer to select multiple extras where configured.
- Show each selected modifier and its additional price in the cart, order details, kitchen/bar/grilling ticket, and cashier receipt when relevant.
- Snapshot modifier names and prices on the order item so later menu edits do not alter historical orders.

Do not treat a choice as a free-text note when it affects price or kitchen preparation. Store it as a structured modifier selection.

### 15.4 Time-based menu availability

The supplied Pasta menu states that Pasta is served from **2:00 PM to 6:00 PM only**.

Implement menu availability rules that can be configured per category or item:
- Start time and end time.
- Days of week.
- Optional date range or seasonal schedule.
- Restaurant timezone.
- Whether the item is hidden outside its serving window or displayed as unavailable.

For the Pasta category, configure the sample serving window as 2:00 PM–6:00 PM. Do not hardcode this time in frontend logic. The backend must validate availability when an order is submitted, not only when the menu is displayed.

### 15.5 Menu administration screens

Admin/Manager menu management must include:

1. Category list and category editor.
2. Menu item list with search, category filter, availability filter, and active status.
3. Create/edit menu item form.
4. Menu item image upload.
5. Price and price-history management.
6. Preparation destination assignment (Kitchen, Bar, or Grilling Area).
7. Modifier group and option management.
8. Category/item serving schedule management.
9. Featured / Must-Try management.
10. Bulk activate/deactivate and availability management, with confirmation.
11. Menu preview as customers see it on mobile.

Restrict menu price, category, modifier, routing, and availability changes to authorized roles. Log important changes with the user, timestamp, and before/after values.

### 15.6 Customer menu and cart behavior

- Display categories in a mobile-friendly category navigation.
- Show menu item name, image (if available), description, price, code (if available), and availability.
- Clearly mark Featured / Must-Try items.
- Show required choices before Add to Cart can succeed.
- Show modifier price differences before the customer confirms.
- Allow quantity changes and removal in the cart.
- Display item subtotal, modifier charges, order subtotal, configured discounts/service charge/tax, and total.
- Show the preparation destination as an internal routing detail; customer-facing display is optional and should not expose internal station workflow unnecessarily.
- Show items outside their availability window as unavailable or hide them according to the category/item setting.
- Revalidate item availability, price, modifier validity, and quantity on the backend at order submission.
- If a menu item becomes unavailable or its price changes while the customer is ordering, return a clear response and require the customer to review the updated cart before placing the order.

### 15.7 Order item snapshots and station routing

When an order is placed, persist a snapshot of:
- Menu item ID (nullable if the item is later archived, but retain historical record).
- Item code, name, and description at time of order.
- Unit price at time of order.
- Quantity.
- Selected modifiers and their names/prices.
- Item notes.
- Preparation destination at time of order.
- Calculated line total.

Route each order item according to its configured preparation destination:
- Kitchen: regular cooked food, rice meals, soups, noodles, pasta, appetizers, and other items configured for Kitchen.
- Bar: beverages and drinks configured for Bar.
- Grilling Area: BBQ, grilled meats, chicken inasal, liempo, and other menu items configured for Grilling Area.

These are suggested initial assignments based on the menu names and the restaurant's station setup. Admin must be able to assign or change the destination per item; do not rely on keyword matching or hardcoded item names to determine routing. If one meal includes components prepared at different stations, support routing by item/component only if the restaurant explicitly configures that workflow. Otherwise route the complete menu item to one configured station.

### 15.8 Sample menu catalog transcribed from the supplied images

Use the following as initial sample/seed menu data only after the restaurant owner verifies the spelling, prices, and options. Preserve the displayed prices as PHP values. Menu content must remain editable in Admin.

**Pasta** (serving time shown: 2:00 PM–6:00 PM)
- Pinoy Spaghetti — ₱209
- Pinoy Carbonara — ₱229
- Creamy Pesto Pasta — ₱249

**Noodles**
- Sotanghon Guisado — ₱259
- Canton Guisado — ₱259
- Bam-e Guisado — ₱259

**Vegetables**
- Chopsuey — ₱259

**Sinigang**
- Fish Sinigang — ₱350
- Pork Sinigang — ₱350
- Shrimp Sinigang — ₱350

**A La Carte Favorites**
- L1 Classic Pork Sisig with Egg — ₱239
- L2 Classic Orange Chicken — ₱249
- L3 Classic Lemon Chicken — ₱249
- L4 Sweet and Sour Fish — ₱249
- L5 Buffalo Wings — ₱249
- L6 Sweet and Sour Pork — ₱259
- L7 Garlic Boneless Bangus — ₱259
- L8 Baby Back Ribs — ₱279
- L9 Buttered Garlic Shrimp — ₱289
- L10 Sizzling Fish — ₱299

**Chicken Rice Meals**
- M9 Crispy Chicken Fingers — ₱149
- M10 Chicken Inasal – Paa — ₱159
- M11 Chicken Ala King — ₱159
- M12 Chicken Inasal – Pecho Pak — ₱169
- M13 Chicken Tonkatsu — ₱159
- M14 Classic Orange Chicken — ₱159
- M15 Classic Lemon Chicken — ₱159
- M16 Chicken Pesto — ₱179

The supplied poster also shows featured meal examples:
- M11 Chicken Ala King — ₱159
- M16 Pesto Chicken — ₱179
- M13 Chicken Tonkatsu — ₱159
- M9 Crispy Chicken Fingers — ₱149

Verify whether the poster's “Pesto Chicken” and the list's “Chicken Pesto” are the same menu item before consolidating them.

**Pork & Fish Rice Meals**
- M1 Pork BBQ (3 pcs) — ₱139
- M2 Fish Fillet — ₱149
- M3 Pork Tonkatsu — ₱159
- M4 Sweet and Sour Fish — ₱159
- M5 Sweet and Sour Pork — ₱169
- M6 Classic Pork Sisig with Egg — ₱169
- M7 Grilled Pork Belly — ₱199
- M8 Burger Steak (2 pcs) — ₱189

**Specialties**
- Cansi Solo — ₱220
- Cansi My Love — ₱320
- Cansi Barkada — ₱420

**Nilaga**
- Nilaga Kasudlan — ₱130
- Nilaga Mix — ₱150

**Other dishes**
- Kadyos Baboy Langka (KBL) — ₱150
- Batchoy — ₱100

**Appetizers**
- A1 Salted Egg Salad with Onions and Tomatoes — ₱129
- A2 Veggie Rolls (8 pcs) — ₱149
- A3 Spicy Chicken Necks — ₱149
- A4 Kawali Bites — ₱179
- A5 Chicharong Bulaklak — ₱179
- A6 Chicken Fingers — ₱199
- A7 Fish and Chips — ₱199
- A8 Lumpia Shanghai (10 pcs) — ₱199
- A9 Fish Civechi — ₱199

**Breakfast Meals**
- Tosilog — ₱109
- Porktapsilog — ₱109
- Chicksilog — ₱109
- Chosilog — ₱109
- Beeftapsilog — ₱129
- Cornsilog — ₱129
- Baconsilog — ₱129
- Hungariansilog — ₱149
- Bangsilog — ₱179
- Sisiglog — ₱169

**Breakfast extras**
- Egg — ₱25
- Plain Rice — ₱25
- Garlic Rice — ₱35
- Tocino — ₱59
- Chicken Tocino — ₱59
- Chorizo de Cebu — ₱59
- Corned Beef — ₱69
- Bacon — ₱69
- Hungarian — ₱89
- Boneless Bangus — ₱119

**Beverages — Bottled Softdrinks**
- Pepsi — ₱35
- Mountain Dew — ₱35
- Coke — ₱35
- Lift — ₱35

**Beverages — Canned Drinks**
- Coke — ₱75
- Coke Zero — ₱75
- Pineapple Juice — ₱70
- Del Monte Fruit Seasons — ₱70
- CALI — ₱55

**Beverages — Alcoholic Drinks**
- San Mig Light — ₱75
- San Mig Apple — ₱75
- Red Horse (in can) — ₱75

**Beverages — Pitchers**
- Citrus Coolers (Tea and Calamansi) — ₱180
- Tropic Orange Coolers (Orange and Lemons) — ₱200
- Cucumber Lemonade (Cucumber) — ₱200
- Tropical Fruits (Watermelon and Oranges) — ₱220

**Grilling Station**
- Inasal Pechopak (Chicken Breast & Wing) — ₱135
- Inasal Paa (Chicken Leg) — ₱125
- Liempo (Grilled Pork Belly) — ₱180
- Pork Tocino — ₱35
- Pork BBQ — ₱35
- Baticulon (Gizzard) — ₱35
- Pork Liver — ₱35
- Isaw (Intestine) — ₱35
- Maskara (Pork Face) — ₱60
- Hotdog — ₱45
- Chorizo Jumbo — ₱35

**Important transcription note:** The breakfast poster appears to list “Chicksilog”; verify the exact spelling with the restaurant owner before importing. The menu images may contain OCR/transcription ambiguity. Do not silently correct uncertain names or treat these sample values as final approved prices.

### 15.9 Menu and order management acceptance tests

- Admin can create, edit, deactivate, reorder, and archive categories and items.
- Admin can set item prices, item codes, images, descriptions, featured flags, and preparation destinations.
- Admin can configure required and optional modifier groups with price adjustments.
- Customer cannot add an item to cart without completing required modifier selections.
- Modifier names and prices are preserved in order snapshots and station tickets.
- Pasta items are unavailable outside the configured 2:00 PM–6:00 PM serving window.
- Backend rejects orders for unavailable items and invalid modifier combinations.
- Menu price changes do not alter existing orders or receipts.
- Kitchen, Bar, and Grilling Area routing follows the saved item preparation destination.
- Admin can preview the menu as it appears on a customer's mobile phone.



### 15.10 Fully Manageable Menu Categories (Admin-Controlled)

Menu categories must be fully manageable through the Admin Dashboard. The category list shown in the customer menu must come from the database/API; do not hardcode category names, category IDs, ordering, or category-to-item mappings in React components or backend business logic.

#### Admin category management

Authorized Admin/Manager users must be able to:

- Create a new category.
- Edit the category name, description, image, and display settings.
- Upload, replace, or remove a category image.
- Set a parent category to support optional nested categories/subcategories.
- Reorder categories using a sort order or drag-and-drop interface.
- Activate or deactivate a category.
- Hide or show a category on the customer-facing menu.
- Archive a category that is no longer used.
- Search and filter categories by name and status.
- Preview how categories appear in the customer mobile menu.

Each category should support, at minimum:

- `id`
- `name`
- `slug` (unique)
- `description` (nullable)
- `image_path` (nullable)
- `parent_id` (nullable, for subcategories)
- `sort_order`
- `is_active`
- `is_visible`
- `created_at`
- `updated_at`
- `deleted_at` (if soft deletes are used)

Use database constraints and validation to prevent duplicate category slugs and invalid parent-child relationships, including circular category nesting.

#### Category and menu item relationship rules

- A category may contain many menu items.
- A menu item must belong to a valid category, unless the product requirements explicitly allow uncategorized items.
- A category may contain subcategories if enabled by Admin.
- Category changes must not delete historical order data.
- When a category is deactivated or hidden, its existing menu items and historical order records must remain intact.
- Prevent deletion of a category that still contains active menu items or subcategories. Guide the administrator to reassign those items/subcategories or archive the category instead.
- If hard deletion is permitted for an unused category, allow it only when no menu items, subcategories, or historical references depend on it. Prefer soft deletion for auditability.
- Changing a category's name, image, visibility, or sort order must not change existing order item snapshots or historical receipts.

#### Customer menu behavior

- Fetch categories dynamically from the backend.
- Display only categories that are active and visible, and that have at least one currently available item, unless Admin enables an option to show empty categories.
- Respect category sort order and parent-child hierarchy.
- Update the customer menu after category changes without requiring a code deployment.
- Handle empty, loading, and error states.
- Do not expose inactive or hidden categories through public menu endpoints.

#### Authorization, validation, and audit

- Only authorized Admin/Manager roles may create, edit, reorder, activate, deactivate, hide, show, archive, or delete categories.
- Validate all category operations on the Laravel backend; frontend restrictions alone are not sufficient.
- Record category changes in the audit log, including the acting user, timestamp, and before/after values for important fields.
- Use database transactions when reassigning items or moving categories to preserve data integrity.

#### Category management acceptance tests

- Admin can create, edit, reorder, activate, deactivate, hide, show, and archive categories.
- Admin can create and manage subcategories when nested categories are enabled.
- Duplicate names/slugs are handled according to the configured uniqueness rule.
- Invalid or circular parent-child relationships are rejected.
- Categories and menu items are loaded dynamically; no supplied sample category is hardcoded into the UI.
- Deactivated/hidden categories do not appear in the public menu.
- Existing orders and receipts remain unchanged after category edits or archival.
- Categories with dependent menu items or subcategories cannot be hard-deleted.
- Unauthorized users cannot manage categories through either the UI or direct API calls.



## 16. Cansi House 3 Brand Color System and UI Theme

Use the supplied Cansi House 3 menu images as the visual reference for the application's brand identity. The application should feel warm, welcoming, premium, and recognizably connected to the restaurant's menus. Use a consistent brand palette across the customer menu, waiter mobile interface, Kitchen, Bar, Grilling Area, Cashier, and Admin Dashboard.

### 16.1 Brand color palette

Use these approximate design tokens sampled/inferred from the supplied menu artwork. Treat them as the starting palette and keep the values centralized so they can be adjusted later.

| Token | Hex | Intended use |
|---|---|---|
| `brand-burgundy` | `#8F1018` | Primary brand color, primary buttons, active navigation, important highlights |
| `brand-deep-red` | `#5B0B10` | Dark red surfaces, headers, emphasis |
| `brand-gold` | `#F2B91B` | Accent color, highlights, selected states, decorative separators |
| `brand-warm-gold` | `#D99A16` | Borders, secondary accents, hover details |
| `brand-cream` | `#FFF4D8` | Main warm background and menu surfaces |
| `brand-ivory` | `#FFFDF5` | Cards, panels, forms, readable content surfaces |
| `brand-dark-brown` | `#321A12` | Primary text on light surfaces and dark themed sections |
| `brand-wood-brown` | `#542B19` | Optional section backgrounds and warm visual accents |
| `brand-leaf-green` | `#176B36` | Small natural accent, selected category details, positive/available indicators where appropriate |
| `neutral-border` | `#E7D8B7` | Dividers, input borders, card outlines |

### 16.2 Theme and usage rules

- Use burgundy as the primary action and brand color, with gold as the supporting accent.
- Use warm cream and ivory for most page backgrounds, menu panels, cards, and content areas.
- Use dark brown for text on light backgrounds to create a warmer brand feel than pure black.
- Use deep red or dark brown for selected dark headers, navigation areas, and premium promotional sections.
- Use leaf green sparingly as a secondary accent inspired by the leaves in the menu artwork. Do not let green compete with the burgundy/gold brand identity.
- Maintain sufficient text contrast and accessible focus, hover, disabled, and selected states. Never use gold text on a cream background for important content.
- Use neutral surfaces for operational screens where staff need to scan many orders quickly. Brand colors should identify the product without reducing readability.
- Do not use gradients, shadows, decorative textures, or ornamental borders excessively. The menu artwork is richly decorated; the application UI should translate its colors into a clean, modern Material Design interface rather than copying the poster decoration.
- Keep status colors semantically distinct from brand colors: for example, use accessible green for success/ready, amber for pending/preparing attention, and red for errors/cancelled. Do not rely on color alone; always include a status label or icon.
- Apply the same design tokens consistently across all roles and screen sizes.

### 16.3 Role-specific application styling

- **Customer menu:** Use cream/ivory backgrounds, burgundy category headings and primary Add to Cart / Place Order buttons, gold price accents, and restrained food photography. Keep menu browsing clean and mobile-friendly.
- **Waiter / Server:** Use a compact mobile-first layout with ivory cards, burgundy primary actions, gold highlights for important order information, and clear high-contrast order statuses.
- **Kitchen:** Use a neutral light workspace with burgundy section headers and clear status indicators. Keep order cards and preparation actions highly readable on tablet and mobile.
- **Bar:** Follow the Kitchen operational layout, with the same shared brand tokens and a subtle station-specific accent if needed.
- **Grilling Area:** Follow the same operational layout; use a restrained warm-gold or flame-inspired accent to distinguish grilling tickets without changing the shared brand identity.
- **Cashier:** Use ivory/light surfaces, burgundy payment actions, gold total emphasis, and clear payment/receipt status indicators.
- **Admin Dashboard:** Use a professional light Material Design layout with burgundy navigation/active states, gold highlights, warm neutral surfaces, and restrained green accents.

### 16.4 Material UI implementation

- Implement the palette as centralized MUI theme tokens using `createTheme` and `ThemeProvider`.
- Define semantic palette values such as `primary`, `secondary`, `background`, `surface`, `text`, `success`, `warning`, and `error`.
- Use CSS variables or a shared theme module so colors are not hardcoded throughout components.
- Keep typography, spacing, border radius, elevation, and component variants consistent with Material Design.
- Use the same shared theme in all React applications or role-specific layouts.
- Support responsive layouts without changing the brand palette between mobile, tablet, and desktop.
- If a dark mode is added later, derive it from the same brand palette and verify contrast independently.

### 16.5 Brand theme acceptance tests

- All role interfaces use the shared Cansi House 3 theme tokens.
- Primary actions consistently use burgundy.
- Gold is used as an accent and never compromises text readability.
- Main content surfaces use warm cream/ivory or accessible neutral alternatives.
- Operational order status remains immediately understandable and is not communicated by color alone.
- No page introduces unrelated colors or a different visual identity without approval.
- Theme colors are centrally configurable and can be updated without editing every component.
