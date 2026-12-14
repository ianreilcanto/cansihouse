<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('attendance_sessions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->date('work_date');
            $table->string('state');
            $table->unsignedInteger('version')->default(1);
            $table->dateTime('created_at', 6)->nullable();
            $table->dateTime('updated_at', 6)->nullable();
            $table->index(['work_date', 'state', 'user_id']);
            $table->index(['user_id', 'work_date']);
            $table->unique(['id', 'user_id'], 'attendance_session_id_user_unique');
        });

        Schema::create('attendance_events', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('session_id');
            $table->unsignedBigInteger('user_id');
            $table->foreignId('recorded_by')->constrained('users')->restrictOnDelete();
            $table->string('event_type');
            $table->dateTime('recorded_at', 6);
            $table->foreign(['session_id', 'user_id'], 'attendance_event_session_user_fk')
                ->references(['id', 'user_id'])->on('attendance_sessions')->restrictOnDelete();
        });

        Schema::create('attendance_corrections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('session_id')->constrained('attendance_sessions')->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->json('original_values');
            $table->json('corrected_values');
            $table->text('reason');
            $table->dateTime('occurred_at', 6);
        });

        Schema::create('idempotency_records', function (Blueprint $table) {
            $table->id();
            $table->string('caller_scope_key', 128);
            $table->string('operation', 100);
            $table->char('idempotency_key_hash', 64);
            $table->char('request_hash', 64);
            $table->string('status');
            $table->unsignedSmallInteger('response_status')->nullable();
            $table->json('response_body')->nullable();
            $table->dateTime('created_at', 6)->nullable();
            $table->dateTime('updated_at', 6)->nullable();
            $table->unique(['caller_scope_key', 'operation', 'idempotency_key_hash'], 'idempotency_scope_operation_key_unique');
        });

        Schema::create('audit_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('actor_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('action');
            $table->string('target_type');
            $table->string('target_id');
            $table->json('before')->nullable();
            $table->json('after')->nullable();
            $table->dateTime('created_at', 6);
            $table->index(['target_type', 'target_id', 'created_at'], 'audit_target_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_logs');
        Schema::dropIfExists('idempotency_records');
        Schema::dropIfExists('attendance_corrections');
        Schema::dropIfExists('attendance_events');
        Schema::dropIfExists('attendance_sessions');
    }
};
