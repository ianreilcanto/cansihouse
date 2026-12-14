<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bills', function (Blueprint $table) {
            $table->id();
            $table->string('bill_number')->unique();
            $table->string('status');
            $table->char('currency', 3);
            $table->decimal('subtotal', 12, 2);
            $table->decimal('discount', 12, 2)->default(0);
            $table->decimal('service_charge', 12, 2)->default(0);
            $table->decimal('tax', 12, 2)->default(0);
            $table->decimal('total', 12, 2);
            $table->unsignedInteger('version')->default(1);
            $table->foreignId('requested_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('completed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->dateTime('bill_out_at', 6)->nullable();
            $table->dateTime('completed_at', 6)->nullable();
            $table->dateTime('created_at', 6)->nullable();
            $table->dateTime('updated_at', 6)->nullable();
            $table->index(['status', 'created_at']);
        });

        Schema::create('bill_orders', function (Blueprint $table) {
            $table->foreignId('bill_id')->constrained()->restrictOnDelete();
            $table->foreignId('order_id')->unique()->constrained()->restrictOnDelete();
            $table->primary(['bill_id', 'order_id']);
        });

        Schema::create('payment_methods', function (Blueprint $table) {
            $table->id();
            $table->string('code')->unique();
            $table->string('name');
            $table->boolean('is_active')->default(true);
            $table->json('configuration')->nullable();
            $table->dateTime('created_at', 6)->nullable();
            $table->dateTime('updated_at', 6)->nullable();
        });

        Schema::create('payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bill_id')->constrained()->restrictOnDelete();
            $table->foreignId('payment_method_id')->constrained()->restrictOnDelete();
            $table->foreignId('cashier_id')->constrained('users')->restrictOnDelete();
            $table->string('status');
            $table->decimal('amount', 12, 2);
            $table->decimal('amount_tendered', 12, 2)->nullable();
            $table->decimal('change', 12, 2)->nullable();
            $table->string('reference')->nullable();
            $table->dateTime('paid_at', 6)->nullable();
            $table->dateTime('created_at', 6)->nullable();
            $table->dateTime('updated_at', 6)->nullable();
            $table->index(['bill_id', 'status']);
        });

        Schema::create('payment_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payment_id')->constrained()->restrictOnDelete();
            $table->string('event');
            $table->string('provider_event_reference')->nullable();
            $table->dateTime('occurred_at', 6);
            $table->json('details')->nullable();
        });

        Schema::create('receipts', function (Blueprint $table) {
            $table->id();
            $table->string('receipt_number')->unique();
            $table->foreignId('bill_id')->unique()->constrained()->restrictOnDelete();
            $table->json('content_snapshot');
            $table->dateTime('issued_at', 6);
        });

        Schema::create('printers', function (Blueprint $table) {
            $table->id();
            $table->string('station')->unique();
            $table->string('connection_type');
            $table->json('configuration')->nullable();
            $table->text('encrypted_secret')->nullable();
            $table->boolean('is_enabled')->default(true);
            $table->string('diagnostic_status')->nullable();
            $table->dateTime('created_at', 6)->nullable();
            $table->dateTime('updated_at', 6)->nullable();
        });

        Schema::create('print_dispatches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ticket_id')->nullable()->unique()->constrained('preparation_tickets')->restrictOnDelete();
            $table->foreignId('receipt_id')->nullable()->unique()->constrained()->restrictOnDelete();
            $table->foreignId('printer_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('station');
            $table->json('destination_snapshot')->nullable();
            $table->json('payload_snapshot');
            $table->string('state');
            $table->dateTime('queued_at', 6);
            $table->dateTime('submitted_at', 6)->nullable();
            $table->dateTime('acknowledged_at', 6)->nullable();
            $table->dateTime('failed_at', 6)->nullable();
            $table->text('error')->nullable();
            $table->dateTime('created_at', 6)->nullable();
            $table->dateTime('updated_at', 6)->nullable();
            $table->index(['state', 'queued_at']);
        });

        Schema::create('print_dispatch_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('dispatch_id')->constrained('print_dispatches')->restrictOnDelete();
            $table->string('event');
            $table->dateTime('occurred_at', 6);
            $table->json('details')->nullable();
        });

        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE print_dispatches ADD CONSTRAINT dispatch_owner_check CHECK ((ticket_id IS NULL) <> (receipt_id IS NULL))');
            DB::statement('ALTER TABLE payments ADD CONSTRAINT payment_amount_check CHECK (amount >= 0 AND (amount_tendered IS NULL OR amount_tendered >= 0) AND (`change` IS NULL OR `change` >= 0))');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('print_dispatch_events');
        Schema::dropIfExists('print_dispatches');
        Schema::dropIfExists('printers');
        Schema::dropIfExists('receipts');
        Schema::dropIfExists('payment_events');
        Schema::dropIfExists('payments');
        Schema::dropIfExists('payment_methods');
        Schema::dropIfExists('bill_orders');
        Schema::dropIfExists('bills');
    }
};
