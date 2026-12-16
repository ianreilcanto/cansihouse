<?php

use App\Http\Controllers\AdminReportsController;
use App\Http\Controllers\AttendanceController;
use App\Http\Controllers\AuditLogsController;
use App\Http\Controllers\BrowserPrintingController;
use App\Http\Controllers\CashBillingController;
use App\Http\Controllers\CashierOrdersController;
use App\Http\Controllers\CustomerAccessStaffController;
use App\Http\Controllers\CustomerOrderingController;
use App\Http\Controllers\DocumentNumberingController;
use App\Http\Controllers\MenuCategoryController;
use App\Http\Controllers\MenuItemController;
use App\Http\Controllers\MenuScheduleController;
use App\Http\Controllers\ModifierGroupController;
use App\Http\Controllers\OrderProgressController;
use App\Http\Controllers\PrinterController;
use App\Http\Controllers\StaffAuthController;
use App\Http\Controllers\StaffManagementController;
use App\Http\Controllers\StaffOrderingController;
use App\Http\Controllers\StaffOrdersController;
use App\Http\Controllers\StaffPrinterController;
use App\Http\Controllers\TableManagementController;
use App\Http\Middleware\EnsureActiveStaff;
use App\Http\Middleware\RequireActiveAttendance;
use App\Http\Middleware\RequireOrderingEnabled;
use App\Http\Middleware\RequireStaffAuthentication;
use App\Http\Middleware\RequireStaffSession;
use App\Http\Middleware\UseStaffBearerToken;
use Illuminate\Support\Facades\Route;

Route::prefix('v1/auth')->middleware(RequireStaffSession::class)->group(function () {
    Route::post('login', [StaffAuthController::class, 'login'])->middleware('throttle:staff-login');

    Route::middleware(['auth:web', EnsureActiveStaff::class])->group(function () {
        Route::get('me', [StaffAuthController::class, 'me']);
        Route::post('logout', [StaffAuthController::class, 'logout']);
    });

});

Route::prefix('v1/auth')->group(function () {
    Route::post('mobile-login', [StaffAuthController::class, 'mobileLogin'])->middleware('throttle:staff-login');
    Route::get('mobile-me', [StaffAuthController::class, 'me'])->middleware([
        RequireStaffAuthentication::class, UseStaffBearerToken::class, 'auth:web', EnsureActiveStaff::class,
    ]);
    Route::post('mobile-logout', [StaffAuthController::class, 'mobileLogout'])->middleware([
        RequireStaffAuthentication::class, UseStaffBearerToken::class, 'auth:web', EnsureActiveStaff::class,
    ]);
});

Route::prefix('v1/admin/menu')->middleware([
    RequireStaffAuthentication::class, UseStaffBearerToken::class, 'auth:web', EnsureActiveStaff::class, 'can:manage-menu-categories',
])->group(function () {
    Route::get('categories', [MenuCategoryController::class, 'index']);
    Route::post('categories', [MenuCategoryController::class, 'store']);
    Route::get('categories/{category}', [MenuCategoryController::class, 'show'])->whereNumber('category');
    Route::patch('categories/{category}', [MenuCategoryController::class, 'update'])->whereNumber('category');
    Route::post('categories/{category}/archive', [MenuCategoryController::class, 'archive'])->whereNumber('category');
});

Route::prefix('v1/attendance')->middleware([
    RequireStaffAuthentication::class, UseStaffBearerToken::class, 'auth:web', EnsureActiveStaff::class,
])->group(function () {
    Route::post('time-in', [AttendanceController::class, 'timeIn']);
    Route::post('time-out', [AttendanceController::class, 'timeOut']);
    Route::get('me', [AttendanceController::class, 'me']);
});

