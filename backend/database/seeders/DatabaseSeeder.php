<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        DB::transaction(function () {
            foreach (['admin', 'manager', 'server', 'kitchen', 'bar', 'grilling', 'cashier'] as $name) {
                if (! DB::table('roles')->where('name', $name)->exists()) {
                    DB::table('roles')->insert([
                        'name' => $name,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
            }

            $grants = [
                'menu.categories.manage' => ['admin', 'manager'],
                'menu.items.manage' => ['admin', 'manager'],
                'tables.manage' => ['admin', 'manager'],
                'users.manage' => ['admin', 'manager'],
                'customer.sessions.approve' => ['admin', 'manager', 'server'],
                'orders.manage' => ['manager', 'server'],
                'payments.process' => ['cashier'],
                'cashier.orders.manage' => ['cashier'],
                'attendance.view' => ['admin', 'manager'],
                'reports.view' => ['admin', 'manager'],
                'printers.manage' => ['admin', 'manager'],
                'audit.view' => ['admin', 'manager'],
                'discounts.approve' => ['manager'],
                'station.kitchen.update' => ['kitchen'],
                'station.bar.update' => ['bar'],
                'station.grilling.update' => ['grilling'],
            ];
            foreach ($grants as $permission => $roles) {
                if (DB::table('permissions')->where('name', $permission)->exists()) {
                    continue;
                }
                $permissionId = DB::table('permissions')->insertGetId([
                    'name' => $permission,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                foreach (DB::table('roles')->whereIn('name', $roles)->pluck('id') as $roleId) {
                    DB::table('permission_role')->insert([
                        'permission_id' => $permissionId,
                        'role_id' => $roleId,
                    ]);
                }
            }

            if (! DB::table('payment_methods')->where('code', 'cash')->exists()) {
                DB::table('payment_methods')->insert([
                    'code' => 'cash', 'name' => 'Cash', 'is_active' => true,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
            if (! DB::table('restaurant_settings')->exists()) {
                DB::table('restaurant_settings')->insert([
                    'name' => 'Cansi House 3',
                    'currency' => 'PHP',
                    'timezone' => 'Asia/Manila',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        });
    }
}
