# GitHub Copilot Task: Configurable Zone Percentage Charge

## Objective

Add a configurable percentage charge to each dining zone and include that
charge in the bill total. Example: a table in the “Air-conditioned Room” zone
has a configured rate of 5%; a bill with a ₱1,000 chargeable base gets a ₱50
zone charge and a ₱1,050 total.

Before coding, read `.github/copilot-instructions.md`,
`docs/order-lifecycle.md`, `docs/database-design.md`, and `docs/api.md`. Current
zone records have a name, sort order, and active flag. Current billing records
have a `service_charge` field, but the lifecycle docs say no service charge is
currently added. Inspect all bill, discount, payment, receipt, report, and
customer/staff total calculations so the change is consistent and server-led.

## Requirements

- Add a configurable percentage field to each zone, editable in the existing
  Zones admin interface. Label it clearly, allow `0` to disable it, and
  validate a sensible bounded decimal percentage (maximum 100%). Preserve
  current zones as 0% through a safe migration.
- Derive the applicable zone from the bill's dining table on the server. Never
  accept a client-provided zone, percentage, charge amount, or total as
  authoritative.
- Calculate and persist the zone charge when a bill is created, using integer
  minor currency units and the repository's rounding conventions. For the
  5% example, a ₱1,000 chargeable base produces ₱50.00. Define and document
  whether the percentage applies before or after an approved discount; use the
  discounted subtotal as the chargeable base unless an existing confirmed
  business rule says otherwise. Do not apply the percentage to itself.
- Keep the rate and computed amount as a bill snapshot. Later zone edits must
  affect new bills only, not bills already issued or paid. Ensure approved
  discounts and recalculations use the bill's snapshotted rate consistently.
- Display the rate and charge amount in bill review, cashier payment, payment
  confirmation, receipt snapshot/print data, and relevant reports. Clearly
  distinguish subtotal, discount, zone charge, and final total.
- Ensure cash tender/change and payment validation use the final total. A
  pending/failed payment must not create a paid receipt. Avoid duplicate
  charging across repeated requests, refreshes, bill-out, or payment retries.
- Keep the charge field/API naming clear. If reusing `service_charge`, expose
  and document that it represents the zone percentage charge; otherwise add a
  dedicated field and update bill/receipt/report contracts accordingly. Do not
  silently combine it with an unrelated restaurant-wide service charge.
- Record zone percentage changes in the existing audit trail with before and
  after values. Restrict editing using the existing `tables.manage`
  permission.
- Update API docs, database design, and order lifecycle documentation to
  describe the configured rate, base, rounding, snapshot behavior, and total
  formula. Resolve the existing “no service charge” statement.

## Acceptance criteria

1. A manager/admin can set a zone rate such as 5%; invalid negative values,
   values above 100%, malformed values, and unauthorized updates are rejected.
2. A 0% zone adds 0.00. A 5% zone applied to a ₱1,000 chargeable base adds
   ₱50.00 and results in a ₱1,050.00 total.
3. Fractional cent results follow a documented, deterministic rounding rule.
4. Tables in different zones receive the correct rate based on server-side
   table/zone relationships, including when multiple zones are configured.
5. An existing bill keeps its original rate and charge after its zone is
   changed; a new bill uses the new rate.
6. Discounts, totals, cashier due/tender/change, receipt contents, and reports
   all agree with the same persisted bill calculation.
7. Repeated bill/payment requests do not add the charge more than once, and
   no client input can understate or override it.
8. Add or update automated tests for rate validation and authorization,
   calculation and rounding, zone resolution, snapshot stability, discount
   interaction, payment totals, receipt data, and idempotency.

## Delivery

Implement the migration, API validation, backend billing calculation, admin
zone form, bill/cashier/receipt/report displays, documentation, and tests.
Finish with a summary of the formula and rounding rule, migration/setup steps,
files changed, and test results. Do not modify existing bill snapshots as part
of the migration.