Route::prefix('v1/admin')->middleware([
    RequireStaffAuthentication::class, UseStaffBearerToken::class, 'auth:web', EnsureActiveStaff::class,
])->group(function () {
    Route::get('attendance/sessions', [AdminReportsController::class, 'attendance'])->middleware('can:view-attendance');
    Route::get('reports/sales', [AdminReportsController::class, 'sales'])->middleware('can:view-reports');
    Route::get('reports/orders', [AdminReportsController::class, 'orders'])->middleware('can:view-reports');
    Route::get('audit-logs', [AuditLogsController::class, 'index'])->middleware('can:view-audit');
    Route::get('printers', [PrinterController::class, 'index'])->middleware('can:manage-printers');
    Route::get('document-numbering', [DocumentNumberingController::class, 'show'])->middleware('can:manage-printers');
    Route::put('document-numbering', [DocumentNumberingController::class, 'update'])->middleware('can:manage-printers');
    Route::put('printers/{station}', [PrinterController::class, 'update'])
        ->whereIn('station', ['kitchen', 'bar', 'grilling', 'cashier'])->middleware('can:manage-printers');
    Route::post('printers/{station}/test', [PrinterController::class, 'test'])
        ->whereIn('station', ['kitchen', 'bar', 'grilling', 'cashier'])->middleware('can:manage-printers');
    Route::post('printers/{station}/test-result', [PrinterController::class, 'testResult'])
        ->whereIn('station', ['kitchen', 'bar', 'grilling', 'cashier'])->middleware('can:manage-printers');
});

Route::prefix('v1/admin/staff')->middleware([
    RequireStaffAuthentication::class, UseStaffBearerToken::class, 'auth:web', EnsureActiveStaff::class,
])->group(function () {
    Route::get('roles', [StaffManagementController::class, 'roles'])->middleware('can:view-staff');
    Route::get('/', [StaffManagementController::class, 'index'])->middleware('can:view-staff');
    Route::post('/', [StaffManagementController::class, 'store'])->middleware('can:manage-users');
    Route::get('{user}', [StaffManagementController::class, 'show'])->whereNumber('user')->middleware('can:view-staff');
    Route::put('{user}', [StaffManagementController::class, 'update'])->whereNumber('user')->middleware('can:manage-users');
    Route::post('{user}/password', [StaffManagementController::class, 'resetPassword'])->whereNumber('user')
        ->middleware(['can:reset-staff-passwords', 'throttle:staff-password-reset']);
});

Route::prefix('v1/admin')->middleware([
    RequireStaffAuthentication::class, UseStaffBearerToken::class, 'auth:web', EnsureActiveStaff::class, 'can:manage-tables',
])->group(function () {
    Route::get('table-zones', [TableManagementController::class, 'zones']);
    Route::post('table-zones', [TableManagementController::class, 'createZone']);
    Route::patch('table-zones/{zone}', [TableManagementController::class, 'updateZone'])->whereNumber('zone');
    Route::put('zones/{zone}', [TableManagementController::class, 'updateZone'])->whereNumber('zone');
    Route::get('tables', [TableManagementController::class, 'index']);
    Route::post('tables', [TableManagementController::class, 'store']);
    Route::get('tables/{table}', [TableManagementController::class, 'show'])->whereNumber('table');
    Route::patch('tables/{table}', [TableManagementController::class, 'update'])->whereNumber('table');
    Route::post('tables/{table}/qr-codes', [CustomerAccessStaffController::class, 'issueQr'])->whereNumber('table');
});

Route::prefix('v1/staff/customer-access')->middleware([
    RequireStaffAuthentication::class, UseStaffBearerToken::class, 'auth:web', EnsureActiveStaff::class, 'can:manage-customer-access',
])->group(function () {
    Route::get('tables', [CustomerAccessStaffController::class, 'tables']);
    Route::post('tables/{table}/open', [CustomerAccessStaffController::class, 'open'])->whereNumber('table')->middleware(RequireActiveAttendance::class);
    Route::post('tables/{table}/end', [CustomerAccessStaffController::class, 'end'])->whereNumber('table')->middleware(RequireActiveAttendance::class);
});

Route::prefix('v1/customer')->middleware(RequireStaffSession::class)->group(function () {
    Route::post('table-sessions', [CustomerOrderingController::class, 'exchange'])->middleware('throttle:customer-qr');
    Route::get('table-session', [CustomerOrderingController::class, 'session']);
    Route::get('menu', [CustomerOrderingController::class, 'menu']);
    Route::get('order', [CustomerOrderingController::class, 'currentOrder'])->middleware(RequireOrderingEnabled::class);
    Route::post('orders', [CustomerOrderingController::class, 'order']);
});

