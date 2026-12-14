<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('roles')->where('name', 'server')->exists()) {
            throw new RuntimeException('Cannot rename the employee role: a server role already exists. Review the roles and their permissions first.');
        }

        DB::table('roles')->where('name', 'employee')->update(['name' => 'server', 'updated_at' => now()]);
    }

    public function down(): void
    {
        if (DB::table('roles')->where('name', 'employee')->exists()) {
            throw new RuntimeException('Cannot restore the employee role: an employee role already exists. Review the roles and their permissions first.');
        }

        DB::table('roles')->where('name', 'server')->update(['name' => 'employee', 'updated_at' => now()]);
    }
};
