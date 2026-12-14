<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('employee_identifier')->nullable()->unique();
            $table->boolean('is_active')->default(true);
            $table->softDeletes();
        });

        Schema::create('roles', function (Blueprint $table) {
            $table->id();
            $table->string('name')->unique();
            $table->text('description')->nullable();
            $table->dateTime('created_at', 6)->nullable();
            $table->dateTime('updated_at', 6)->nullable();
        });

        Schema::create('permissions', function (Blueprint $table) {
            $table->id();
            $table->string('name')->unique();
            $table->text('description')->nullable();
            $table->dateTime('created_at', 6)->nullable();
            $table->dateTime('updated_at', 6)->nullable();
        });

        Schema::create('role_user', function (Blueprint $table) {
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('role_id')->constrained()->cascadeOnDelete();
            $table->primary(['user_id', 'role_id']);
        });

        Schema::create('permission_role', function (Blueprint $table) {
            $table->foreignId('permission_id')->constrained()->cascadeOnDelete();
            $table->foreignId('role_id')->constrained()->cascadeOnDelete();
            $table->primary(['permission_id', 'role_id']);
        });

        Schema::create('restaurant_settings', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->text('address')->nullable();
            $table->string('contact_details')->nullable();
            $table->char('currency', 3);
            $table->string('timezone');
            $table->decimal('service_charge_rate', 7, 4)->default(0);
            $table->boolean('show_empty_categories')->default(false);
            $table->dateTime('created_at', 6)->nullable();
            $table->dateTime('updated_at', 6)->nullable();
        });

        Schema::create('table_zones', function (Blueprint $table) {
            $table->id();
            $table->string('name')->unique();
            $table->integer('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->dateTime('created_at', 6)->nullable();
            $table->dateTime('updated_at', 6)->nullable();
        });

        Schema::create('dining_tables', function (Blueprint $table) {
            $table->id();
            $table->foreignId('zone_id')->constrained('table_zones')->restrictOnDelete();
            $table->string('name')->unique();
            $table->unsignedSmallInteger('capacity');
            $table->boolean('is_active')->default(true);
            $table->string('availability_status');
            $table->dateTime('created_at', 6)->nullable();
            $table->dateTime('updated_at', 6)->nullable();
            $table->softDeletes();
        });

        Schema::create('table_qr_codes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('dining_table_id')->constrained()->restrictOnDelete();
            $table->char('token_hash', 64)->unique();
            $table->dateTime('generated_at', 6);
            $table->dateTime('revoked_at', 6)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('revoked_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->unique(['id', 'dining_table_id'], 'qr_id_table_unique');
        });

        Schema::create('customer_table_sessions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('dining_table_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('table_qr_code_id');
            $table->char('credential_hash', 64)->unique();
            $table->dateTime('confirmed_at', 6)->nullable();
            $table->dateTime('expires_at', 6);
            $table->dateTime('revoked_at', 6)->nullable();
            $table->dateTime('created_at', 6)->nullable();
            $table->dateTime('updated_at', 6)->nullable();
            $table->unique(['id', 'dining_table_id'], 'customer_session_id_table_unique');
            $table->foreign(['table_qr_code_id', 'dining_table_id'], 'customer_session_qr_table_fk')
                ->references(['id', 'dining_table_id'])->on('table_qr_codes')->restrictOnDelete();
        });

        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE dining_tables ADD CONSTRAINT dining_tables_capacity_check CHECK (capacity > 0)');
            DB::statement('ALTER TABLE restaurant_settings ADD CONSTRAINT settings_service_charge_check CHECK (service_charge_rate >= 0)');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_table_sessions');
        Schema::dropIfExists('table_qr_codes');
        Schema::dropIfExists('dining_tables');
        Schema::dropIfExists('table_zones');
        Schema::dropIfExists('restaurant_settings');
        Schema::dropIfExists('permission_role');
        Schema::dropIfExists('role_user');
        Schema::dropIfExists('permissions');
        Schema::dropIfExists('roles');
        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['employee_identifier']);
            $table->dropColumn(['employee_identifier', 'is_active', 'deleted_at']);
        });
    }
};
