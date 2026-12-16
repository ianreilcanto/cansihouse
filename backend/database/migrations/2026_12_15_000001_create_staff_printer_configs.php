<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('staff_printer_configs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('role_context', 20);
            $table->string('name', 100);
            $table->string('device_id', 200);
            $table->string('device_name', 100);
            $table->string('service_uuid', 36);
            $table->string('characteristic_uuid', 36);
            $table->boolean('is_enabled')->default(true);
            $table->string('diagnostic_status')->nullable();
            $table->dateTime('last_tested_at', 6)->nullable();
            $table->dateTime('created_at', 6)->nullable();
            $table->dateTime('updated_at', 6)->nullable();
            $table->unique(['user_id', 'role_context', 'device_id', 'service_uuid', 'characteristic_uuid'], 'staff_printer_unique');
            $table->index(['user_id', 'role_context', 'is_enabled']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('staff_printer_configs');
    }
};
