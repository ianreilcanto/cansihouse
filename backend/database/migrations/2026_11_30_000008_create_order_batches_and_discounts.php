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
            $table->dateTime('paid_at', 6)->nullable();
        });
        Schema::table('orders', function (Blueprint $table) {
            $table->unsignedBigInteger('dining_session_id')->nullable()->unique();
            $table->foreign(['dining_session_id', 'dining_table_id'], 'order_dining_session_table_fk')
                ->references(['id', 'dining_table_id'])->on('dining_sessions')->restrictOnDelete();
            $table->unique(['id', 'dining_session_id'], 'order_id_dining_session_unique');
        });
        Schema::table('customer_table_sessions', function (Blueprint $table) {
            $table->unique(['id', 'dining_session_id'], 'customer_id_dining_session_unique');
        });
        Schema::create('order_batches', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('order_id');
            $table->unsignedBigInteger('dining_session_id');
            $table->unsignedBigInteger('customer_table_session_id');
            $table->string('status');
            $table->text('notes')->nullable();
            $table->dateTime('created_at', 6);
            $table->dateTime('verified_at', 6)->nullable();
            $table->foreignId('verified_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->unique(['id', 'order_id'], 'order_batch_id_order_unique');
            $table->foreign(['order_id', 'dining_session_id'], 'batch_order_dining_fk')
                ->references(['id', 'dining_session_id'])->on('orders')->restrictOnDelete();
            $table->foreign(['customer_table_session_id', 'dining_session_id'], 'batch_customer_dining_fk')
                ->references(['id', 'dining_session_id'])->on('customer_table_sessions')->restrictOnDelete();
        });
        foreach (['order_items', 'preparation_tickets'] as $name) {
            Schema::table($name, function (Blueprint $table) use ($name) {
                $table->unsignedBigInteger('batch_id')->nullable();
                $table->foreign(['batch_id', 'order_id'], $name.'_batch_order_fk')
                    ->references(['id', 'order_id'])->on('order_batches')->restrictOnDelete();
            });
        }
        Schema::create('discount_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bill_id')->constrained()->restrictOnDelete();
            $table->string('type');
            $table->decimal('value', 12, 2);
            $table->text('reason');
            $table->string('status');
            $table->foreignId('requested_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('decided_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->dateTime('requested_at', 6);
            $table->dateTime('decided_at', 6)->nullable();
            $table->index(['bill_id', 'status']);
        });
    }

    public function down(): void
    {
        if (DB::table('order_batches')->exists() || DB::table('discount_requests')->exists()
            || DB::table('dining_sessions')->whereNotNull('paid_at')->exists()) {
            throw new RuntimeException('Cannot roll back while order batches, discount requests or paid sessions exist.');
        }
        Schema::dropIfExists('discount_requests');
        foreach (['preparation_tickets', 'order_items'] as $name) {
            Schema::table($name, function (Blueprint $table) use ($name) {
                $table->dropForeign($name.'_batch_order_fk');
                $table->dropColumn('batch_id');
            });
        }
        Schema::dropIfExists('order_batches');
        Schema::table('customer_table_sessions', fn (Blueprint $table) => $table->dropUnique('customer_id_dining_session_unique'));
        Schema::table('orders', function (Blueprint $table) {
            $table->dropForeign('order_dining_session_table_fk');
            $table->dropUnique('order_id_dining_session_unique');
            $table->dropUnique(['dining_session_id']);
            $table->dropColumn('dining_session_id');
        });
        Schema::table('dining_sessions', fn (Blueprint $table) => $table->dropColumn('paid_at'));
    }
};
