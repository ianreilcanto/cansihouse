# Order lifecycle and station routing

## Status

QR table assignment, customer ordering, station preparation, serving,
bill-out, discount review and cash settlement are implemented with customer
and staff screens. Ordering is disabled by default and requires the ordering
migrations, operational permissions and `ORDERING_ENABLED=true`. It
incorporates the owner's confirmed choices:

- Scanning assigns the QR-identified table; customers share one table order.
- Additions after preparation starts form new batches for staff verification.
- Partial serving is allowed. Bill-out is allowed only after all active items
  have been served.
- Edits to verified items are disallowed for now.
- Successful cash payment automatically ends the dining session and releases
  the table for the next party.
- A customer with a valid QR session for the table can access its shared
  order, subject to the security and lifecycle boundaries below.

Prices include tax and no service charge is added. GCash is disabled.
The item cancellation rule below is approved; other cancellation/refund
rules and several details of manager exceptions remain undecided.

## Overall flow

```text
QR scan → assign table → submit batch → staff verifies/routes
                                          ↓
              Kitchen / Bar / Grilling independent queues
                                          ↓
                    serve ready items (partial allowed)
                                          ↓
          all active items served → bill-out → successful payment
                                          ↓
                    completed → session ends → table available
```

New batches can enter the shared order before bill-out and go through
verification and station queues independently. They do not restart already
prepared or served items. What happens when a customer adds items after a
bill-out request is **TBD**; reject that action until a safe reopen/cancel
bill workflow is approved.

## Table and shared-order access

1. Exchange an active table QR token for a customer session. The first scan
   automatically opens an available table; later scans join the unpaid dining
   session. The browser cannot select another table by submitting an ID.
2. Customers with valid sessions for the same table and current
   dining session can view and add to that dining session's shared order.
   The backend checks table, session, expiry, revocation and order linkage on
   every request. Order IDs are never sufficient authorization.
3. Use a distinct dining-session boundary, separate from individual customer
   credentials. When payment ends the session or staff reset the table,
   invalidate or sever the old customer sessions' access to future sessions.
   Do not allow old session credentials to read a later party's order.
4. The table QR may be photographed and reused outside the restaurant.
   Anyone holding the QR, including a photo, can join and view or add to the
   shared order. There is no individual access approval. Waiters should verify
   the order at the table before routing it. An authorized staff member may
   end an abandoned session.
   The owner chose expiry after successful payment, not bill-out. This is
   implemented in the cash payment path.

Serialize shared-order creation against the dining table/dining session so
concurrent first submissions cannot create competing open orders. Subsequent
submissions lock or version-check the same order. Resolve table and prices on
the server; never trust browser-supplied table IDs, prices or totals.

## Submissions and verification

Each customer submission is a separate **batch** belonging to the shared
order. Give the batch a durable ID, creator/session reference, submission
time, status and idempotency key. A repeat with the same key and payload
returns the original result; reuse with different content is rejected.

1. Validate active menu items, schedules, quantities, modifier selections and
   current prices. If price or availability changed, return a conflict and
   require cart review.
2. In one transaction, append new item and modifier snapshots to the shared
   order, recalculate totals under the approved pricing rules and record the
   batch as awaiting verification. Preserve historical snapshots.
3. Staff view and verify the pending batch. Before verification, an authorized
   staff member may adjust quantity and notes; routing follows the item's saved
   menu station. Staff may add menu items as a new batch before bill-out.
4. Verify the batch transactionally. Group its items by their **saved
   preparation destination** and create only the relevant Kitchen, Bar and/or
   Grilling tickets. A batch with two destinations creates two tickets; an
   addition later creates new tickets only for that addition.
5. Create one durable logical print dispatch per ticket in the same
   transaction. Never resend an automatic attempt after submission. A
   physical printing and manual retry are not yet implemented; see
   [printer-architecture.md](printer-architecture.md).
6. Prevent repeated or concurrent verification of the same batch from
   creating duplicate tickets or print dispatches. Notify stations after
   commit; polling may be used until a real-time transport is selected.

Timed-in waiters with `orders.manage` and cashiers with
`cashier.orders.manage` can open an eligible table for a party and create the
first shared order without a customer using a phone. Opening retains the
existing checks, including an active table QR. On an open, unpaid table,
waiter-entered batches await verification; cashier-entered batches are
verified and routed in the same transaction. Customer and other staff batches
are unchanged. Idempotent retries use the original dining-session ID, payload
and key, even after payment or session closure. Cashiers do not gain waiter
bill-out access.

The first user with the server role who explicitly verifies a batch becomes
the order's assigned waiter. The assignment is retained if later batches are
verified by other waiters or the assigned user's role changes. Automatic
cashier verification does not assign a waiter, including for a user with
both cashier and server roles. Existing orders are not backfilled.

## Item and station states

The order-level status does not replace item and ticket state. For each
active item or ticket line, use:

```text
awaiting_verification → preparing → ready → served
```

`awaiting_verification` has not yet been sent. Newly routed work enters
`preparing` immediately when the batch is verified. Existing `new` tickets
are not migrated and can still be started. Station users mark their own
preparing items ready independently. Authorized waiters and cashiers can also
mark preparing items ready and ready items served in Order Progress. Station
queue permissions remain unchanged: no station can see or change another
station's ticket items. Existing `new` items still require a station to start
them before they can be marked ready.