Route::prefix('v1/staff')->middleware([
    RequireStaffAuthentication::class, UseStaffBearerToken::class, 'auth:web', EnsureActiveStaff::class, 'can:manage-orders', RequireOrderingEnabled::class,
])->group(function () {
    Route::get('orders', [StaffOrdersController::class, 'index']);
    Route::get('menu', [StaffOrdersController::class, 'menu']);
    Route::post('orders/{order}/batches', [StaffOrdersController::class, 'add'])->whereNumber('order')->middleware(RequireActiveAttendance::class);
    Route::patch('orders/{order}/items/{item}', [StaffOrdersController::class, 'edit'])->whereNumber('order')->whereNumber('item')->middleware(RequireActiveAttendance::class);
    Route::post('batches/{batch}/verify', [StaffOrdersController::class, 'verify'])->whereNumber('batch')->middleware(RequireActiveAttendance::class);
    Route::post('orders/{order}/serve', [StaffOrdersController::class, 'serve'])->whereNumber('order')->middleware(RequireActiveAttendance::class);
    Route::post('orders/{order}/bill-out', [StaffOrdersController::class, 'billOut'])->whereNumber('order')->middleware(RequireActiveAttendance::class);
    Route::post('dining-sessions/{dining}/orders', [StaffOrderingController::class, 'submit'])->whereNumber('dining')->middleware(RequireActiveAttendance::class);
});

Route::prefix('v1/printing')->middleware([
    RequireStaffAuthentication::class, UseStaffBearerToken::class, 'auth:web', EnsureActiveStaff::class,
])->group(function () {
    Route::get('pending', [BrowserPrintingController::class, 'pending']);
    Route::post('dispatches/{dispatch}/claim', [BrowserPrintingController::class, 'claim'])->whereNumber('dispatch');
    Route::post('dispatches/{dispatch}/failed', [BrowserPrintingController::class, 'failed'])->whereNumber('dispatch');
});

Route::prefix('v1/staff/printer-configs')->middleware([
    RequireStaffAuthentication::class, UseStaffBearerToken::class, 'auth:web', EnsureActiveStaff::class,
])->group(function () {
    Route::get('/', [StaffPrinterController::class, 'index']);
    Route::post('/', [StaffPrinterController::class, 'store']);
    Route::put('{printer}', [StaffPrinterController::class, 'update'])->whereNumber('printer');
    Route::delete('{printer}', [StaffPrinterController::class, 'destroy'])->whereNumber('printer');
    Route::post('{printer}/test', [StaffPrinterController::class, 'test'])->whereNumber('printer');
    Route::post('{printer}/test-result', [StaffPrinterController::class, 'testResult'])->whereNumber('printer');
});

Route::prefix('v1/staff-ordering')->middleware([
    RequireStaffAuthentication::class, UseStaffBearerToken::class, 'auth:web', EnsureActiveStaff::class, RequireOrderingEnabled::class,
])->group(function () {
    Route::get('tables', [StaffOrderingController::class, 'tables']);
    Route::post('tables/{table}/open', [StaffOrderingController::class, 'open'])->whereNumber('table')->middleware(RequireActiveAttendance::class);
});

Route::get('v1/order-progress', [OrderProgressController::class, 'index'])->middleware([
    RequireStaffAuthentication::class, UseStaffBearerToken::class, 'auth:web', EnsureActiveStaff::class, RequireOrderingEnabled::class,
]);
Route::post('v1/order-progress/orders/{order}/items/{item}/{action}', [OrderProgressController::class, 'transition'])
    ->whereNumber('order')->whereNumber('item')->whereIn('action', ['ready', 'served'])->middleware([
        RequireStaffAuthentication::class, UseStaffBearerToken::class, 'auth:web', EnsureActiveStaff::class, RequireOrderingEnabled::class, RequireActiveAttendance::class,
    ]);

Route::prefix('v1/stations/{station}')->where(['station' => 'kitchen|bar|grilling'])->middleware([
    RequireStaffAuthentication::class, UseStaffBearerToken::class, 'auth:web', EnsureActiveStaff::class, RequireOrderingEnabled::class,
])->group(function () {
    Route::get('tickets', [StaffOrdersController::class, 'tickets']);
    Route::post('tickets/{ticket}/{action}', [StaffOrdersController::class, 'transition'])->whereNumber('ticket')->whereIn('action', ['start', 'ready'])->middleware(RequireActiveAttendance::class);
    Route::post('tickets/{ticket}/items/{item}/{action}', [StaffOrdersController::class, 'transitionItem'])
        ->whereNumber('ticket')->whereNumber('item')->whereIn('action', ['start', 'ready'])->middleware(RequireActiveAttendance::class);
});

