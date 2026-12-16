# ROS POS Android app

Standalone React Native app for waiter/server and cashier staff. It uses the
existing Laravel API for permissions, attendance, menu pricing, order state,
bills, cash payments, and receipts. It does not include customer ordering,
admin screens, or kitchen/bar station queues.

## Requirements

- Node.js 22.13 or newer (Node 24 is supported by the current Expo SDK).
- Java 17 or newer, Android SDK Platform 36, and Android SDK Build Tools.
- Android Studio or an Android device with USB debugging enabled.
- HTTPS access to the deployed API. The app uses bearer-token authentication;
  it does not use the browser's cookie/CSRF flow.

## Setup

In PowerShell, from this directory:

```powershell
npm.cmd install
Copy-Item .env.example .env
```

Set `EXPO_PUBLIC_API_BASE_URL` in `.env` to the API origin and version prefix,
for example `https://pos.example.com/api/v1`. Use a trusted HTTPS deployment
or HTTPS development tunnel. Do not put credentials or tokens in `.env`.

Start Expo for development:

```powershell
npm.cmd start
```

Build and install a local Android development app (requires Android SDK and a
connected device or emulator):

```powershell
npm.cmd run android
```

The first native build may take several minutes. The project uses Expo
Continuous Native Generation; the `android/` project is generated locally and
is intentionally not committed. For a distributable Android build, generate
the native project and build a signed APK/AAB using the organization's Android
release process. Never commit signing keys.

## Authentication and server requirements

The backend provides `/auth/mobile-login`, `/auth/mobile-me`, and
`/auth/mobile-logout`. The login route issues a 30-day Sanctum token only for
active `server` or `cashier` staff. The app stores it with `expo-secure-store`
and sends it as a bearer token. Staff operational endpoints accept this token
or the existing first-party web session; browser CSRF and Origin rules remain
in place for web sessions. Deactivation and administrator password reset
advance the staff session version, which invalidates existing mobile tokens.
Logout revokes the current token.

Before deployment, back up the database and apply migrations, including the
Sanctum `personal_access_tokens` table. Ensure Laravel runs over HTTPS. Staff
permission grants remain unchanged, and `ORDERING_ENABLED` must be enabled for
order, bill, and payment workflows. Ordering remains disabled by default.

## Included workflows

- Server order list with incoming batch verification, ready line serving, and
  bill-out requests.
- Cashier pending bills, server-priced table orders, cash payment, payment
  status check, and completed receipt history.
- Waiter and cashier take-order modes, including choosing an open session or
  opening an eligible table for a new party.
- Attendance display and Time In / Time Out, with server-enforced operational
  attendance requirements.
- Ten-second active-screen polling and secure persistence of idempotency keys
  and exact in-flight order/payment payloads to recover uncertain requests.

## Android receipt printing

The app includes an Android Bluetooth Low Energy (BLE GATT) cashier receipt worker.
It scans for nearby BLE devices, lets staff select this Android device's
printer, discovers its writable GATT service/characteristic, and provides a
local diagnostic test print. It polls the cashier print queue while the Printer
screen is open and sends server-formatted ESC/POS documents to a matching configured printer.
In Admin → Printers, configure the cashier printer with Bluetooth / BLE GATT
and the same device ID and UUIDs shown in the Android app.
The app only claims cashier jobs addressed to that exact BLE device.

BLE requires a native Android build; Expo Go is not supported. Rebuild the app
after changing native dependencies or Android permissions. A connection failure
after a queue job is claimed is reported as uncertain and is not retried
automatically, since some bytes may already have printed. Check the paper
before an administrator manually retries the dispatch. Keep the Printer screen
open for foreground queue polling; background printing is not enabled.

The configured ROS printer model is not automatically assumed to support BLE
GATT. Confirm the installed printer exposes a writable GATT characteristic and
compatible ESC/POS commands before deployment. Bluetooth Classic SPP is not
supported by this Android transport. Browser JavaScript BLE printing has been
removed. See [printer architecture](../docs/printer-architecture.md)
for current hardware and protocol notes.

## API verification and checks

Use `docs/api.md` as the API contract and confirm it against the live Laravel
routes before expanding the app. From `backend/`, run the focused mobile auth
feature test and the existing staff/order feature tests after backend changes.
From `mobile/`, install dependencies before running the Android build.
