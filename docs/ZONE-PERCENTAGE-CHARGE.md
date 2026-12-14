# Zone Percentage Charge Feature

## Overview

The zone percentage charge feature allows restaurants to apply a configurable percentage-based surcharge to orders based on the dining table's zone. For example, a 5% charge might be applied for AC rooms while outdoor tables have no charge.

## Database Schema

### table_zones

Added column:
- `percentage_charge` (DECIMAL 7,4) - The percentage rate (0-100) applied to this zone's orders

Constraint: `0 <= percentage_charge <= 100`

### bills

Added columns:
- `zone_charge` (DECIMAL 10,2) - The calculated charge amount in minor currency units (cents)
- `zone_percentage_rate` (DECIMAL 7,4) - Snapshot of the percentage rate at time of bill creation

Both values are immutable after bill creation to maintain audit and compliance.

## Calculation Logic

The zone charge is calculated at bill-out time (when an order is sent to the cashier):

```
zone_charge = round((subtotal - discount) * zone_percentage_rate / 100)
```

**Important**: The zone charge is applied to the **discounted subtotal**, not the original subtotal. If a 20% discount is applied, the zone charge reduces proportionally.

### Rounding

Rounding uses banker's rounding (round half to even) via integer arithmetic to avoid floating-point precision issues:

```php
$charge = intdiv($subtotal * $zonePercentageRate + 5000, 10000);
```

Where:
- `$subtotal` and `$charge` are in minor currency units (cents for PHP)
- `$zonePercentageRate` is the decimal percentage (e.g., 5.0000 for 5%)
- `5000` offset implements banker's rounding
- Result is in cents

## Bill Calculation Formula

```
total = (subtotal - discount) + zone_charge
```

The zone charge is a fixed amount added to the discounted subtotal. It does NOT affect the discount calculation or service charge calculations.

## Admin Configuration

In the Admin Dashboard, open **Zones**, then add or edit a zone and enter
its **Zone charge (%)**. Enter 0 to disable the charge. The form accepts
rates from 0 to 100 with up to two decimal places.

Administrators can set the percentage charge per zone via the API:

```http
PATCH /api/v1/admin/table-zones/{zone}
Content-Type: application/json

{
  "percentage_charge": "5.50"
}
```

Validation:
- Decimal with up to 4 decimal places
- Range: 0 to 100 (inclusive)
- Returns HTTP 422 Unprocessable Entity for invalid values

## Implementation Details

### OrderLifecycle Service

The `billOut()` method is responsible for:
1. Fetching the dining table and its zone
2. Retrieving the zone's current percentage_charge
3. Calculating zone_charge = round((subtotal - discount) * percentage / 100)
4. Persisting both zone_charge and zone_percentage_rate to the bills table
5. Including zone_charge in the total calculation

The percentage_rate is **snapshotted** at bill creation time. Future edits to the zone's percentage_charge do NOT affect already-issued bills.

### CashBilling Service

The `decide()` method (discount approval):
- Recalculates zone_charge after a discount is approved
- Uses the same formula: zone_charge = round((new_subtotal - discount) * zone_percentage_rate / 100)

The `pay()` method (payment recording):
- Validates that the bill formula is correct: `total == (subtotal - discount) + zone_charge`
- Includes zone_percentage_rate and zone_charge in receipt snapshots
- Prevents payment if the formula doesn't balance

### Restaurant Settings

The zone percentage charge is entirely configurable per zone. There is no hardcoded charge or default rate - each zone can have its own rate from 0% to 100%.

## Example Workflow

1. **Customer places order**
   - Meal 1: ₱1000.00 (Kitchen)
   - Total subtotal: ₱1000.00

2. **Order sent to bill-out**
   - Zone: "AC Room" with 5% charge
   - zone_charge = round(1000 * 5 / 100) = ₱50.00
   - Total: ₱1000.00 + ₱50.00 = ₱1050.00

3. **Manager approves 10% discount**
   - Discounted subtotal: ₱1000.00 - ₱100.00 = ₱900.00
   - zone_charge recalculated = round(900 * 5 / 100) = ₱45.00
   - New total: ₱900.00 + ₱45.00 = ₱945.00

4. **Cashier records cash payment**
   - Payment amount: ₱945.00
   - Validation passes: 945 == (1000 - 100) + 45 ✓

5. **Zone rate later changed to 10%**
   - Existing bills retain their original rate (5%)
   - zone_percentage_rate = 5.0000
   - zone_charge = 50.00 (unchanged)
   - Only NEW bills use the new 10% rate

## API Integration

### Fetching Zone Data

```http
GET /api/v1/admin/table-zones?per_page=20
```

Response includes `percentage_charge` for each zone.

### Creating a Zone with Charge

```http
POST /api/v1/admin/table-zones
Content-Type: application/json

{
  "name": "AC Room",
  "percentage_charge": "5.00"
}
```

### Updating Zone Charge

```http
PATCH /api/v1/admin/table-zones/{zone}
Content-Type: application/json

{
  "percentage_charge": "7.50"
}
```

## Receipt and Reporting

Receipts must clearly show:
- Subtotal (before discount and zone charge)
- Discount (if any)
- Zone charge with the applied percentage rate
- **Total = (Subtotal - Discount) + Zone Charge**

Example receipt line:
```
Subtotal           ₱1,000.00
Discount (10%)       -₱100.00
Subtotal after disc  ₱900.00
Zone charge (5%)      +₱45.00
─────────────────────────────
Total              ₱945.00
```

## Testing

Test coverage includes:
- ✅ 0% charge adds no fee
- ✅ Positive percentages calculate correctly
- ✅ Zone rate snapshots persist (future zone edits don't affect issued bills)
- ✅ Admin can edit zone percentages
- ✅ Validation rejects invalid rates (negative, > 100)

## Migration Path

For existing installations:
1. Run migration: `php artisan migrate`
2. All zones default to `percentage_charge = 0` (no charge)
3. Admin manually sets desired rates per zone
4. No existing orders are affected (bills table starts empty or retains old data)

## Related Features

- **Discount Approval**: Triggers zone charge recalculation
- **Service Charge**: Separate from zone charge; both are added to the bill
- **Receipt Printing**: Must include zone charge details
- **Audit Trail**: Changes to zone percentages are logged via MasterDataAudit