Route::prefix('v1/cashier')->middleware([
    RequireStaffAuthentication::class, UseStaffBearerToken::class, 'auth:web', EnsureActiveStaff::class, 'can:process-cash', RequireOrderingEnabled::class,
])->group(function () {
    Route::get('bills', [CashBillingController::class, 'bills']);
    Route::post('orders/{order}/items/{item}/cancel', [OrderProgressController::class, 'cancel'])
        ->whereNumber('order')->whereNumber('item')->middleware(RequireActiveAttendance::class);
    Route::get('transactions', [CashBillingController::class, 'transactions']);
    Route::get('transactions/{payment}', [CashBillingController::class, 'transaction'])->whereNumber('payment');
    Route::get('bills/{bill}/payment-status', [CashBillingController::class, 'paymentStatus'])->whereNumber('bill');
    Route::post('bills/{bill}/discount-requests', [CashBillingController::class, 'requestDiscount'])->whereNumber('bill')->middleware(RequireActiveAttendance::class);
    Route::post('bills/{bill}/cash', [CashBillingController::class, 'cash'])->whereNumber('bill')->middleware(RequireActiveAttendance::class);
});

Route::prefix('v1/cashier')->middleware([
    RequireStaffAuthentication::class, UseStaffBearerToken::class, 'auth:web', EnsureActiveStaff::class, 'can:cashier-orders', RequireOrderingEnabled::class,
])->group(function () {
    Route::get('order-tables', [CashierOrdersController::class, 'tables']);
    Route::get('order-menu', [CashierOrdersController::class, 'menu']);
    Route::post('dining-sessions/{dining}/orders', [CashierOrdersController::class, 'submit'])
        ->whereNumber('dining')->middleware(RequireActiveAttendance::class);
});

Route::prefix('v1/manager')->middleware([
    RequireStaffAuthentication::class, UseStaffBearerToken::class, 'auth:web', EnsureActiveStaff::class, 'can:approve-discounts', RequireOrderingEnabled::class,
])->group(function () {
    Route::get('discount-requests', [CashBillingController::class, 'requests']);
    Route::post('discount-requests/{discount}/decision', [CashBillingController::class, 'decide'])->whereNumber('discount')->middleware(RequireActiveAttendance::class);
});

Route::prefix('v1/admin/menu')->middleware([
    RequireStaffAuthentication::class, UseStaffBearerToken::class, 'auth:web', EnsureActiveStaff::class, 'can:manage-menu-items',
])->group(function () {
    Route::get('items', [MenuItemController::class, 'index']);
    Route::post('items', [MenuItemController::class, 'store']);
    Route::post('items/bulk-update', [MenuItemController::class, 'bulkUpdate']);
    Route::get('items/{item}', [MenuItemController::class, 'show'])->whereNumber('item');
    Route::patch('items/{item}', [MenuItemController::class, 'update'])->whereNumber('item');
    Route::post('items/{item}/archive', [MenuItemController::class, 'archive'])->whereNumber('item');
    Route::get('items/{item}/price-history', [MenuItemController::class, 'priceHistory'])->whereNumber('item');
    Route::get('modifier-groups', [ModifierGroupController::class, 'index']);
    Route::post('modifier-groups', [ModifierGroupController::class, 'store']);
    Route::get('modifier-groups/{group}', [ModifierGroupController::class, 'show'])->whereNumber('group');
    Route::patch('modifier-groups/{group}', [ModifierGroupController::class, 'update'])->whereNumber('group');
    Route::post('modifier-groups/{group}/archive', [ModifierGroupController::class, 'archive'])->whereNumber('group');
    Route::get('{ownerType}/{owner}/modifier-groups', [ModifierGroupController::class, 'assignments'])->whereIn('ownerType', ['categories', 'items'])->whereNumber('owner');
    Route::put('{ownerType}/{owner}/modifier-groups', [ModifierGroupController::class, 'replaceAssignments'])->whereIn('ownerType', ['categories', 'items'])->whereNumber('owner');
    Route::get('{ownerType}/{owner}/schedule', [MenuScheduleController::class, 'show'])->whereIn('ownerType', ['categories', 'items'])->whereNumber('owner');
    Route::put('{ownerType}/{owner}/schedule', [MenuScheduleController::class, 'replace'])->whereIn('ownerType', ['categories', 'items'])->whereNumber('owner');
    Route::get('preview', [MenuScheduleController::class, 'preview']);
});
