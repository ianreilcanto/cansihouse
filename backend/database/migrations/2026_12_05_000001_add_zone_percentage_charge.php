<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('table_zones', function (Blueprint $table) {
            $table->decimal('percentage_charge', 7, 4)->default(0)->after('is_active');
        });

        Schema::table('bills', function (Blueprint $table) {
            $table->decimal('zone_charge', 12, 2)->default(0)->after('discount');
            $table->decimal('zone_percentage_rate', 7, 4)->default(0)->after('zone_charge');
        });

        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE table_zones ADD CONSTRAINT table_zones_percentage_charge_check CHECK (percentage_charge >= 0 AND percentage_charge <= 100)');
            DB::statement('ALTER TABLE bills ADD CONSTRAINT bills_zone_charge_check CHECK (zone_charge >= 0)');
        }
    }

    public function down(): void
    {
        Schema::table('bills', function (Blueprint $table) {
            $table->dropColumn(['zone_charge', 'zone_percentage_rate']);
        });

        Schema::table('table_zones', function (Blueprint $table) {
            $table->dropColumn('percentage_charge');
        });
    }
};