Ticket-level state summarizes its lines: `new` when all are new, `ready`
when all are ready or served, `served` when all are served, and `preparing`
otherwise. The queue displays each line's actual state, including mixed
states. A ticket's immutable print snapshot remains unchanged after dispatch.
Ticket lines cancelled by the cashier remain visible in the station's
Cancelled tab until the dining session is reset. Cancelled lines do not count
as served or toward preparation totals; their original snapshots remain intact.

Users with the cashier role and `payments.process` may cancel an entire `new`
or `preparing` item line before bill-out, with a reason and the
current order version. Pending, ready, served and paid lines cannot be
cancelled through this action. The server records the actor, reason and status
history, and removes the line's amount from the order total. An order with no
active lines becomes `cancelled`; the dining session remains open until staff
reset the table. Discounts, service charges or taxes on an order prevent this
action until their reconciliation is separately supported. Restricted non-admin
users must be timed in.

Waiter and cashier progress views poll every 10 seconds rather than using
instant broadcasts, show item and station progress, and use the configured
restaurant timezone. Station and
cashier print dispatches are queued only; physical printing is not implemented.

## Serving and order status

An authorized server may serve selected **ready** lines while other lines are
still awaiting verification or preparation. Record the actor and timestamp
for every served line. A not-ready line cannot be served by the ordinary
serve action. Any exceptional correction requires the manager workflow below.

The following order statuses are a proposed server-side summary, calculated
under the order lock from persisted batches and active item states. They are
not the station queue state:

| Status | Meaning |
|---|---|
| `new` | No batch has been sent to preparation; active items await verification. |
| `in_progress` | At least one batch has been sent, but the readiness or served conditions below are not met; new unverified batches can coexist with earlier tickets. |
| `ready_to_serve` | At least one active item is ready, all other active items are ready or served, and no active item awaits verification or preparation. |
| `served` | Every active item is served, with at least one active item. |
| `bill_out` | An eligible order has been sent to the cashier and remains in the billing workflow. |
| `completed` | Successful payment and completion have been recorded. |
| `cancelled` | All item lines were cancelled before billing; the session remains open until staff reset it. |

Within the pre-billing lifecycle, adding a new batch after `ready_to_serve`
or `served` moves the summary back to `in_progress`, while preserving the
earlier lines' states and histories. The employee Ready to Serve queue must
show individual ready lines even if the overall order is `in_progress`.
Counters such as New, Kitchen, Bar and Ready are derived from persisted
batches/lines and may overlap; do not infer them solely from the summary.
An order with no active items must not automatically become served or paid.

## Editing and manager exceptions

- Staff may edit only when their explicit permissions and the approved
  state-specific rules allow it. Recalculate amounts on the server.
- Edits to verified items, including manager exceptions, are disabled for
  now. Any future exception requires separately approved reconciliation rules.
- Preserve original item, modifier and ticket snapshots and all station
  transitions. Do not mutate a printed ticket or silently turn served work
  back into unserved work. Any new preparation must be represented by
  separately traceable work and follow the print-dispatch policy.
- Cashier cancellation of new or preparing lines is limited as described
  above; other changes and exceptions for verified, ready, served or paid
  items remain **TBD**. Paid items must not be changed through ordinary editing.

## Bill-out, payment and reset

1. Under the order lock, verify all active items are served and no active
   batch is awaiting verification. Cancelled lines are excluded from billing
   and paid receipt items. An authorized staff member requests bill-out;
   restricted non-admins must be timed in. Persist the bill snapshot and state transition.
2. The cashier reviews the bill and may accept one full cash payment with
   change. GCash is disabled. A cashier may request one fixed or percentage
   discount with a reason; a different authorized reviewer approves or rejects
   it. Restricted non-admin reviewers must be timed in. A pending request is
   cancelled if payment completes first.
3. Record payment idempotently and transactionally. A pending, failed or
   unconfirmed payment does not complete the order or create a paid receipt.
   A successful payment completes the order and creates the receipt and its
   print dispatch in the same transaction.
4. Successful cash payment ends the dining session, revokes its customer
   credentials, and releases the table in the same transaction. The next
   party opens a new session by scanning the QR or through staff ordering.
   Inactive tables and tables unavailable for other reasons remain unavailable.
   Staff can still manually end abandoned sessions.

## Schema and implementation impact

The dining-session boundary, batch/submission records and links from items and
station tickets to batches support the shared-order workflow. Existing legacy
orders without a dining-session link are not inferred from their table and
cannot be settled through this cash workflow.

Every mutating action must enforce permissions, attendance where applicable,
state transitions and optimistic/pessimistic concurrency. Record status and
edit histories with actor and time. Apply the attendance middleware to
restricted operational routes; it is not automatically attached to future
endpoints.

## Acceptance scenarios

- Two customers submit concurrently for the same dining session: one shared
  order, two distinct batches, no duplicate submissions.
- Kitchen and Bar items advance independently; Grilling sees only Grilling
  items. Repeating verification creates no extra ticket or dispatch.
- A ready item can be served while another is preparing. The order cannot
  enter bill-out until all active items, including later additions, are served.
- Adding a new batch to a served order restores `in_progress` without
  changing previously served lines or reprinting their tickets.
- Invalid transitions, off-duty restricted actions and unauthorized station
  or manager overrides are rejected. Approved manager exceptions preserve
  the original ticket and audit history.
- Failed or pending payments do not complete the order, end the dining session,
  release the table, or print a paid receipt. Successful cash payment does.
- A customer session from a previous dining session cannot access the next
  party's order. Validate the selected mitigation for reuse of old QR images.
