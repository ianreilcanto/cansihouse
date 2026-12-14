# GitHub Copilot Task: Table Transfer and Party Merge

## Status and objective

**Not implemented.** Allow an authorized waiter or cashier to move a party
and its orders to another table, or merge it with a party already at that
table. Release the original table for the next party without losing order,
billing, preparation, or audit history.

Before coding, read `.github/copilot-instructions.md`, `docs/order-lifecycle.md`,
`docs/database-design.md`, and `docs/api.md`. Inspect the current customer
access, ordering, preparation, billing, payment, printing, and reporting
flows before choosing a data model.

## Owner-confirmed rules

1. A party can move to an empty table or merge with a party at an occupied
   table. A table with an open session but no order is also an eligible
   destination, subject to the existing availability and access rules.
2. After transfer, release the original table for a new party. Revoke the
   moving party's old customer access; customers must scan the destination
   table QR to access the moved or merged order.
3. Transfers to an empty table are allowed after bill-out. Keep an issued
   bill's existing zone rate and charge in this case.
4. If either order in a merge is billed out, wait until all active items in
   both orders have been served before merging into a bill.
5. For a merge involving a bill, recalculate the combined bill using the
   destination table's current zone rate. Remove existing discounts and
   require a new discount request if a discount is desired. Preserve the
   discount requests, decisions and reasons in the audit history.
6. If both orders already have bills, combine them into one bill and retain
   an audit trail. Keep the original orders and bills individually traceable;
   do not delete or silently overwrite their history.

## Required implementation

- Add a responsive transfer action for waiters and cashiers. Show source and
  destination, whether the destination has a party, and any billing, zone
  charge and discount consequences before confirmation. Show loading,
  success, error and conflict states; guard against duplicate submissions.
- Enforce authorization, active attendance, valid table and order states,
  and destination eligibility on the server. Never trust client-supplied
  prices, totals, rates or status. Do not allow a paid/completed order to be
  changed through this workflow.
- Make the transfer or merge atomic. Use a consistent locking order and
  concurrency/version checks for tables, sessions, orders, bills, discounts
  and payments. Protect retries and lost responses with idempotency; a retry
  must not move or reset a newly opened party.
- Preserve the original order identities, item and modifier snapshots,
  batches, preparation tickets, status histories, waiter assignments and
  print-dispatch records. Design migrations that retain the integrity of
  table, session, customer and order relationships; do not disable foreign
  keys as a workaround.
- Ensure customer and staff ordering, live station queues, ready-to-serve,
  cashier screens and reports show the correct current table and complete
  merged party. Existing customer credentials must not grant access to the
  next party at the released table. Preserve destination-party access unless
  the confirmed rules or security constraints require otherwise.
- Preserve immutable preparation print snapshots and do not automatically
  reprint tickets. Clearly warn staff that previously printed tickets can show
  the old table; follow the existing authorized manual retry policy.
- Support combined billing and cash settlement across the preserved original
  orders. Prevent stale bill versions and payment requests from charging a
  superseded amount. Keep receipt, payment, totals and reports consistent;
  failed or pending payments must not create paid receipts or complete orders.
- Audit the actor, time, source and destination, affected orders and bills,
  before/after totals, zone rate and removed discounts. Preserve prior
  financial snapshots and the relationship between original and combined
  bills.
- Update `docs/order-lifecycle.md`, `docs/database-design.md` and `docs/api.md`
  only to describe behavior actually delivered. Document migration and
  rollback limitations.

## Design and clarification before implementation

The current schema links one shared order to a dining session and uses
composite foreign keys to bind orders, customers, batches and tickets to
their original records. The cash payment service currently requires exactly
one linked order. A safe implementation must redesign the relevant
relationships and workflows rather than simply changing table IDs.

Confirm unresolved details with the owner rather than inventing rules,
including how the surviving combined bill number is chosen and how the
other original bill is marked while remaining traceable. Confirm any
exceptional handling for inaccessible QR codes, legacy records and
unavailable destinations.

## Acceptance criteria

1. Authorized, timed-in waiters and cashiers can transfer an active party to
   an eligible empty table; unauthorized or off-duty attempts are rejected.
2. The original table can be opened for a new party, the moved party appears
   at the destination, old customer credentials cannot access either party,
   and a scan of the destination QR grants the intended access.
3. Parties at two tables can be merged while their original orders, items,
   ticket histories and bills remain individually traceable.
4. A billed order moved to an empty table retains its issued zone rate and
   charge. For a billed merge, all active items must be served, the
   destination's current zone rate applies, and previous discounts are
   removed with their histories preserved.
5. A merge of two billed parties yields one payable combined bill without
   losing either original bill's history. A new approved discount, final
   total, cash tender/change, receipt and reports agree.
6. Transfers, merges, bill-out and payment racing each other cannot duplicate
   charges, lose orders or release the wrong session. Repeating a request or
   retrying after an uncertain response is safe, including after a new party
   opens the original table.
7. Preparation queues show the destination table without changing immutable
   ticket snapshots or causing automatic duplicate printing.
8. Add focused automated tests for authorization, empty and occupied
   destinations, customer isolation, state restrictions, zone rates,
   discounts, billing, payment, audit history, rollback, idempotency and
   concurrency. Verify responsive cashier and waiter flows.

## Delivery

Implement the necessary schema, services, API, UI, tests and documentation in
reviewable steps. Report migration/setup requirements, test results,
assumptions and outstanding decisions. Do not present this feature as
implemented until the full workflow is verified.
