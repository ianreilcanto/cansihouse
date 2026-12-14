<?php

namespace App\Providers;

use App\Contracts\PrinterTransport;
use App\Models\User;
use App\Services\WindowsSerialPrinter;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(PrinterTransport::class, WindowsSerialPrinter::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        foreach ([
            'manage-menu-categories' => 'menu.categories.manage',
            'manage-menu-items' => 'menu.items.manage',
            'manage-tables' => 'tables.manage',
            'manage-users' => 'users.manage',
            'manage-customer-access' => 'customer.sessions.approve',
            'manage-orders' => 'orders.manage',
            'process-cash' => 'payments.process',
            'cashier-orders' => 'cashier.orders.manage',
            'view-attendance' => 'attendance.view',
            'view-reports' => 'reports.view',
            'manage-printers' => 'printers.manage',
            'view-audit' => 'audit.view',
            'approve-discounts' => 'discounts.approve',
            'station-kitchen' => 'station.kitchen.update',
            'station-bar' => 'station.bar.update',
            'station-grilling' => 'station.grilling.update',
        ] as $gate => $permission) {
            Gate::define($gate, fn (User $user) => DB::table('permissions')
                ->join('permission_role', 'permissions.id', '=', 'permission_role.permission_id')
                ->join('role_user', 'permission_role.role_id', '=', 'role_user.role_id')
                ->where('role_user.user_id', $user->id)
                ->where('permissions.name', $permission)
                ->exists());
        }

        Gate::define('reset-staff-passwords', fn (User $user) => DB::table('role_user')
            ->join('roles', 'roles.id', '=', 'role_user.role_id')
            ->where('role_user.user_id', $user->id)->where('roles.name', 'admin')->exists());
        Gate::define('view-staff', fn (User $user) => Gate::forUser($user)->allows('reset-staff-passwords')
            || Gate::forUser($user)->allows('manage-users'));

        RateLimiter::for('staff-login', function (Request $request) {
            $username = $request->input('username');
            $username = is_string($username) ? Str::lower(mb_substr($username, 0, 255)) : '';

            return [
                Limit::perMinute(5)->by($username.'|'.$request->ip()),
                Limit::perMinute(30)->by('staff-login-ip|'.$request->ip()),
            ];
        });
        RateLimiter::for('staff-password-reset', fn (Request $request) => Limit::perMinute(5)->by('staff-password-reset|'.$request->user()->id));
        RateLimiter::for('customer-qr', fn (Request $request) => Limit::perMinute(20)->by($request->ip()));
    }
}
