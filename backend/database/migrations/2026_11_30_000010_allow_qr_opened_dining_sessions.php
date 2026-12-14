<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dining_sessions', function (Blueprint $table) {
            $table->unsignedBigInteger('opened_by')->nullable()->change();
            $table->boolean('opened_from_qr')->default(false);
        });
    }

    public function down(): void
    {
        if (DB::table('dining_sessions')->whereNull('opened_by')->exists()) {
            throw new RuntimeException('Cannot roll back while QR-opened dining sessions exist.');
        }
        Schema::table('dining_sessions', function (Blueprint $table) {
            $table->dropColumn('opened_from_qr');
            $table->unsignedBigInteger('opened_by')->nullable(false)->change();
        });
    }
};
